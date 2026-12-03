<?php

namespace App\Http\Controllers;

use App\Ai\AiBusyException;
use App\Ai\AiUpstreamException;
use App\Ai\Assistant;
use App\Ai\KeyPool;
use App\Ai\Keys;
use App\Ai\MissingKeyException;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** AI Assistant page: read-only questions answered through the portal tools (App\Ai). */
class AIController extends Controller
{
    private function denied(Request $request): bool
    {
        $user = $request->user();
        // Client logins with the "AI Assistant" access box (their own data only: App\Ai\ClientTools).
        if ($user->isClientRole()) {
            return ! \App\Support\ClientAccess::can($user, 'ai');
        }

        return ! in_array($user->role, User::FIRM_STAFF_ROLES, true);
    }

    public const DEFAULT_NAME = 'AI Assistant';

    public const DEFAULT_TAGLINE = 'Intellectual Property for You';

    /** The chat's name and tagline, as a super admin set them in Settings (system_settings). */
    public static function branding(): array
    {
        $rows = DB::table('system_settings')->whereIn('key', ['ai_assistant_name', 'ai_assistant_tagline', 'ai_assistant_icon'])->pluck('value', 'key');
        $iconAt = $rows->has('ai_assistant_icon') && $rows['ai_assistant_icon'] ? DB::table('system_settings')->where('key', 'ai_assistant_icon')->value('updated_at') : null;

        return [
            'name' => trim((string) ($rows['ai_assistant_name'] ?? '')) ?: self::DEFAULT_NAME,
            'tagline' => array_key_exists('ai_assistant_tagline', $rows->all()) ? trim((string) $rows['ai_assistant_tagline']) : self::DEFAULT_TAGLINE,
            'icon_url' => $iconAt ? '/api/ai/icon?v='.urlencode((string) $iconAt) : null,
        ];
    }

