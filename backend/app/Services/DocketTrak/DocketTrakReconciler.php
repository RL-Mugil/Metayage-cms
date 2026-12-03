<?php

namespace App\Services\DocketTrak;

use App\Models\AuditLog;
use App\Models\DocketDeadline;
use App\Models\DocketEvent;
use App\Models\PatentApplication;
use App\Models\Project;
use App\Models\ProjectStage;
use App\Models\RenewalSchedule;
use App\Models\User;
use App\Services\RenewalPaymentService;
use App\Services\StageDates;
use App\Support\DocketRules;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Compares merged DocketTrak records with the portal and lists the changes, each with before / after / evidence.
 * Applying goes through the portal's own engines (DocketRules::recordEvent, RenewalPaymentService, StageDates) so
 * legal status, deadlines, renewals and workflow stages stay consistent. Nothing is written by preview().
 */
class DocketTrakReconciler
{
    /** Offices whose renewal dates come from a fixed calendar: paying marks rows Paid and never re-dates later years. */
    private const CALENDAR_OFFICES = ['GB', 'AU', 'NZ', 'SG', 'CA', 'EP', 'ES', 'UP'];

    private const ORDER = ['application_number', 'patent_number', 'grant', 'close', 'renewal_paid', 'annuity_date', 'occurrence', 'deadline_add', 'deadline_change', 'stage'];

    private const STAGE_WORDS = [
        'examination' => ['examination', 'office action', 'objection', 'fer'],
        'filed' => ['filed', 'filing', 'publication'],
    ];

    public function __construct(private DocketTrakMatcher $matcher, private DocketTrakMerger $merger, private DocketTrakReader $reader)
    {
    }

    /**
     * @param array<int,array{path:string,name:string}> $files
     * @return array<string,mixed>
     */
    public function preview(array $files, User $user): array
    {
        $records = [];
        foreach ($files as $f) {
            $records = array_merge($records, $this->reader->readFile($f['path'], $f['name']));
        }
        $merged = $this->merger->merge($records);

        $items = [];
        $cases = [];
        $unmatched = [];
        $unmapped = [];
        $n = 0;
        foreach ($merged['records'] as $rec) {
            $m = $this->matcher->match($rec);
            $row = ['reference' => $rec['reference'], 'country' => $rec['country'], 'title' => $rec['title'], 'files' => $rec['files'], 'status' => $m['status'],
                'method' => $m['method'], 'reason' => $m['reason'], 'project_id' => $m['project']?->id, 'docket_number' => $m['project']?->docket_number, 'candidates' => $m['candidates']];
            if ($m['status'] !== 'matched') {
                $unmatched[] = $row + ['application_number' => $rec['application_number'], 'client' => $rec['client']];
                $cases[] = $row + ['change_count' => 0];
                continue;
            }
            $found = $this->diff($rec, $m['project'], $unmapped);
            foreach ($found as $it) {
                $it['id'] = ++$n;
                $it['project_id'] = $m['project']->id;
                $it['docket_number'] = $m['project']->docket_number;
                $items[] = $it;
            }
            $cases[] = $row + ['change_count' => count($found)];
        }

        $token = (string) Str::uuid();
        Cache::put('dtreconcile:'.$token, ['user_id' => $user->id, 'items' => $items], 3600);

        return [
            'token' => $token,
            'summary' => [
                'files' => count($files), 'records' => count($merged['records']),
                'matched' => count(array_filter($cases, fn ($c) => $c['status'] === 'matched')), 'unmatched' => count($unmatched),
                'changes' => count($items), 'default_selected' => count(array_filter($items, fn ($i) => $i['default'])),
            ],
            'cases' => $cases,
            'items' => $items,
            'unmatched' => $unmatched,
            'unmapped_events' => $unmapped,
            'conflicts' => $merged['conflicts'],
        ];
    }

