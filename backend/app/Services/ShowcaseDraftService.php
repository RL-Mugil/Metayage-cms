<?php

namespace App\Services;

use App\Ai\Keys;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Drafts the client-facing write-up of a GRANTED patent from its public text. The draft is only returned:
 * staff read and edit it, and nothing reaches a client until they save and publish.
 */
class ShowcaseDraftService
{
    public const FIELDS = ['abstract', 'applications', 'advantages', 'uniqueness'];

    /** @return array{abstract: string, applications: string, advantages: string, uniqueness: string} */
    public function draft(string $sourceText, ?string $title, User $user): array
    {
        $ai = Keys::for('groq', $user);
        if (! $ai['key']) {
            throw new \RuntimeException('No AI key is configured. Add the Groq key in Integrations.');
        }

        $system = 'You write short, plain-English summaries of granted patents for the patent owner, who is not a lawyer. '
            .'Use ONLY facts stated in the patent text provided; do not invent products, customers, launches or market claims. '
            .'If the text does not say where the invention is used, describe the industries its technical field naturally implies and say so with words like "can be used in". '
            .'Reply with one JSON object with exactly these string keys: '
            .'"abstract" (3-5 sentences: what it is and the problem it solves), '
            .'"applications" (2-4 sentences: industries and products it applies to), '
            .'"advantages" (3-5 short sentences or lines: technical benefits over the prior approach), '
            .'"uniqueness" (2-3 sentences: the core idea the claims protect and why it is hard to copy). No markdown, no extra keys.';
        $userMessage = ($title ? "Title: {$title}\n\n" : '')."Patent text:\n".mb_substr($sourceText, 0, 24000);

        try {
            $res = Http::withToken($ai['key'])->connectTimeout(10)->timeout(60)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $ai['model'], 'temperature' => 0.3, 'max_tokens' => 1500,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $userMessage]],
                ]);
        } catch (ConnectionException) {
            throw new \RuntimeException('The AI service could not be reached. Try again in a moment.');
        }
        if ($res->failed()) {
            throw new \RuntimeException('The AI service returned an error ('.$res->status().'). Try again in a moment.');
        }

        $json = json_decode((string) $res->json('choices.0.message.content'), true);
        if (! is_array($json)) {
            throw new \RuntimeException('The AI reply could not be read. Try again.');
        }

        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $json[$field] ?? '';
            $out[$field] = trim(is_array($value) ? implode("\n", array_map('strval', $value)) : (string) $value);
        }

        return $out;
    }
}
