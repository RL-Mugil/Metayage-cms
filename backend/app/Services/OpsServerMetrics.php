<?php

namespace App\Services;

use App\Models\OpsMetricSnapshot;
use Illuminate\Support\Carbon;

class OpsServerMetrics
{
    /** @return array<string, mixed> */
    public function collect(): array
    {
        $memory = $this->memory();
        $diskTotal = @disk_total_space('/') ?: null;
        $diskFree = @disk_free_space('/') ?: null;
        $loads = function_exists('sys_getloadavg') ? sys_getloadavg() : [];
        $attention = $this->attention($memory, $diskTotal, $diskFree, $loads);

        return [
            'captured_at' => now(),
            'memory_total_mb' => $memory['total_mb'],
            'memory_available_mb' => $memory['available_mb'],
            'memory_used_percent' => $memory['used_percent'],
            'swap_total_mb' => $memory['swap_total_mb'],
            'swap_free_mb' => $memory['swap_free_mb'],
            'swap_used_percent' => $memory['swap_used_percent'],
            'swappiness' => $this->swappiness(),
            'swap_processes' => $this->swapProcesses(),
            'load_1' => $loads[0] ?? null,
            'load_5' => $loads[1] ?? null,
            'load_15' => $loads[2] ?? null,
            'disk_total_bytes' => $diskTotal,
            'disk_free_bytes' => $diskFree,
            'disk_used_percent' => $diskTotal && $diskFree !== null ? (int) round((1 - ($diskFree / $diskTotal)) * 100) : null,
            'health_ok' => $attention === [],
            'attention' => $attention,
        ];
    }

    /** @return array{current: int|null, recommended: int, auto_clear: bool, explanation: string} */
    public function swapPolicy(): array
    {
        return [
            'current' => $this->swappiness(),
            'recommended' => 10,
            'auto_clear' => false,
            'explanation' => 'Swap is retained by Linux until pages are needed again. Automatic swap clearing is disabled because forcing pages into RAM can cause an out-of-memory outage.',
        ];
    }

    public function record(): OpsMetricSnapshot
    {
        $snapshot = OpsMetricSnapshot::create($this->collect());
        OpsMetricSnapshot::where('captured_at', '<', now()->subDays(35))->delete();
        return $snapshot;
    }

    /** @return list<array{severity: string, code: string, title: string, detail: string, action: string}> */
    private function attention(array $memory, ?int $diskTotal, ?int $diskFree, array $loads): array
    {
        $items = [];
        $swapUsed = $memory['swap_used_percent'];
        if ($swapUsed !== null && $swapUsed >= 80) {
            $items[] = ['severity' => 'critical', 'code' => 'swap_high', 'title' => 'Swap usage is high',
                'detail' => "{$swapUsed}% of swap is occupied. Swap is not automatically emptied when a task ends; this may be stale paging or continuing memory pressure.",
                'action' => 'Compare the next snapshots. If swap keeps increasing or available RAM falls below 25%, inspect the top processes and PHP-FPM workers.'];
        } elseif ($swapUsed !== null && $swapUsed >= 50) {
            $items[] = ['severity' => 'warning', 'code' => 'swap_elevated', 'title' => 'Swap usage is elevated',
                'detail' => "{$swapUsed}% of swap is occupied. This deserves trend monitoring.",
                'action' => 'Check whether swap usage is rising and whether available RAM is falling.'];
        }
        if (($memory['available_percent'] ?? null) !== null && $memory['available_percent'] < 15) {
            $items[] = ['severity' => 'critical', 'code' => 'memory_low', 'title' => 'Available RAM is critically low',
                'detail' => "Only {$memory['available_percent']}% of RAM is available.",
                'action' => 'Inspect top processes and gracefully reduce approved worker concurrency.'];
        } elseif (($memory['available_percent'] ?? null) !== null && $memory['available_percent'] < 25) {
            $items[] = ['severity' => 'warning', 'code' => 'memory_elevated', 'title' => 'Available RAM is low',
                'detail' => "Only {$memory['available_percent']}% of RAM is available.",
                'action' => 'Inspect memory consumers before starting large imports or builds.'];
        }
        if ($diskTotal && $diskFree !== null) {
            $disk = (int) round((1 - ($diskFree / $diskTotal)) * 100);
            if ($disk >= 85) $items[] = ['severity' => 'critical', 'code' => 'disk_critical', 'title' => 'Disk space is critically low', 'detail' => "{$disk}% of the root disk is used.", 'action' => 'Run the safe cleanup preview and protect backups before deleting anything.'];
            elseif ($disk >= 70) $items[] = ['severity' => 'warning', 'code' => 'disk_elevated', 'title' => 'Disk space needs planning', 'detail' => "{$disk}% of the root disk is used.", 'action' => 'Review the storage breakdown and cleanup preview.'];
        }
        $load = $loads[0] ?? null;
        $cpuCount = 1;
        if (is_readable('/proc/cpuinfo')) {
            $cpuCount = max(1, count(array_filter(file('/proc/cpuinfo') ?: [], fn (string $line): bool => str_starts_with($line, 'processor'))));
        }
        if ($load !== null && $load > max(1, $cpuCount) * 1.5) $items[] = ['severity' => 'warning', 'code' => 'load_high', 'title' => 'CPU load is high', 'detail' => "1-minute load is {$load} across approximately {$cpuCount} CPU(s).", 'action' => 'Check queue workers and long-running requests.'];
        return $items;
    }

