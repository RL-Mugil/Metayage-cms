<?php

namespace App\Ai;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;

/**
 * The AI Assistant page: Claude (Anthropic Messages API) or Groq (OpenAI-compatible) answering
 * with the same read-only tools as the Claude MCP connector, as the signed-in user. It never
 * runs SQL and has no tool that writes.
 */
class Assistant
{
    private const MAX_ROUNDS = 6;

    private const MAX_TOOL_RESULT = 24000;

    public function __construct(private ToolRegistry $registry) {}

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array{response: string, tools_used: array<int, string>, provider: string}
     */
    public function ask(User $user, string $provider, string $query, array $history = []): array
    {
        ['keys' => $keys, 'model' => $model, 'pool_id' => $poolId, 'per_key_limit' => $perKeyLimit, 'global_limit' => $globalLimit] = Keys::pool($provider, $user);
        if ($keys === []) {
            throw new MissingKeyException($provider);
        }
        $history = $this->cleanHistory($history);
        $lease = KeyPool::acquireWaiting($provider, $keys, $perKeyLimit, $globalLimit, $poolId);
        if (! $lease) {
            throw new AiBusyException();
        }
        try {
            return $provider === 'claude'
                ? $this->claude($user, $lease['key'], $model, $query, $history)
                : $this->groq($user, $lease['key'], $model, $query, $history);
        } catch (\Throwable $e) {
            if ($e instanceof AiUpstreamException && $e->retryable()) {
                KeyPool::rest($provider, $lease['slot'], $e->retryAfter, $poolId);
            }
            throw $e;
        } finally {
            KeyPool::release($provider, $lease['slot'], $poolId);
        }
    }

    /** @return array<int, array{role: string, content: string}> */
    private function cleanHistory(array $history): array
    {
        return collect($history)->filter(fn ($m) => in_array($m['role'] ?? '', ['user', 'assistant'], true) && trim((string) ($m['content'] ?? '')) !== '')
            ->take(-10)->map(fn ($m) => ['role' => $m['role'], 'content' => mb_substr((string) $m['content'], 0, 4000)])->values()->all();
    }

    private function system(User $user): string
    {
        return implode("\n", [
            ...($user->isClientRole() ? [
                'You are the AI Assistant in the client portal of MyIPStrategy (Metayage), an Indian IP law firm. You are helping a person at one of the firm\'s clients.',
                'Answer only about this client\'s own cases, deadlines, approvals and billing, using the tools; never guess figures. You cannot see other clients or the firm\'s internal matters.',
                'Do not give legal advice or opinions on patentability or strategy: suggest they raise it with their case team in Discussions. Point to the portal page where they can act (Approvals, Invoices & Payments, Pending Payments).',
            ] : []),
            'You are the AI Assistant of MyIPStrategy (Metayage), an Indian IP law firm portal for patents, trademarks and designs.',
            "You are helping {$user->name} (role: {$user->role}). Today is ".now()->toDateString().'.',
            'Answer only from the portal tools. Never invent cases, numbers or deadlines; if a tool returns nothing, say so.',
            'You cannot create, edit or delete portal records. If asked to change data, explain the user must do it in the portal.',
            ...($user->role === 'finance' ? [
                'This is an Accounts user. Answer only finance questions using finance tools: billing, collections, invoices, receivables, quotes, forecasts, revenue breakdowns and matter profitability. Do not disclose case operations, deadlines, tasks, HR, staff directory or non-finance data.',
                'All finance answers are read-only. Never imply that you changed, posted, approved or deleted anything.',
            ] : []),
            'You can generate Reports-tab reports (generate_report) as PDF, Excel or CSV: always give the download link (valid 30 minutes) as a markdown link.',
            'To sign a report, ask for the signatory PIN and call sign_report. Never repeat, quote or store the PIN in your reply.',
            'The tools already limit data to what this user may see. Money is INR unless stated. Mention when results are truncated.',
            'Be concise. Use short tables or bullet lists for lists of cases, deadlines or invoices. Give docket numbers.',
        ]);
    }