    /** @param array<int,array<string,mixed>> $unmapped @return array<int,array<string,mixed>> */
    private function diff(array $rec, Project $project, array &$unmapped): array
    {
        $project->loadMissing('patentApplication');
        $app = $project->patentApplication;
        $office = strtoupper((string) $project->patent_office_code);
        $today = Carbon::today();
        $items = [];
        $status = (string) $rec['pto_status'];
        $flags = DocketTrakEvents::statusFlags($status, (string) $rec['patent_number']);
        $statusDate = $rec['pto_status_date'] ?: null;
        $add = function (string $kind, string $label, mixed $before, mixed $after, string $evidence, bool $default, array $payload = []) use (&$items) {
            $items[] = ['kind' => $kind, 'label' => $label, 'before' => $before, 'after' => $after, 'evidence' => $evidence, 'default' => $default, 'payload' => $payload];
        };

        // 1. application number
        $dtApp = trim((string) $rec['application_number']);
        $portalApp = trim((string) ($project->application_number ?: $app?->application_number));
        if ($dtApp !== '' && $app) {
            if ($portalApp === '') {
                $add('application_number', 'Application number', null, $dtApp, 'DocketTrak application number', true, ['before_raw' => '']);
            } elseif (DocketReference::normalizeApplicationNumber($dtApp) !== DocketReference::normalizeApplicationNumber($portalApp)) {
                $add('application_number', 'Application number differs', $portalApp, $dtApp, 'Different number in DocketTrak: check the file before ticking (a divisional can carry its parent\'s number).', false, ['before_raw' => $portalApp]);
            }
        }

        // 2. patent number and 3. grant
        $granted = $flags['granted'];
        if ($app && $granted && $rec['patent_number'] !== '') {
            $have = trim((string) $app->grant_number);
            if ($have === '') {
                $add('patent_number', 'Patent number', null, $rec['patent_number'], 'DocketTrak patent number', true, ['before_raw' => '']);
            } elseif (DocketReference::normalizeApplicationNumber($have) !== DocketReference::normalizeApplicationNumber($rec['patent_number'])) {
                $add('patent_number', 'Patent number differs', $have, $rec['patent_number'], 'Different patent number in DocketTrak.', false, ['before_raw' => $have]);
            }
        }
        $grantOk = false;
        $grantPending = false;
        if ($app && $granted && $statusDate) {
            $grantOk = true;
            $type = $office === 'US' ? 'us_patent_issued' : 'granted';
            $current = $app->grant_date?->toDateString();
            if ($current !== $statusDate) {
                $dead = $this->regeneratedList($office);
                $notTuesday = $office === 'US' && Carbon::parse($statusDate)->dayOfWeekIso !== 2;
                $grantPending = true;
                $add('grant', $current ? 'Grant date corrected' : 'Grant recorded', $current ?? ($app->legal_status ?: 'not granted'), $statusDate,
                    'PTO status "'.Str::limit($status, 70).'" dated '.$statusDate.'. Recorded as the portal event "'.$type.'"; regenerates '.$dead.' and completes the grant stages.'
                    .($notTuesday ? ' Left unticked: US patents issue on Tuesdays and this date is not one, so it may not be the issue date.' : ''), ! $notTuesday,
                    ['event_type' => $type, 'date' => $statusDate, 'before_raw' => (string) $current, 'note' => 'DocketTrak PTO status: '.Str::limit($status, 120)]);
            }
        }

        // 4. closed or not handled
        if ($flags['close'] && ! in_array($project->status, ['Closed', 'Abandoned', 'Refused', 'Archived'], true)) {
            $add('close', 'Close the case', $project->status, 'Closed', 'PTO status "'.Str::limit($status, 80).'". Closing a case is left unticked.', false, ['before_raw' => (string) $project->status]);
        }

        // 5. renewals paid
        $paid = DocketTrakEvents::paidThrough($status);
        if ($app && $paid && ! $flags['close']) {
            $year = $office === 'US' ? [1 => 4, 2 => 8, 3 => 12][$paid] ?? null : $paid;
            $max = (int) RenewalSchedule::where('patent_application_id', $app->id)->where('status', 'Paid')->max('renewal_year');
            if ($year && $year > $max && $statusDate) {
                $add('renewal_paid', $office === 'US' ? DocketRules::maintenanceLabel($year).' paid' : 'Renewals paid through year '.$paid,
                    $max ? 'paid through year '.$max : 'no payment recorded', 'paid through year '.$year,
                    'PTO status "'.Str::limit($status, 80).'" dated '.$statusDate.'.'.(in_array($office, self::CALENDAR_OFFICES, true) ? ' Fixed calendar: later years keep their dates.' : ''), true,
                    ['year' => $year, 'date' => $statusDate]);
            }
        }

        // events
        $kindCounts = [];
        $levelExam = $flags['examined'];
        foreach ($rec['events'] as $e) {
            $c = DocketTrakEvents::classify($e['name']);
            $date = Carbon::parse($e['date']);
            $future = $date->greaterThanOrEqualTo($today);
            $kindCounts[$c['kind']] = ($kindCounts[$c['kind']] ?? 0) + 1;
            if ($c['class'] === 'office_action') {
                $levelExam = true;
            }
            switch ($c['kind']) {
                case 'internal_target':
                case 'rule_window':
                    break;
                case 'annuity':
                    if ($app && $c['annuity_no'] && $future && $office !== 'US') {
                        $row = RenewalSchedule::where('patent_application_id', $app->id)->where('renewal_year', $c['annuity_no'])->first();
                        if ($row && $row->status === 'Unpaid' && abs($row->due_date->diffInDays($date, false)) > 31) {
                            $other = RenewalSchedule::where('patent_application_id', $app->id)->get()->first(fn ($r) => abs($r->due_date->diffInDays($date, false)) <= 31);
                            $hint = $other ? ' The portal has this date as year '.$other->renewal_year.', so the year numbering differs (check the national-phase basis).' : '';
                            $add('annuity_date', 'Year '.$c['annuity_no'].' renewal date differs', $row->due_date->toDateString(), $e['date'],
                                'DocketTrak "'.$e['name'].'".'.$hint.' Left unticked: the portal date comes from a rule.', false, ['year' => $c['annuity_no'], 'before_raw' => $row->due_date->toDateString()]);
                        } elseif (! $row) {
                            $add('annuity_date', 'Year '.$c['annuity_no'].' renewal missing in the portal', null, $e['date'], 'DocketTrak "'.$e['name'].'" has no portal row. Add it from the case, or confirm the basis first.', false, ['year' => 0]);
                        }
                    }
                    break;
                case 'occurrence':
                    if ($office === 'US' && stripos($e['name'], 'notice of allowance') !== false && ! $future && $app
                        && ! DocketEvent::where('patent_application_id', $app->id)->where('event_type', 'us_notice_of_allowance')->exists()) {
                        $add('occurrence', 'Notice of Allowance', null, $e['date'], 'DocketTrak "'.$e['name'].'" dated '.$e['date'].'.', true, ['event_type' => 'us_notice_of_allowance', 'date' => $e['date']]);
                    }
                    break;
                case 'deadline':
                    if (! $future || ($grantPending && $c['class'] === 'form27')) {
                        break;
                    }
                    $same = DocketDeadline::where(fn ($q) => $q->where('project_id', $project->id)->when($app, fn ($qq) => $qq->orWhere('patent_application_id', $app->id)))
                        ->where(fn ($q) => $q->whereDate('due_date', $e['date'])->orWhereDate('extended_due_date', $e['date']))->exists();
                    if ($same) {
                        break;
                    }
                    $near = $c['class'] === 'other' ? null : DocketDeadline::where(fn ($q) => $q->where('project_id', $project->id)->when($app, fn ($qq) => $qq->orWhere('patent_application_id', $app->id)))
                        ->where('status', 'Open')->current()->get()->first(fn ($d) => DocketTrakEvents::eventClass(strtolower($d->title)) === $c['class']);
                    if ($near) {
                        $add('deadline_change', 'Deadline date differs: '.$near->title, $near->due_date->toDateString(), $e['date'], 'DocketTrak "'.$e['name'].'". Left unticked: the portal rule date stands unless you tick.', false,
                            ['deadline_id' => $near->id, 'before_raw' => $near->due_date->toDateString()]);
                    } else {
                        $add('deadline_add', 'Add deadline: '.$c['title'], null, $e['date'], 'DocketTrak "'.$e['name'].'" (legal date).', true, ['title' => $c['title'], 'date' => $e['date']]);
                    }
                    break;
                default:
                    $unmapped[] = ['docket_number' => $project->docket_number, 'event' => $e['name'], 'date' => $e['date']];
            }
        }

        // workflow stage: forward only, from the strongest evidence that is not already a grant
        if (! $grantOk) {
            $level = $levelExam ? 'examination' : ($dtApp !== '' || $portalApp !== '' ? 'filed' : null);
            if ($level) {
                [, $current, $target] = $this->stageFit($project, $level);
                if ($target && $current && $target->sequence_order > $current->sequence_order) {
                    $add('stage', 'Workflow stage', $current->stage_name, $target->stage_name,
                        $level === 'examination' ? 'An examination report or office action is on the DocketTrak record.' : 'The application is filed (application number present).', true,
                        ['level' => $level, 'before_raw' => $current->stage_name]);
                } elseif (! $target && $current && $level === 'examination') {
                    $add('stage', 'Workflow stage: no matching stage', $current->stage_name, null, 'This case\'s stage list has no examination stage, so the stage is left as it is.', false, ['level' => 'none']);
                }
            }
        }

        return $items;
    }

