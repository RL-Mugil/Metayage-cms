<?php

namespace App\Services\Epo;

use App\Models\AuditLog;
use App\Models\DocketEvent;
use App\Models\ExternalSyncProposal;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Looks up EP applications at the EPO and queues what it finds as proposals. Nothing changes a case until a staff member approves it. */
class EpoSyncService
{
    public function __construct(private EpoOpsClient $client) {}

    /** "EP21847781.8", "21847781.8" or "EP21847781" -> "EP21847781" (epodoc, no check digit); null when it is not an EP application number. */
    public static function epNumber(?string $raw): ?string
    {
        $raw = strtoupper(preg_replace('/\s+/', '', (string) $raw));

        return preg_match('/^(?:EP)?(\d{8})(?:\.\d)?$/', $raw, $m) ? 'EP'.$m[1] : null;
    }

    /** @return array{checked:int,proposed:int,unmatched:int,stopped:?string} */
    public function run(bool $dry = false, ?string $only = null): array
    {
        $stats = ['checked' => 0, 'proposed' => 0, 'unmatched' => 0, 'stopped' => null];
        $projects = Project::withoutGlobalScopes()->whereNull('deleted_at')->where('project_type', 'like', '%Patent%')
            ->whereNotNull('patent_application_id')->get()->groupBy('patent_application_id');

        foreach ($projects as $appId => $group) {
            $app = PatentApplication::withoutGlobalScopes()->find($appId);
            if (! $app) {
                continue;
            }
            $raw = $app->application_number ?: $group->first()->application_number;
            $ep = self::epNumber($raw);
            // A bare 8-digit number can be a US application (17/526,712) or an EP one; only trust it at a non-US, non-IN office or with an EP prefix / check digit.
            if ($ep && ! preg_match('/^\s*EP|\.\d\s*$/i', (string) $raw)
                && ! $group->contains(fn ($p) => ! in_array(strtoupper((string) $p->patent_office_code), ['US', 'IN', ''], true))) {
                continue;
            }
            if ($only !== null && $ep !== self::epNumber($only) && $raw !== $only) {
                continue;
            }
            if (! $ep) {
                // Only applications that look like EP at an EP-family office are worth a "needs match" note.
                if ($group->contains(fn ($p) => in_array(strtoupper((string) $p->patent_office_code), ['EP', 'UP'], true))) {
                    $stats['unmatched']++;
                    $this->queue($dry, $app, $group->first(), 'needs_match', null, null, null, (string) ($raw ?: 'none'), ['reason' => 'Application number is not in EP form']);
                }

                continue;
            }
            $stats['checked']++;
            $publications = $this->client->publications($ep);
            if ($this->client->stopped()) {
                $stats['stopped'] = $this->client->stopReason;
                break;
            }
            foreach ($publications as $pub) {
                $m = EpoEventMapper::toEvent($pub);
                // Publication dates are not proposed yet: the docket's "published" rules are Indian (RFE etc.) and must not run on an EP case.
                if (! $m || $m['event'] !== 'granted') {
                    continue;
                }
                $date = Carbon::parse($m['date']);
                $current = $m['event'] === 'granted'
                    ? $app->grant_date
                    : DocketEvent::withoutGlobalScopes()->where('patent_application_id', $app->id)->where('event_type', 'published')->value('event_date');
                $current = $current ? Carbon::parse($current) : null;
                if ($current && $current->isSameDay($date)) {
                    continue;
                }
                if ($this->queue($dry, $app, $group->first(), 'event', $m['event'], $date, $current, $m['reference'], ['project_ids' => $group->pluck('id')->all(), 'epo_number' => $pub['number'], 'kind_code' => $pub['kind']])) {
                    $stats['proposed']++;
                }
            }
        }

        return $stats;
    }

    private function queue(bool $dry, PatentApplication $app, Project $project, string $kind, ?string $event, ?Carbon $date, ?Carbon $current, string $reference, array $payload): bool
    {
        $exists = ExternalSyncProposal::withoutGlobalScopes()->where('patent_application_id', $app->id)->where('kind', $kind)
            ->where('event_type', $event)->where('reference', $reference)->whereIn('status', ['pending', 'rejected', 'approved'])->exists();
        if ($exists) {
            return false;
        }
        if (! $dry) {
            ExternalSyncProposal::create([
                'firm_id' => $project->firm_id ?? null, 'project_id' => $project->id, 'patent_application_id' => $app->id, 'source' => 'epo_ops', 'kind' => $kind,
                'event_type' => $event, 'proposed_date' => $date?->toDateString(), 'current_date' => $current?->toDateString(), 'reference' => $reference,
                'payload' => $payload, 'status' => 'pending', 'fetched_at' => now(),
            ]);
        }

        return true;
    }

    /** Apply an approved proposal through the normal docket rules, inside one transaction with its audit entry. */
    public static function apply(ExternalSyncProposal $p, int $userId, ?string $ip = null, ?string $agent = null): void
    {
        DB::transaction(function () use ($p, $userId, $ip, $agent) {
            $p->refresh();
            if ($p->status !== 'pending' || $p->kind !== 'event') {
                throw new \RuntimeException('This proposal is not waiting for a decision.');
            }
            $app = PatentApplication::withoutGlobalScopes()->lockForUpdate()->findOrFail($p->patent_application_id);
            $ids = $p->payload['project_ids'] ?? [$p->project_id];
            if ($p->event_type === 'granted') {
                $app->update(['grant_number' => 'EP'.($p->payload['epo_number'] ?? '')]);
            }
            foreach ($ids as $projectId) {
                DocketRules::recordEvent($p->event_type, Carbon::parse($p->proposed_date), (int) $projectId, $app->id, 'From the EPO register ('.$p->reference.'), approved by staff', $userId);
            }
            $p->update(['status' => 'approved', 'decided_by_id' => $userId, 'decided_at' => now()]);
            AuditLog::create(['user_id' => $userId, 'action' => 'update', 'subject_type' => 'PatentApplication', 'subject_id' => $app->id,
                'metadata' => ['source' => 'epo_ops', 'event' => $p->event_type, 'date' => [$p->current_date?->toDateString(), $p->proposed_date->toDateString()], 'reference' => $p->reference],
                'ip_address' => $ip, 'user_agent' => $agent]);
        });
    }
}