    private function toolResult(User $user, string $name, array $args, string $source): string
    {
        $json = json_encode($this->registry->call($user, $name, $args, $source), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return mb_strlen($json) > self::MAX_TOOL_RESULT ? mb_substr($json, 0, self::MAX_TOOL_RESULT).'… [truncated]' : $json;
    }

    private function claude(User $user, string $key, string $model, string $query, array $history): array
    {
        $tools = array_values(array_map(fn (Tool $t) => [
            'name' => $t->name(), 'description' => $t->description(), 'input_schema' => $t->inputSchema() + ['type' => 'object'],
        ], $this->registry->for($user)));
        $messages = [...$history, ['role' => 'user', 'content' => $query]];
        $used = [];

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->timeout(60)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model, 'max_tokens' => 2048, 'system' => $this->system($user), 'tools' => $tools, 'messages' => $messages,
                ]);
            if ($res->failed()) {
                throw new AiUpstreamException('Claude API error '.$res->status().': '.mb_substr($res->body(), 0, 500), $res->status(), (int) ($res->header('Retry-After') ?: 30));
            }
            $content = (array) $res->json('content', []);
            $calls = array_values(array_filter($content, fn ($b) => ($b['type'] ?? '') === 'tool_use'));
            if ($res->json('stop_reason') !== 'tool_use' || $calls === []) {
                return ['response' => $this->text($content), 'tools_used' => array_values(array_unique($used)), 'provider' => 'claude'];
            }
            $messages[] = ['role' => 'assistant', 'content' => $content];
            $results = [];
            foreach ($calls as $call) {
                $used[] = $call['name'];
                $results[] = ['type' => 'tool_result', 'tool_use_id' => $call['id'],
                    'content' => $this->toolResult($user, (string) $call['name'], (array) ($call['input'] ?? []), 'assistant-claude')];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
        }