    /** The custom icon picture (stored as "mime|base64" in system_settings), cached by the browser per version. */
    public function icon()
    {
        $raw = (string) DB::table('system_settings')->where('key', 'ai_assistant_icon')->value('value');
        abort_unless(str_contains($raw, '|'), 404);
        [$mime, $b64] = explode('|', $raw, 2);
        abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true), 404);

        return response(base64_decode($b64), 200, ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function iconUpdate(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $request->validate(['icon' => 'required|file|mimes:png,jpg,jpeg,webp|mimetypes:image/png,image/jpeg,image/webp|max:100']);
        $file = $request->file('icon');
        DB::transaction(function () use ($file, $request) {
            DB::table('system_settings')->updateOrInsert(['key' => 'ai_assistant_icon'], ['value' => $file->getMimeType().'|'.base64_encode((string) file_get_contents($file->getRealPath())), 'updated_at' => now()]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'update_ai_icon', 'subject_type' => 'SystemSetting', 'subject_id' => 0,
                'metadata' => ['bytes' => $file->getSize()], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json(self::branding());
    }

    public function iconReset(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        DB::table('system_settings')->where('key', 'ai_assistant_icon')->delete();
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'reset_ai_icon', 'subject_type' => 'SystemSetting', 'subject_id' => 0,
            'metadata' => [], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(self::branding());
    }

    public function brandingShow()
    {
        return response()->json(self::branding());
    }

    public function brandingUpdate(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $v = $request->validate(['name' => 'required|string|max:40', 'tagline' => 'nullable|string|max:80']);
        DB::transaction(function () use ($v, $request) {
            foreach (['ai_assistant_name' => trim($v['name']), 'ai_assistant_tagline' => trim((string) ($v['tagline'] ?? ''))] as $key => $value) {
                DB::table('system_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now()]);
            }
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'update_ai_branding', 'subject_type' => 'SystemSetting', 'subject_id' => 0,
                'metadata' => ['name' => $v['name'], 'tagline' => $v['tagline'] ?? ''], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json(self::branding());
    }

    /** Which providers are set up, and the Claude connector address. */
    public function providers(Request $request)
    {
        $user = $request->user();
        if ($this->denied($request)) {
            return response()->json(['message' => 'AI Assistant is not available for this account.'], 403);
        }

        return response()->json([
            'claude' => Keys::available('claude') || ($user->ai_provider === 'claude' && filled($user->ai_api_key)),
            'groq' => Keys::available('groq') || ($user->ai_provider === 'groq' && filled($user->ai_api_key)),
            'mcp_enabled' => Keys::mcpEnabled(),
            'mcp_url' => rtrim((string) config('app.url'), '/').'/mcp',
            'branding' => self::branding(),
            'personal' => [
                'enabled' => filled($user->ai_api_key),
                'provider' => $user->ai_provider,
                'model' => $user->ai_model,
            ],
        ]);
    }

    public function personalConfig(Request $request)
    {
        abort_unless(! $this->denied($request), 403);

        return response()->json(['enabled' => filled($request->user()->ai_api_key), 'provider' => $request->user()->ai_provider, 'model' => $request->user()->ai_model]);
    }

    public function savePersonalConfig(Request $request)
    {
        abort_unless(! $this->denied($request), 403);
        $data = $request->validate([
            'provider' => 'required|in:groq,claude',
            'model' => ['required', 'string', 'max:150', 'regex:/^[A-Za-z0-9._\/:-]+$/'],
            'api_key' => 'required|string|max:500',
        ]);
        $user = $request->user();
        $user->ai_provider = $data['provider'];
        $user->ai_model = trim($data['model']);
        $user->ai_api_key = trim($data['api_key']);
        $user->save();
        AuditLog::create(['user_id' => $user->id, 'action' => 'personal_ai_key_saved', 'subject_type' => 'User', 'subject_id' => $user->id,
            'metadata' => ['provider' => $user->ai_provider, 'model' => $user->ai_model], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(['ok' => true, 'enabled' => true, 'provider' => $user->ai_provider, 'model' => $user->ai_model]);
    }

    public function clearPersonalConfig(Request $request)
    {
        abort_unless(! $this->denied($request), 403);
        $user = $request->user();
        $user->ai_provider = null;
        $user->ai_model = null;
        $user->ai_api_key = null;
        $user->save();
        AuditLog::create(['user_id' => $user->id, 'action' => 'personal_ai_key_removed', 'subject_type' => 'User', 'subject_id' => $user->id,
            'metadata' => [], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(['ok' => true, 'enabled' => false]);
    }

    /** Sanitized capacity telemetry for Super Admins; API keys are never returned. */
    public function poolStatus(Request $request)
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $out = [];
        foreach (['groq', 'claude'] as $provider) {
            foreach (['staff', 'client'] as $audience) {
                $pool = Keys::poolForAudience($provider, $audience);
                $out[$provider][$audience] = [
                    'configured_keys' => count($pool['keys']),
                    'pool_id' => $pool['pool_id'],
                    'per_key_limit' => $pool['per_key_limit'],
                    'global_limit' => $pool['global_limit'],
                    'keys' => KeyPool::status($provider, count($pool['keys']), $pool['pool_id']),
                ];
            }
        }

        return response()->json(['data' => $out, 'checked_at' => now()->toIso8601String()]);
    }

    public function query(Request $request, Assistant $assistant)
    {
        $user = $request->user();
        if ($this->denied($request)) {
            return response()->json(['message' => 'AI Assistant is not available for this account.'], 403);
        }

        [$validated, $provider] = $this->prepare($request);

        try {
            return response()->json($assistant->ask($user, $provider, $validated['query'], $validated['history'] ?? []));
        } catch (MissingKeyException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (AiBusyException $e) {
            Log::warning('AI capacity exhausted', ['user_id' => $user->id, 'provider' => $provider, 'scope' => $e->scope]);
            return response()->json(['message' => $e->getMessage(), 'retry_after' => $e->retryAfter], 503)->header('Retry-After', (string) $e->retryAfter);
        } catch (\Throwable $e) {
            Log::error('AI query failed', ['user_id' => $user->id, 'provider' => $provider, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'The AI service did not answer. Please try again in a moment.'], 502);
        }
    }

    /** @return array{0: array, 1: string} the validated input and the provider; the question is audited */
    private function prepare(Request $request): array
    {
        $validated = $request->validate([
            'query' => 'required|string|max:2000',
            'provider' => 'nullable|in:claude,groq',
            'history' => 'nullable|array|max:20',
            'history.*.role' => 'required|in:user,assistant',
            'history.*.content' => 'required|string|max:8000',
        ]);
        $user = $request->user();
        $provider = $validated['provider']
            ?? (filled($user->ai_api_key) && in_array($user->ai_provider, ['claude', 'groq'], true)
                ? $user->ai_provider
                : (Keys::available('groq') ? 'groq' : 'claude'));

        AuditLog::create([
            'user_id' => $request->user()->id, 'action' => 'ai_query',
            // A signature PIN typed into a question is not written to the audit log.
            'metadata' => ['query' => preg_match('/\b(pin|sign)/i', $validated['query']) ? preg_replace('/\b\d{4}\b/', '****', $validated['query']) : $validated['query'],
                'provider' => $provider],
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
        ]);

        return [$validated, $provider];
    }

    /**
     * The same question, answered as a stream of Server-Sent Events: token (text), tool (a portal lookup),
     * done, error. The web server must not buffer it (X-Accel-Buffering), and the session lock is released
     * first so the user's other pages keep working while the answer is written.
     */
    public function stream(Request $request, Assistant $assistant)
    {
        $user = $request->user();
        if ($this->denied($request)) {
            return response()->json(['message' => 'AI Assistant is not available for this account.'], 403);
        }
        [$validated, $provider] = $this->prepare($request);
        if (! KeyPool::enterStream($user->id)) {
            Log::notice('AI per-user stream limit reached', ['user_id' => $user->id, 'provider' => $provider]);
            return response()->json(['message' => 'You already have two assistant answers in progress. Please wait for one to finish.', 'retry_after' => 5], 429)->header('Retry-After', 5);
        }
        if ($request->hasSession()) {
            $request->session()->save();
        }

        return new StreamedResponse(function () use ($assistant, $user, $provider, $validated) {
            @set_time_limit(150);
            // Unbuffer so every event leaves at once (PHPUnit captures the output itself, so leave its buffers alone).
            while (! app()->runningUnitTests() && ob_get_level() > 0) {
                @ob_end_flush();
            }
            $emit = function (string $event, array $data) {
                echo "event: {$event}\ndata: ".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                @flush();
                if (connection_aborted()) {
                    throw new \RuntimeException('client gone');
                }
            };
            try {
                echo ": stream open\n\n";
                @flush();
                $assistant->stream($user, $provider, $validated['query'], $validated['history'] ?? [], $emit);
            } catch (MissingKeyException $e) {
                $emit('error', ['code' => 'no_key', 'message' => $e->getMessage()]);
            } catch (AiBusyException $e) {
                Log::warning('AI capacity exhausted during stream', ['user_id' => $user->id, 'provider' => $provider, 'scope' => $e->scope]);
                $emit('error', ['code' => 'busy', 'message' => $e->getMessage(), 'retry_after' => $e->retryAfter]);
            } catch (\Throwable $e) {
                if ($e->getMessage() === 'client gone') {
                    Log::notice('AI stream abandoned by client', ['user_id' => $user->id, 'provider' => $provider]);
                    return;
                }
                Log::error($e instanceof AiUpstreamException ? 'AI upstream failure' : 'AI stream failed', ['user_id' => $user->id, 'provider' => $provider, 'status' => $e instanceof AiUpstreamException ? $e->status : null, 'retry_after' => $e instanceof AiUpstreamException ? $e->retryAfter : null, 'error' => $e->getMessage()]);
                try {
                    $isRateLimited = $e instanceof AiUpstreamException && $e->status === 429;
                    $emit('error', [
                        'code' => $isRateLimited ? 'rate_limited' : ($e instanceof AiUpstreamException ? 'upstream' : 'failed'),
                        'message' => $isRateLimited
                            ? 'The AI provider is temporarily rate-limited. Please retry in about '.max(1, $e->retryAfter).' seconds.'
                            : 'The AI service did not answer. Please try again in a moment.',
                        'retry_after' => $e instanceof AiUpstreamException ? $e->retryAfter : null,
                    ]);
                } catch (\Throwable) {
                    // the browser is gone
                }
            } finally {
                KeyPool::leaveStream($user->id);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ]);
    }
}
