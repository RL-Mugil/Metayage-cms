<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\InventionShowcase;
use App\Models\Project;
use App\Services\IpAssetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImportShowcases extends Command
{
    protected $signature = 'showcases:import {--path= : Folder of JSON files (default database/showcase-data)} {--dry-run : Report what would happen without writing} {--force : Overwrite showcases staff already edited}';
    protected $description = 'Load researched patent showcases (abstract, applications, advantages, uniqueness, claims, figure) and publish them to clients';

    private const TEXT = ['abstract', 'applications', 'advantages', 'uniqueness', 'claims'];

    public function handle(): int
    {
        $dir = $this->option('path') ?: database_path('showcase-data');
        $dry = (bool) $this->option('dry-run');
        $counts = ['imported' => 0, 'kept' => 0, 'unresolved' => 0, 'no_figure' => 0];

        foreach (glob($dir.'/*.json') ?: [] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (! is_array($data) || ! isset($data['entries'])) {
                $this->error(basename($file).': not a showcase file');

                continue;
            }
            foreach ($data['entries'] as $entry) {
                $result = $this->importOne($entry, $dir.'/figures', $dry);
                $counts[$result['status']]++;
                $counts['no_figure'] += (int) ($result['no_figure'] ?? false);
                $this->line(sprintf('[%s] %s %s', $dry ? 'dry-run '.$result['status'] : $result['status'], $entry['docket'] ?? '?', $result['note'] ?? ''));
            }
        }
        $this->info(sprintf('%d imported, %d kept (staff edits), %d unresolved, %d without a figure%s', $counts['imported'], $counts['kept'], $counts['unresolved'], $counts['no_figure'], $dry ? ' (dry run, nothing written)' : ''));

        return $counts['unresolved'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{status: string, note?: string, no_figure?: bool} */
    private function importOne(array $entry, string $figureDir, bool $dry): array
    {
        $project = Project::where('docket_number', $entry['docket'] ?? '')->first();
        if (! $project) {
            return ['status' => 'unresolved', 'note' => 'no project with this docket number'];
        }
        $text = collect(self::TEXT)->mapWithKeys(fn ($f) => [$f => trim((string) ($entry[$f] ?? '')) ?: null])->all();
        $figurePath = ! empty($entry['figure']) ? $figureDir.'/'.basename((string) $entry['figure']) : null;
        $hasFigure = $figurePath && is_file($figurePath);
        $noFigure = ! $hasFigure;
        $key = IpAssetService::inventionKey($project);

        $existing = InventionShowcase::where('client_id', $project->client_id)->where('invention_number', $key)->first();
        $textOnlyKept = false;
        if ($existing && ! $this->option('force') && collect(self::TEXT)->contains(fn ($f) => filled($existing->{$f}))) {
            if (! ($hasFigure && ! $existing->main_figure_path)) {
                return ['status' => 'kept', 'note' => 'staff already wrote this showcase'];
            }
            $textOnlyKept = true;   // keep the written text, but a missing figure may still be added
        }
        if ($dry) {
            return ['status' => 'imported', 'note' => "-> client {$project->client_id}, invention {$key}", 'no_figure' => $noFigure];
        }

        DB::transaction(function () use ($project, $key, $text, $hasFigure, $figurePath, $textOnlyKept) {
            $showcase = InventionShowcase::where('client_id', $project->client_id)->where('invention_number', $key)->lockForUpdate()->first()
                ?? InventionShowcase::create(['client_id' => $project->client_id, 'invention_number' => $key]);
            $old = $showcase->main_figure_path;
            if (! $textOnlyKept) {
                $showcase->fill($text);
            }
            if ($hasFigure) {
                $ext = strtolower(pathinfo($figurePath, PATHINFO_EXTENSION)) ?: 'png';
                $showcase->main_figure_path = Storage::disk('public')->putFileAs('showcase', new \Illuminate\Http\File($figurePath), 'fig-'.Str::uuid().'.'.$ext);
            }
            if (! $textOnlyKept) {
                $showcase->published = true;
                $showcase->published_at ??= now();
            }
            $showcase->save();
            AuditLog::create(['user_id' => null, 'action' => 'import', 'subject_type' => 'InventionShowcase', 'subject_id' => $showcase->id,
                'metadata' => ['project_id' => $project->id, 'docket' => $project->docket_number, 'source' => 'showcases:import'], 'ip_address' => null, 'user_agent' => 'artisan']);
            if ($hasFigure && $old) {
                Storage::disk('public')->delete($old);
            }
        });

        return ['status' => 'imported', 'note' => "-> client {$project->client_id}, invention {$key}", 'no_figure' => $noFigure];
    }
}