        return ['response' => 'I needed too many steps for that question. Please ask something narrower.', 'tools_used' => array_values(array_unique($used)), 'provider' => 'claude'];
    }

    private function text(array $content): string
    {
        $text = trim(implode("\n", array_map(fn ($b) => (string) ($b['text'] ?? ''), array_filter($content, fn ($b) => ($b['type'] ?? '') === 'text'))));

        return $text !== '' ? $text : 'No answer was returned.';
    }

    private function groq(User $user, string $key, string $model, string $query, array $history): array
    {
        $tools = array_values(array_map(fn (Tool $t) => ['type' => 'function', 'function' => [
            'name' => $t->name(), 'description' => $t->description(), 'parameters' => $t->inputSchema() + ['type' => 'object'],
        ]], $this->registry->for($user)));
        $messages = [['role' => 'system', 'content' => $this->system($user)], ...$history, ['role' => 'user', 'content' => $query]];
        $used = [];

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $res = Http::withToken($key)->timeout(60)->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => $model, 'max_tokens' => 2048, 'temperature' => 0.2, 'messages' => $messages, 'tools' => $tools, 'tool_choice' => 'auto',
            ]);
            if ($res->failed()) {
                throw new AiUpstreamException('Groq API error '.$res->status().': '.mb_substr($res->body(), 0, 500), $res->status(), (int) ($res->header('Retry-After') ?: 30));
            }
            $message = (array) $res->json('choices.0.message', []);
            $calls = (array) ($message['tool_calls'] ?? []);
            if ($calls === []) {
                $text = trim((string) ($message['content'] ?? ''));

                return ['response' => $text !== '' ? $text : 'No answer was returned.', 'tools_used' => array_values(array_unique($used)), 'provider' => 'groq'];
            }
            $messages[] = ['role' => 'assistant', 'content' => $message['content'] ?? null, 'tool_calls' => $calls];
            foreach ($calls as $call) {
                $name = (string) ($call['function']['name'] ?? '');
                $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                $used[] = $name;
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'] ?? '', 'content' => $this->toolResult($user, $name, is_array($args) ? $args : [], 'assistant-groq')];
            }
        }

        return ['response' => 'I needed too many steps for that question. Please ask something narrower.', 'tools_used' => array_values(array_unique($used)), 'provider' => 'groq'];
    }

    /* ───────────── Streaming (Server-Sent Events) ───────────── */

    /**
     * Answer while streaming: $emit('token', ['t' => '…']) for each piece of text, $emit('tool', ['name' => …]) when a
     * portal tool is looked up, and $emit('done', …) at the end. The tool loop stays here on the server; a key that
     * fails (429, 5xx, no connection) before the first token is rested and the next key takes over.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @param  callable(string, array): void  $emit
     */
    public function stream(User $user, string $provider, string $query, array $history, callable $emit): void
    {
        ['keys' => $keys, 'model' => $model, 'pool_id' => $poolId, 'per_key_limit' => $perKeyLimit, 'global_limit' => $globalLimit] = Keys::pool($provider, $user);
        if ($keys === []) {
            throw new MissingKeyException($provider);
        }
        $history = $this->cleanHistory($history);
        $claude = $provider === 'claude';
        $source = $claude ? 'assistant-claude' : 'assistant-groq';
        $tools = array_values(array_map(fn (Tool $t) => $claude
            ? ['name' => $t->name(), 'description' => $t->description(), 'input_schema' => $t->inputSchema() + ['type' => 'object']]
            : ['type' => 'function', 'function' => ['name' => $t->name(), 'description' => $t->description(), 'parameters' => $t->inputSchema() + ['type' => 'object']]],
            $this->registry->for($user)));
        $messages = $claude
            ? [...$history, ['role' => 'user', 'content' => $query]]
            : [['role' => 'system', 'content' => $this->system($user)], ...$history, ['role' => 'user', 'content' => $query]];

        $used = [];
        $anyText = false;
        $track = function (string $event, array $data) use ($emit, &$anyText) {
            if ($event === 'token') {
                $anyText = true;
            }
            $emit($event, $data);
        };

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $turn = $this->withKey($provider, $keys, $poolId, $perKeyLimit, $globalLimit, $track, fn (string $key, callable $out) => $claude
                ? $this->claudeRound($key, $model, $this->system($user), $tools, $messages, $out)
                : $this->groqRound($key, $model, $tools, $messages, $out));

            if ($turn['calls'] === []) {
                if (! $anyText) {
                    $emit('token', ['t' => 'No answer was returned.']);
                }
                $emit('done', ['tools' => array_values(array_unique($used)), 'provider' => $provider]);

                return;
            }
            $messages[] = $turn['assistant'];
            $results = [];
            foreach ($turn['calls'] as $call) {
                $used[] = $call['name'];
                $emit('tool', ['name' => $call['name']]);
                $out = $this->toolResult($user, $call['name'], $call['args'], $source);
                if ($claude) {
                    $results[] = ['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $out];
                } else {
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => $out];
                }
            }
            if ($claude) {
                $messages[] = ['role' => 'user', 'content' => $results];
            }
        }

        $emit('token', ['t' => ($anyText ? "\n\n" : '').'I needed too many steps for that question. Please ask something narrower.']);
        $emit('done', ['tools' => array_values(array_unique($used)), 'provider' => $provider]);
    }

    /**
     * Run one provider call on the least busy key. If it fails with a retryable error before any text was sent,
     * rest that key and try the next one.
     *
     * @param  array<int, string>  $keys
     * @param  callable(string, array): void  $emit
     * @param  callable(string, callable): array  $run  receives the key and an emit callback
     * @return array{calls: array<int, array{id: string, name: string, args: array}>, assistant: array, text: string}
     */
    private function withKey(string $provider, array $keys, string $poolId, int $perKeyLimit, int $globalLimit, callable $emit, callable $run): array
    {
        $sent = false;
        $out = function (string $event, array $data) use ($emit, &$sent) {
            if ($event === 'token') {
                $sent = true;
            }
            $emit($event, $data);
        };
        // Staff intentionally uses one key. Give a transient provider 429 one
        // bounded retry after the provider's retry interval.
        $attempts = 0;
        $maxAttempts = max(count($keys), 2);
        while (true) {
            $lease = KeyPool::acquireWaiting($provider, $keys, $perKeyLimit, $globalLimit, $poolId);
            if (! $lease) {
                throw new AiBusyException();
            }
            try {
                return $run($lease['key'], $out);
            } catch (AiUpstreamException $e) {
                if ($e->retryable()) {
                    KeyPool::rest($provider, $lease['slot'], $e->retryAfter, $poolId);
                }
                if ($sent || ! $e->retryable() || ++$attempts >= $maxAttempts) {
                    throw $e;
                }
            } finally {
                KeyPool::release($provider, $lease['slot'], $poolId);
            }
        }
    }

    /** @return array{calls: array<int, array{id: string, name: string, args: array}>, assistant: array, text: string} */
    private function groqRound(string $key, string $model, array $tools, array $messages, callable $emit): array
    {
        try {
            $res = Http::withToken($key)->withOptions(['stream' => true])->connectTimeout(10)->timeout(90)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $model, 'max_tokens' => 2048, 'temperature' => 0.2, 'messages' => $messages, 'tools' => $tools, 'tool_choice' => 'auto', 'stream' => true,
                ]);
        } catch (ConnectionException $e) {
            throw new AiUpstreamException('Groq connection failed', 0, 20);
        }
        if ($res->failed()) {
            throw new AiUpstreamException('Groq API error '.$res->status().': '.mb_substr($res->body(), 0, 300), $res->status(), (int) ($res->header('Retry-After') ?: 30));
        }

        $text = '';
        $calls = [];
        foreach ($this->events($res->toPsrResponse()->getBody()) as $json) {
            $delta = (array) ($json['choices'][0]['delta'] ?? []);
            $piece = (string) ($delta['content'] ?? '');
            if ($piece !== '') {
                $text .= $piece;
                $emit('token', ['t' => $piece]);
            }
            foreach ((array) ($delta['tool_calls'] ?? []) as $tc) {
                $i = (int) ($tc['index'] ?? 0);
                $calls[$i] ??= ['id' => '', 'name' => '', 'args' => ''];
                if (! empty($tc['id'])) {
                    $calls[$i]['id'] = (string) $tc['id'];
                }
                $calls[$i]['name'] .= (string) ($tc['function']['name'] ?? '');
                $calls[$i]['args'] .= (string) ($tc['function']['arguments'] ?? '');
            }
        }
        ksort($calls);
        $normal = [];
        $raw = [];
        foreach (array_values($calls) as $n => $c) {
            $id = $c['id'] !== '' ? $c['id'] : 'call_'.$n.'_'.substr(md5($c['name'].$c['args']), 0, 8);
            $args = json_decode($c['args'] !== '' ? $c['args'] : '{}', true);
            $normal[] = ['id' => $id, 'name' => $c['name'], 'args' => is_array($args) ? $args : []];
            $raw[] = ['id' => $id, 'type' => 'function', 'function' => ['name' => $c['name'], 'arguments' => $c['args'] !== '' ? $c['args'] : '{}']];
        }

        return ['calls' => $normal, 'text' => $text,
            'assistant' => ['role' => 'assistant', 'content' => $text !== '' ? $text : null] + ($raw !== [] ? ['tool_calls' => $raw] : [])];
    }

    /** @return array{calls: array<int, array{id: string, name: string, args: array}>, assistant: array, text: string} */
    private function claudeRound(string $key, string $model, string $system, array $tools, array $messages, callable $emit): array
    {
        try {
            $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->withOptions(['stream' => true])->connectTimeout(10)->timeout(90)
                ->post('https://api.anthropic.com/v1/messages', [
                    'model' => $model, 'max_tokens' => 2048, 'system' => $system, 'tools' => $tools, 'messages' => $messages, 'stream' => true,
                ]);
        } catch (ConnectionException $e) {
            throw new AiUpstreamException('Claude connection failed', 0, 20);
        }
        if ($res->failed()) {
            throw new AiUpstreamException('Claude API error '.$res->status().': '.mb_substr($res->body(), 0, 300), $res->status(), (int) ($res->header('Retry-After') ?: 30));
        }

        $blocks = [];
        $stop = null;
        foreach ($this->events($res->toPsrResponse()->getBody()) as $json) {
            $type = $json['type'] ?? '';
            if ($type === 'content_block_start') {
                $b = (array) ($json['content_block'] ?? []);
                $blocks[(int) $json['index']] = ['type' => (string) ($b['type'] ?? 'text'), 'id' => (string) ($b['id'] ?? ''), 'name' => (string) ($b['name'] ?? ''), 'text' => (string) ($b['text'] ?? ''), 'json' => ''];
            } elseif ($type === 'content_block_delta') {
                $i = (int) $json['index'];
                $d = (array) ($json['delta'] ?? []);
                $blocks[$i] ??= ['type' => 'text', 'id' => '', 'name' => '', 'text' => '', 'json' => ''];
                if (($d['type'] ?? '') === 'text_delta') {
                    $blocks[$i]['text'] .= (string) $d['text'];
                    $emit('token', ['t' => (string) $d['text']]);
                } elseif (($d['type'] ?? '') === 'input_json_delta') {
                    $blocks[$i]['json'] .= (string) ($d['partial_json'] ?? '');
                }
            } elseif ($type === 'message_delta') {
                $stop = $json['delta']['stop_reason'] ?? $stop;
            } elseif ($type === 'error') {
                $kind = (string) ($json['error']['type'] ?? '');
                throw new AiUpstreamException('Claude stream error: '.$kind, in_array($kind, ['overloaded_error', 'rate_limit_error', 'api_error'], true) ? 529 : 400, 30);
            }
        }
        ksort($blocks);
        $content = [];
        $calls = [];
        $text = '';
        foreach ($blocks as $b) {
            if ($b['type'] === 'tool_use') {
                $args = json_decode($b['json'] !== '' ? $b['json'] : '{}', true);
                $args = is_array($args) ? $args : [];
                $content[] = ['type' => 'tool_use', 'id' => $b['id'], 'name' => $b['name'], 'input' => $args === [] ? new \stdClass : $args];
                $calls[] = ['id' => $b['id'], 'name' => $b['name'], 'args' => $args];
            } elseif ($b['type'] === 'text' && $b['text'] !== '') {
                $content[] = ['type' => 'text', 'text' => $b['text']];
                $text .= $b['text'];
            }
        }

        return ['calls' => $stop === 'tool_use' ? $calls : [], 'text' => $text, 'assistant' => ['role' => 'assistant', 'content' => $content]];
    }

    /**
     * The JSON payloads of a Server-Sent-Events body, one by one as they arrive ("data: [DONE]" ends it).
     *
     * @return \Generator<int, array>
     */
    public function events(StreamInterface $body): \Generator
    {
        $buffer = '';
        while (true) {
            $chunk = $body->eof() ? '' : $body->read(2048);
            $buffer = str_replace("\r\n", "\n", $buffer.$chunk);
            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                $data = [];
                foreach (explode("\n", $block) as $line) {
                    if (str_starts_with($line, 'data:')) {
                        $data[] = ltrim(substr($line, 5));
                    }
                }
                $payload = implode("\n", $data);
                if ($payload === '[DONE]') {
                    return;
                }
                $json = $payload !== '' ? json_decode($payload, true) : null;
                if (is_array($json)) {
                    yield $json;
                }
            }
            if ($chunk === '' && $body->eof()) {
                // A last event without the closing blank line.
                $tail = trim($buffer);
                if (str_starts_with($tail, 'data:')) {
                    $json = json_decode(ltrim(substr($tail, 5)), true);
                    if (is_array($json)) {
                        yield $json;
                    }
                }

                return;
            }
            if ($chunk === '') {
                usleep(5000);
            }
        }
    }
}