    private function regeneratedList(string $office): string
    {
        return $office === 'US' ? 'the maintenance-fee windows' : 'Form 27 and the renewal schedule';
    }

    /** @return array{0:\Illuminate\Support\Collection,1:?ProjectStage,2:?ProjectStage} */
    private function stageFit(Project $project, string $level): array
    {
        $stages = $project->stages()->orderBy('sequence_order')->get();
        $current = $stages->firstWhere('status', 'In Progress') ?? $stages->firstWhere('status', 'Pending') ?? $stages->last();
        $words = self::STAGE_WORDS[$level];
        $target = $stages->first(fn ($s) => collect($words)->contains(fn ($w) => str_contains(strtolower($s->stage_name), $w)) && ! str_contains(strtolower($s->stage_name), 'draft'));
        if (! $target && $level === 'examination') {
            // the generic foreign list ends "Filed with IPO" > "Completed - Awaiting Publication": an examination report means filing is done
            $target = $stages->last(fn ($s) => str_contains(strtolower($s->stage_name), 'awaiting publication'));
        }

        return [$stages, $current, $target];
    }

    /**
     * @param int[] $accepted item ids
     * @return array{applied:array<int,array<string,mixed>>,skipped:array<int,array<string,mixed>>}
     */
    public function apply(string $token, array $accepted, User $user, ?string $ip = null, ?string $agent = null): array
    {
        $cached = Cache::get('dtreconcile:'.$token);
        abort_unless($cached && (int) $cached['user_id'] === (int) $user->id, 422, 'This preview has expired. Upload the files again.');
        $take = array_flip(array_map('intval', $accepted));
        $byProject = [];
        foreach ($cached['items'] as $it) {
            if (isset($take[$it['id']])) {
                $byProject[$it['project_id']][] = $it;
            }
        }
        $applied = [];
        $skipped = [];
        foreach ($byProject as $projectId => $list) {
            usort($list, fn ($a, $b) => array_search($a['kind'], self::ORDER, true) <=> array_search($b['kind'], self::ORDER, true));
            try {
                DB::transaction(function () use ($projectId, $list, $user, $ip, $agent, &$applied, &$skipped) {
                    foreach ($list as $it) {
                        $project = Project::with('patentApplication')->findOrFail($projectId);
                        $why = $this->applyOne($it, $project, $user, $ip, $agent);
                        if ($why === null) {
                            $applied[] = ['id' => $it['id'], 'docket_number' => $it['docket_number'], 'label' => $it['label']];
                            AuditLog::create(['user_id' => $user->id, 'action' => 'dockettrak_reconcile', 'subject_type' => 'Project', 'subject_id' => $projectId,
                                'metadata' => ['kind' => $it['kind'], 'before' => $it['before'], 'after' => $it['after'], 'evidence' => $it['evidence']], 'ip_address' => $ip, 'user_agent' => $agent]);
                        } else {
                            $skipped[] = ['id' => $it['id'], 'docket_number' => $it['docket_number'], 'label' => $it['label'], 'reason' => $why];
                        }
                    }
                });
            } catch (\Throwable $e) {
                foreach ($list as $it) {
                    $skipped[] = ['id' => $it['id'], 'docket_number' => $it['docket_number'], 'label' => $it['label'], 'reason' => 'Failed and rolled back: '.$e->getMessage()];
                }
                $applied = array_values(array_filter($applied, fn ($a) => ! in_array($a['id'], array_column($list, 'id'), true)));
            }
        }

        return ['applied' => $applied, 'skipped' => $skipped];
    }