    /** @return array<string, int|null> */
    private function memory(): array
    {
        $values = [];
        foreach (is_readable('/proc/meminfo') ? (file('/proc/meminfo') ?: []) : [] as $line) {
            if (preg_match('/^(MemTotal|MemAvailable|SwapTotal|SwapFree):\\s+(\\d+)/', $line, $match)) $values[$match[1]] = (int) $match[2];
        }
        $total = $values['MemTotal'] ?? null;
        $available = $values['MemAvailable'] ?? null;
        $swapTotal = $values['SwapTotal'] ?? null;
        $swapFree = $values['SwapFree'] ?? null;
        return [
            'total_mb' => $total === null ? null : (int) round($total / 1024),
            'available_mb' => $available === null ? null : (int) round($available / 1024),
            'available_percent' => $total && $available !== null ? (int) round(($available / $total) * 100) : null,
            'used_percent' => $total && $available !== null ? (int) round(($total - $available) / $total * 100) : null,
            'swap_total_mb' => $swapTotal === null ? null : (int) round($swapTotal / 1024),
            'swap_free_mb' => $swapFree === null ? null : (int) round($swapFree / 1024),
            'swap_used_percent' => $swapTotal && $swapFree !== null ? (int) round(($swapTotal - $swapFree) / $swapTotal * 100) : null,
        ];
    }

    private function swappiness(): ?int
    {
        $value = @file_get_contents('/proc/sys/vm/swappiness');
        return is_string($value) && is_numeric(trim($value)) ? (int) trim($value) : null;
    }

    /** @return list<array{pid: int, name: string, command: string, swap_mb: float}> */
    private function swapProcesses(): array
    {
        $rows = [];
        foreach (glob('/proc/[0-9]*/status') ?: [] as $statusPath) {
            $raw = @file_get_contents($statusPath);
            if (! is_string($raw) || ! preg_match('/^VmSwap:\s+(\d+)\s+kB$/m', $raw, $match)) continue;
            $swapKb = (int) $match[1];
            if ($swapKb <= 0) continue;
            preg_match('/^Name:\s+(.+)$/m', $raw, $nameMatch);
            $pid = (int) basename(dirname($statusPath));
            $cmd = @file_get_contents('/proc/'.$pid.'/cmdline') ?: '';
            $cmd = trim(str_replace("\0", ' ', $cmd));
            $rows[] = ['pid' => $pid, 'name' => trim($nameMatch[1] ?? 'unknown'), 'command' => mb_substr($cmd, 0, 160), 'swap_mb' => round($swapKb / 1024, 1)];
        }
        usort($rows, fn (array $a, array $b): int => $b['swap_mb'] <=> $a['swap_mb']);
        return array_slice($rows, 0, 10);
    }
}
