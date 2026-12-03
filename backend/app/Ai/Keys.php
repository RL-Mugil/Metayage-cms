<?php

namespace App\Ai;

use App\Models\Integration;
use App\Models\User;

/**
 * API keys for the AI Assistant providers. A System Admin enters them on the Integrations page
 * (stored encrypted, never sent to the browser); a Groq key in .env still works as a fallback.
 */
class Keys
{
    public const PROVIDERS = ['claude' => 'anthropic', 'groq' => 'groq'];

    // Groq's GPT-OSS model is the default because it supports the function-calling
    // loop used by the read-only portal tools. The selected model is still controlled
    // by the encrypted Super Admin integration setting when one has been saved.
    public const DEFAULT_MODELS = ['claude' => 'claude-haiku-5-5', 'groq' => 'openai/gpt-oss-120b'];

    /**
     * All keys of a provider (up to four) and the model; the KeyPool picks one per request.
     *
     * @return array{keys: array<int, string>, model: string}
     */
    public static function pool(string $provider, ?User $user = null): array
    {
        if ($user && $user->ai_provider === $provider && is_string($user->ai_api_key) && trim($user->ai_api_key) !== '') {
            return [
                'keys' => [$user->ai_api_key],
                'model' => trim((string) $user->ai_model) ?: self::DEFAULT_MODELS[$provider],
                'pool_id' => 'personal-'.$user->id,
                'per_key_limit' => 2,
                'global_limit' => 2,
            ];
        }
        $slug = self::PROVIDERS[$provider] ?? null;
        if (! $slug) {
            return ['keys' => [], 'model' => '', 'pool_id' => 'default', 'per_key_limit' => 3, 'global_limit' => 40];
        }
        $row = Integration::where('slug', $slug)->first();
        $config = $row?->config ?? [];
        $keys = [];
        if ($row && $row->connected) {
            $encryptedKeys = is_array($config['api_keys'] ?? null) ? $config['api_keys'] : [];
            if ($encryptedKeys === [] && ! empty($config['api_key'])) $encryptedKeys = [$config['api_key']];
            foreach ($encryptedKeys as $encryptedKey) {
                if (! is_string($encryptedKey) || $encryptedKey === '') continue;
                try { $keys[] = decrypt($encryptedKey); } catch (\Throwable) { /* ignore invalid rotated key */ }
            }
        }
        if ($keys === [] && $provider === 'groq' && config('services.groq.api_key')) {
            $keys = [(string) config('services.groq.api_key')];
        }
        $model = trim((string) ($config['model'] ?? '')) ?: self::DEFAULT_MODELS[$provider];
        $poolId = $provider;
        $perKeyLimit = (int) config('ai.pool.default_per_key', 3);
        $globalLimit = (int) config('ai.pool.default_global', 40);
        if ($provider === 'groq' && count($keys) > 1 && $user) {
            if ($user->isClientRole()) {
                $keys = array_slice($keys, 1, 3);
                $poolId = 'groq-client';
                $perKeyLimit = (int) config('ai.pool.client_per_key', 7);
                $globalLimit = (int) config('ai.pool.client_global', 20);
            } else {
                $keys = array_slice($keys, 0, 1);
                $poolId = 'groq-staff';
                $perKeyLimit = (int) config('ai.pool.staff_per_key', 20);
                $globalLimit = (int) config('ai.pool.staff_global', 20);
            }
        }

        return ['keys' => array_slice($keys, 0, 4), 'model' => $model, 'pool_id' => $poolId, 'per_key_limit' => $perKeyLimit, 'global_limit' => $globalLimit];
    }

    /** One key for callers outside the chat (connection test): the first. @return array{key: ?string, model: string} */
    public static function for(string $provider, ?User $user = null): array
    {
        $pool = self::pool($provider);

        return ['key' => $pool['keys'][0] ?? null, 'model' => $pool['model']];
    }

    public static function available(string $provider): bool
    {
        return self::for($provider)['key'] !== null;
    }

    /** Sanitized operational views can inspect both audience pools without creating a login. */
    public static function poolForAudience(string $provider, string $audience): array
    {
        $user = new User(['role' => $audience === 'client' ? 'client' : 'super_admin']);

        return self::pool($provider, $user);
    }

    /** The Claude connector (MCP) switch on the Integrations page; on unless turned off. */
    public static function mcpEnabled(): bool
    {
        $row = Integration::where('slug', 'claude_mcp')->first();

        return $row === null || (bool) $row->connected;
    }
}
