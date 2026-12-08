<?php

namespace App\Http\Controllers;

use App\Services\OpsIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives errors caught in the browser and files them with the other operational problems (ops_incidents), where
 * repeats are counted, shown in the morning report and pruned after 7 days. Authenticated staff only.
 */
class ClientErrorController extends Controller
{
    public function store(Request $request, OpsIncidentService $incidents): JsonResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:error,rejection,render',
            'message' => 'required|string|max:500',
            'stack' => 'nullable|string|max:4000',
            'component_stack' => 'nullable|string|max:2000',
            'url' => 'nullable|string|max:500',
        ]);

        return $this->file($incidents, $data, (string) ($request->user()?->id ?? '-'), 'frontend|');
    }

    /**
     * Same as store() for pages with no logged-in user (the login page). Anyone can call it, so the payload is
     * small, only uncaught errors are accepted, and it is filed separately from staff reports.
     */
    public function storePublic(Request $request, OpsIncidentService $incidents): JsonResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:error,rejection',
            'message' => 'required|string|max:300',
            'stack' => 'nullable|string|max:1500',
            'url' => 'nullable|string|max:300',
        ]);

        return $this->file($incidents, $data, 'anon', 'frontend-anon|');
    }

    private function file(OpsIncidentService $incidents, array $data, string $who, string $prefix): JsonResponse
    {
        $message = $this->scrub($data['message']);
        $frame = $this->firstFrame($data['stack'] ?? '');
        $path = (string) (parse_url((string) ($data['url'] ?? ''), PHP_URL_PATH) ?: '/');
        $path = mb_substr(preg_replace('#/\d+#', '/:id', $path) ?? $path, 0, 120);

        $technical = mb_substr(sprintf(
            '[%s] %s | page %s | user %s | %s',
            $data['kind'], $message, $path, $who, $frame ?: mb_substr($this->scrub($data['component_stack'] ?? ''), 0, 200)
        ), 0, 1000);

        $incidents->record(
            $prefix.md5($data['kind'].'|'.$message.'|'.$frame),
            'Browser error: '.mb_substr($message, 0, 150),
            "A screen in the app hit an error in the user's browser.",
            'The page may have shown a blank area or an action may not have completed for that user.',
            "If this appears again in tomorrow's report, send the technical line to the developer.",
            $technical,
            360,
            null,
            'frontend',
        );

        return response()->json(['ok' => true], 202);
    }

    /** Keep stack traces and messages free of e-mail addresses and long tokens. */
    private function scrub(string $text): string
    {
        $text = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;

        return preg_replace('/\b[A-Za-z0-9_-]{32,}\b/', '[token]', $text) ?? $text;
    }

    private function firstFrame(string $stack): string
    {
        foreach (preg_split('/\R/', $stack) ?: [] as $line) {
            if (preg_match('/\bat\s|@/', $line)) {
                return mb_substr($this->scrub(trim(preg_replace('/\?[^\s):]*/', '', $line) ?? $line)), 0, 200);
            }
        }

        return '';
    }
}
