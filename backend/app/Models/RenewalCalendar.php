<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Annual renewal calendar of a patent office (not India or the US). Only the approved columns are used by the docketing
 * engine; an edit waits in pending_changes until a different admin approves it. Falls back to config/renewal_calendars.php
 * when the table does not exist yet.
 */
class RenewalCalendar extends Model
{
    protected $fillable = ['office', 'first_year', 'last_year', 'early_months', 'grace_months', 'due_rule', 'stop_at_grant', 'anchor', 'starts', 'due_offset', 'first_early_months', 'source', 'source_url', 'pending_changes', 'pending_by', 'approved_by', 'approved_at'];

    protected $casts = ['stop_at_grant' => 'boolean', 'pending_changes' => 'array', 'approved_at' => 'datetime'];

    /** Fields an editor may change. */
    public const EDITABLE = ['first_year', 'last_year', 'early_months', 'grace_months', 'due_rule', 'stop_at_grant', 'anchor', 'starts', 'due_offset', 'first_early_months', 'source', 'source_url'];

    /** The calendar of an office in the shape the engine reads (first, last, early_months, ...), or null when none. */
    public static function configFor(string $office): ?array
    {
        $office = strtoupper($office);
        if (Schema::hasTable('renewal_calendars')) {
            $row = static::where('office', $office)->whereNotNull('approved_at')->first();

            return $row ? $row->toEngine() : null;
        }

        return config('renewal_calendars.'.$office);
    }

    /** @return string[] */
    public static function offices(): array
    {
        return Schema::hasTable('renewal_calendars') ? static::whereNotNull('approved_at')->pluck('office')->all() : array_keys((array) config('renewal_calendars'));
    }

    public function toEngine(): array
    {
        return array_filter([
            'first' => (int) $this->first_year, 'last' => (int) $this->last_year, 'early_months' => (int) $this->early_months,
            'grace_months' => $this->grace_months === null ? null : (int) $this->grace_months, 'due_rule' => $this->due_rule,
            'stop_at_grant' => $this->stop_at_grant, 'source' => $this->source,
            'anchor' => $this->anchor ?: 'filing', 'starts' => $this->starts ?: 'pending', 'due_offset' => (int) $this->due_offset,
            'first_early_months' => $this->first_early_months === null ? null : (int) $this->first_early_months,
        ], fn ($v) => $v !== null);
    }
}
