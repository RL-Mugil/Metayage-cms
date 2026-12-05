<?php

namespace App\Services;

use App\Models\DeadlineRuleDefinition;
use App\Models\DocketDeadline;
use App\Models\DocketEvent;
use App\Models\OfficeHoliday;
use App\Models\PatentApplication;
use App\Models\Project;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DeadlineRuleEngine
{
    /** Dates a rule can count from. event_date is always known; the others come from the patent application. */
    public const ANCHORS = ['event_date' => 'Event date', 'filing_date' => 'Filing date', 'priority_date' => 'Priority date', 'publication_date' => 'Publication date', 'grant_date' => 'Grant date'];

    public const ADJUSTMENTS = ['none' => 'No adjustment', 'next_business_day' => 'Next business day', 'previous_business_day' => 'Previous business day'];

    /**
     * @return array{rule_code:string,version:string,anchor_date:string,statutory_due_date:string,adjusted_due_date:string,outer_limit_date:?string,trace:array<string,mixed>}
     */
    public function simulateRule(DeadlineRuleDefinition $rule, Carbon $anchor): array
    {
        $statutory = $this->offset($anchor, $rule->offset_unit, $rule->offset_value);
        $adjusted = $this->adjust($statutory, (string) $rule->adjust_rule, (string) $rule->jurisdiction);
        $outer = $rule->outer_offset_value === null ? null : $this->offset($anchor, $rule->outer_offset_unit ?: $rule->offset_unit, $rule->outer_offset_value);

        return ['rule_code' => $rule->rule_code, 'version' => $rule->version, 'anchor_date' => $anchor->toDateString(),
            'statutory_due_date' => $statutory->toDateString(), 'adjusted_due_date' => $adjusted->toDateString(), 'due_date' => $adjusted->toDateString(),
            'outer_limit_date' => $outer?->toDateString(),
            'trace' => ['unit' => $rule->offset_unit, 'offset' => $rule->offset_value, 'adjust_rule' => $rule->adjust_rule ?: 'none', 'outer_offset' => $rule->outer_offset_value, 'outer_unit' => $rule->outer_offset_unit ?: $rule->offset_unit]];
    }

    /** Approved rules for this office and event that apply to the service (a rule with no service applies to all). */
    public function activeRules(string $jurisdiction, string $eventType, Carbon $eventDate, ?string $serviceCode = null): Collection
    {
        return DeadlineRuleDefinition::query()
            ->where('jurisdiction', strtoupper($jurisdiction))
            ->where('event_type', $eventType)
            ->where(fn ($q) => $q->whereNull('service_code')->orWhere('service_code', strtoupper((string) $serviceCode)))
            ->where('status', 'Approved')
            ->whereNotNull('approved_by')->whereNotNull('approved_at')
            ->whereDate('effective_from', '<=', $eventDate)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $eventDate))
            ->orderBy('rule_code')->get();
    }

    /** Titles of built-in deadlines an approved rule switches off for this office, event and service. @return string[] */
    public function suppressedTitles(string $jurisdiction, string $eventType, Carbon $eventDate, ?string $serviceCode = null): array
    {
        return $this->activeRules($jurisdiction, $eventType, $eventDate, $serviceCode)->where('suppress_builtin', true)
            ->map(fn ($r) => mb_strtolower($r->title))->values()->all();
    }

    public function generate(DocketEvent $event, ?Project $project, ?PatentApplication $application): Collection
    {
        $jurisdiction = strtoupper((string) ($project?->patent_office_code ?: $application?->jurisdiction ?: 'IN'));
        $eventDate = Carbon::parse($event->event_date);

        $have = $event->deadlines()->pluck('title')->map(fn ($t) => mb_strtolower($t))->all();

        return $this->activeRules($jurisdiction, $event->event_type, $eventDate, $project?->service_code)
            ->reject(fn (DeadlineRuleDefinition $rule) => $rule->suppress_builtin || in_array(mb_strtolower($rule->title), $have, true))
            ->values()->map(function (DeadlineRuleDefinition $rule) use ($event, $project, $application, $jurisdiction, $eventDate) {
                $anchor = $this->anchorDate($rule, $application, $eventDate);
                if (! $anchor) {
                    return null; // the date this rule counts from is not known yet
                }
                $statutory = $this->offset($anchor, $rule->offset_unit, $rule->offset_value);
                $due = $this->adjust($statutory, (string) $rule->adjust_rule, $jurisdiction);
                $outer = $rule->outer_offset_value === null ? null
                    : $this->offset($anchor, $rule->outer_offset_unit ?: $rule->offset_unit, $rule->outer_offset_value);

                return DocketDeadline::create([
                    'docket_event_id' => $event->id,
                    'project_id' => $project?->id,
                    'ip_record_id' => $project?->ip_record_id,
                    'patent_application_id' => $application?->id,
                    'deadline_rule_definition_id' => $rule->id,
                    'title' => $rule->title,
                    'legal_basis' => $rule->legal_basis,
                    'source_type' => 'System Rule',
                    'rule_code' => $rule->rule_code,
                    'rule_version' => $rule->version,
                    'risk_level' => $rule->risk_level ?: 'Critical',
                    'calculation_trace' => [
                        'jurisdiction' => $jurisdiction,
                        'right_type' => $rule->right_type,
                        'service_code' => $rule->service_code,
                        'trigger_event' => $event->event_type,
                        'trigger_date' => $eventDate->toDateString(),
                        'anchor_field' => $rule->anchor_field,
                        'anchor_date' => $anchor->toDateString(),
                        'offset_unit' => $rule->offset_unit,
                        'offset_value' => $rule->offset_value,
                        'adjust_rule' => $rule->adjust_rule ?: 'none',
                        'statutory_date' => $statutory->toDateString(),
                        'calculated_due_date' => $due->toDateString(),
                        'calculated_outer_limit' => $outer?->toDateString(),
                        'approved_rule_id' => $rule->id,
                    ],
                    'review_status' => 'Unreviewed',
                    'due_date' => $due,
                    'statutory_due_date' => $statutory,
                    'extended_due_date' => $outer,
                    'status' => 'Open',
                ]);
            })->filter()->values();
    }

    private function anchorDate(DeadlineRuleDefinition $rule, ?PatentApplication $application, Carbon $eventDate): ?Carbon
    {
        $field = (string) $rule->anchor_field;
        if ($field === '' || $field === 'event_date') {
            return $eventDate->copy();
        }
        $value = $application?->{$field};
        if ($value) {
            return Carbon::parse($value);
        }

        // legacy behaviour: a priority-date rule on a case with no priority date counts from the event
        return $field === 'priority_date' ? $eventDate->copy() : null;
    }

    private function offset(Carbon $anchor, string $unit, int $value): Carbon
    {
        return match ($unit) {
            'days' => $anchor->copy()->addDays($value),
            'years' => $anchor->copy()->addYears($value),
            default => $anchor->copy()->addMonthsNoOverflow($value),
        };
    }

    /** Moves a date off weekends and the office's listed holidays; the statutory date itself is kept separately. */
    public function adjust(Carbon $date, string $rule, string $office): Carbon
    {
        if (! in_array($rule, ['next_business_day', 'previous_business_day'], true)) {
            return $date->copy();
        }
        $holidays = OfficeHoliday::where('office', strtoupper($office))->whereBetween('holiday_date', [$date->copy()->subDays(30), $date->copy()->addDays(30)])
            ->pluck('holiday_date')->map(fn ($d) => $d->toDateString())->all();
        $step = $rule === 'next_business_day' ? 1 : -1;
        $d = $date->copy();
        for ($i = 0; $i < 30 && ($d->isWeekend() || in_array($d->toDateString(), $holidays, true)); $i++) {
            $d->addDays($step);
        }

        return $d;
    }
}
