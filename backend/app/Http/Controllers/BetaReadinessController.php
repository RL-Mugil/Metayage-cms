<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\OpsIncident;
use App\Models\OpsMetricSnapshot;
use App\Models\Project;
use App\Services\OpsServerMetrics;
use App\Models\User;
use App\Services\OpsDailyReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BetaReadinessController extends Controller
{
    private const CHECKLIST = [
        'login' => 'Login tested', 'cases' => 'Cases and client visibility tested',
        'invoices' => 'Invoices tested', 'payments' => 'Payments tested',
        'notifications' => 'Notifications tested', 'team' => 'Team visibility tested',
        'inventors' => 'Inventor assignment tested', 'ai_restrictions' => 'AI restrictions tested',
        'test_payments_only' => 'Beta payment actions are test-only or clearly marked',
        'no_production_financial_exposure' => 'No production-wide financial data is exposed to beta users',
    ];

    public function index(Request $request, OpsDailyReport $report, OpsServerMetrics $metrics): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $now = now();
        $server = $metrics->collect();
        $liveChecks = $report->liveChecks();
        $failedJobs = DB::table('failed_jobs')->where('failed_at', '>=', $now->copy()->subDay())->count();
        $openIncidents = OpsIncident::where('status', 'open')->count();
        $manual = $this->manualChecklist();

        return response()->json([
            'as_of' => $now->toIso8601String(),
            'health' => ['ok' => collect($liveChecks)->every(fn (array $check): bool => $check['ok']) && $openIncidents === 0,
                'checks' => $liveChecks, 'open_incidents' => $openIncidents, 'failed_jobs_24h' => $failedJobs],
            'server' => ['load_average' => array_values(array_filter([$server['load_1'], $server['load_5'], $server['load_15']], fn ($value) => $value !== null)),
                'memory' => ['total_mb' => $server['memory_total_mb'], 'available_mb' => $server['memory_available_mb'], 'used_percent' => $server['memory_used_percent'], 'swap_total_mb' => $server['swap_total_mb'], 'swap_free_mb' => $server['swap_free_mb'], 'swap_used_percent' => $server['swap_used_percent']],
                'disk_used_percent' => $server['disk_used_percent'], 'attention' => $server['attention'],
                'swap_policy' => $metrics->swapPolicy(), 'swap_processes' => $server['swap_processes']],
            'history' => OpsMetricSnapshot::query()->latest('captured_at')->limit(1440)->get()->reverse()->values()->map(fn (OpsMetricSnapshot $snapshot): array => [
                'captured_at' => $snapshot->captured_at?->toIso8601String(), 'memory_used_percent' => $snapshot->memory_used_percent,
                'swap_used_percent' => $snapshot->swap_used_percent, 'disk_used_percent' => $snapshot->disk_used_percent,
                'load_1' => $snapshot->load_1, 'health_ok' => $snapshot->health_ok,
            ]),
            'backup' => $this->latestBackup(),
            'daily_report' => ['last_sent_on' => DB::table('system_settings')->where('key', OpsDailyReport::SETTING)->value('value'), 'scheduled_time' => '06:00 Asia/Kolkata'],
            'data' => ['active_users' => User::where('status', 'Active')->count(), 'active_clients' => Client::where('status', 'Active')->count(),
                'cases' => Project::count(), 'audit_entries_7d' => AuditLog::where('created_at', '>=', $now->copy()->subDays(7))->count()],
            'checklist' => collect(self::CHECKLIST)->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label, 'complete' => (bool) ($manual['items'][$key] ?? false)])->values(),
            'checklist_updated_at' => $manual['updated_at'] ?? null, 'checklist_updated_by' => $manual['updated_by'] ?? null,
        ]);
    }

    public function storagePreview(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        return response()->json([
            'scanned_at' => now()->toIso8601String(),
            'note' => 'Preview only. No files are deleted by this endpoint.',
            'areas' => $this->storageAreas(),
            'candidates' => $this->cleanupCandidates(),
        ]);
    }

    public function updateChecklist(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        $validated = $request->validate(['checklist' => 'required|array']);
        $items = [];
        foreach (self::CHECKLIST as $key => $label) $items[$key] = (bool) ($validated['checklist'][$key] ?? false);
        $payload = ['items' => $items, 'updated_at' => now()->toIso8601String(), 'updated_by' => $request->user()->name];

        DB::transaction(function () use ($payload, $request): void {
            DB::table('system_settings')->updateOrInsert(['key' => 'beta_readiness_checklist'], ['value' => json_encode($payload), 'updated_at' => now(), 'created_at' => now()]);
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'update_beta_readiness_checklist', 'subject_type' => 'SystemSetting', 'subject_id' => 0,
                'metadata' => $payload['items'], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json(['ok' => true]);
    }

    private function authorizeSuperAdmin(Request $request): void { abort_unless($request->user()?->role === 'super_admin', 403); }

    private function manualChecklist(): array
    {
        $raw = DB::table('system_settings')->where('key', 'beta_readiness_checklist')->value('value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : ['items' => []];
    }

    private function latestBackup(): array
    {
        $files = glob('/var/backups/mypl-cms-drive/mypl_cms_*.sql.gz.gpg') ?: [];
        if ($files === []) return ['available' => false, 'age_hours' => null, 'size_mb' => null, 'modified_at' => null];
        usort($files, fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $mtime = filemtime($files[0]);
        return ['available' => true, 'age_hours' => round(max(0, now()->timestamp - $mtime) / 3600, 1), 'size_mb' => round(filesize($files[0]) / 1048576, 1), 'modified_at' => Carbon::createFromTimestamp($mtime)->toIso8601String()];
    }

    /** @return list<array{path: string, size_mb: float|null, status: string, reason: string}> */
    private function storageAreas(): array
    {
        $paths = ['/var/www/mypl-cms', '/var/backups/mypl-cms-drive', '/var/log', '/var/lib/docker', '/tmp', '/var/cache/apt'];
        return array_map(fn (string $path): array => ['path' => $path, 'size_mb' => is_dir($path) ? round($this->directorySize($path) / 1048576, 1) : null, 'status' => is_dir($path) ? 'observed' : 'not_present', 'reason' => $this->areaReason($path)], $paths);
    }

    /** @return list<array{path: string, size_mb: float, status: string, reason: string}> */
    private function cleanupCandidates(): array
    {
        $candidates = [];
        foreach (['/var/cache/apt/archives' => 'Package-manager cache; packages can be downloaded again.', '/tmp' => 'Temporary files; only items older than seven days are shown.', '/var/www/mypl-cms/backend/storage/logs' => 'Old application logs; current logs and audit records are protected.'] as $directory => $reason) {
            if (! is_dir($directory)) continue;
            try {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if (! $file->isFile() || $file->getMTime() > now()->subDays(str_contains($directory, 'logs') ? 14 : 7)->timestamp) continue;
                    $candidates[] = ['path' => $file->getPathname(), 'size_mb' => round($file->getSize() / 1048576, 1), 'status' => 'preview_only', 'reason' => $reason];
                    if (count($candidates) >= 100) break 2;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        usort($candidates, fn (array $a, array $b): int => $b['size_mb'] <=> $a['size_mb']);
        return $candidates;
    }

    private function areaReason(string $path): string
    {
        return match ($path) {
            '/var/www/mypl-cms' => 'Application code, builds, uploads, and runtime storage. Protected from automatic deletion.',
            '/var/backups/mypl-cms-drive' => 'Encrypted database backups. Protected from deletion.',
            '/var/log' => 'Operating-system and service logs; only rotated, expired logs may be considered.',
            '/var/lib/docker' => 'Container images, layers, and volumes. Never delete from the browser.',
            '/tmp' => 'Temporary operating-system files; only old regular files may be previewed.',
            '/var/cache/apt' => 'Package-manager cache; safe candidates can be recreated by the operating system.',
            default => 'Protected server area.',
        };
    }

    private function directorySize(string $path): int
    {
        $size = 0;
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) if ($file->isFile()) $size += $file->getSize();
        } catch (\Throwable) {
            return $size;
        }
        return $size;
    }
}