    /** @return ?string null when applied, else the reason it was skipped */
    private function applyOne(array $it, Project $project, User $user, ?string $ip, ?string $agent): ?string
    {
        $app = $project->patentApplication;
        $p = $it['payload'];
        $office = strtoupper((string) $project->patent_office_code);
        switch ($it['kind']) {
            case 'application_number':
                if (! $app || trim((string) ($project->application_number ?: $app->application_number)) !== (string) $p['before_raw']) {
                    return 'The application number changed in the portal after the preview.';
                }
                $app->update(['application_number' => $it['after']]);
                $project->update(['application_number' => $it['after']]);

                return null;
            case 'patent_number':
                if (! $app || trim((string) $app->grant_number) !== (string) $p['before_raw']) {
                    return 'The patent number changed in the portal after the preview.';
                }
                $app->update(['grant_number' => $it['after']]);

                return null;
            case 'grant':
            case 'occurrence':
                if (! $app) {
                    return 'No patent application on the case.';
                }
                if ($it['kind'] === 'grant' && (string) $app->grant_date?->toDateString() !== (string) $p['before_raw']) {
                    return 'The grant date changed in the portal after the preview.';
                }
                DocketRules::recordEvent($p['event_type'], Carbon::parse($p['date']), $project->id, $app->id, $p['note'] ?? 'From DocketTrak export', $user->id);

                return null;
            case 'close':
                if ($project->status !== $p['before_raw']) {
                    return 'The case status changed in the portal after the preview.';
                }
                $project->update(['status' => 'Closed']);

                return null;
            case 'renewal_paid':
                if (! $app) {
                    return 'No patent application on the case.';
                }
                $svc = app(RenewalPaymentService::class);
                $date = Carbon::parse($p['date']);
                if ($office === 'US') {
                    $svc->recordUsMaintenance($project, $app, (int) $p['year'], $date, 'From DocketTrak PTO status', $user, $ip, $agent);
                } elseif (in_array($office, self::CALENDAR_OFFICES, true)) {
                    $svc->recordOnCalendar($project, $app, (int) $p['year'], $date, 'From DocketTrak PTO status', $user, $ip, $agent);
                } else {
                    $svc->record($project, $app, (int) $p['year'], $date, 'From DocketTrak PTO status', $user, $ip, $agent);
                }

                return null;
            case 'annuity_date':
                $row = $app && $p['year'] ? RenewalSchedule::where('patent_application_id', $app->id)->where('renewal_year', $p['year'])->first() : null;
                if (! $row) {
                    return 'There is no portal row for this year; add it from the case.';
                }
                if ($row->status !== 'Unpaid' || $row->due_date->toDateString() !== (string) $p['before_raw']) {
                    return 'The renewal row changed in the portal after the preview.';
                }
                $row->update(['due_date' => $it['after']]);

                return null;
            case 'deadline_add':
                DocketDeadline::create([
                    'project_id' => $project->id, 'ip_record_id' => $project->ip_record_id, 'patent_application_id' => $app?->id,
                    'title' => $p['title'], 'legal_basis' => 'DocketTrak export', 'due_date' => $p['date'], 'statutory_due_date' => $p['date'],
                    'source_type' => 'Manual', 'review_status' => 'Approved', 'status' => 'Open',
                    'risk_level' => Carbon::parse($p['date'])->lessThanOrEqualTo(Carbon::today()->addDays(30)) ? 'High' : 'Medium',
                    'notes' => 'Added from the DocketTrak export',
                ]);

                return null;
            case 'deadline_change':
                $d = DocketDeadline::find($p['deadline_id']);
                if (! $d || $d->status !== 'Open' || $d->due_date->toDateString() !== (string) $p['before_raw']) {
                    return 'The deadline changed in the portal after the preview.';
                }
                $d->update(['due_date' => $it['after'], 'operational_adjustment' => 'manual', 'notes' => trim(($d->notes ? $d->notes."\n" : '').'Date set from the DocketTrak export (was '.$p['before_raw'].')')]);

                return null;
            case 'stage':
                if (($p['level'] ?? 'none') === 'none') {
                    return 'No matching stage.';
                }
                [, $current, $target] = $this->stageFit($project, $p['level']);
                if (! $target || ! $current || $current->stage_name !== $p['before_raw'] || $target->sequence_order <= $current->sequence_order) {
                    return 'The stage changed in the portal after the preview.';
                }
                $when = $p['level'] === 'filed' && $app?->filing_date ? Carbon::parse($app->filing_date) : Carbon::today();
                app(StageDates::class)->moveTo($project, $target, 'dockettrak', $when, $user->id);

                return null;
        }

        return 'Unknown change type.';
    }
}
