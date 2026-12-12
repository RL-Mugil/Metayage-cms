<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

class DeadlineRuleDefinition extends Model
{
    use BelongsToFirm;

    protected $fillable = [
        'rule_code', 'version', 'jurisdiction', 'right_type', 'event_type', 'title',
        'legal_basis', 'anchor_field', 'offset_unit', 'offset_value', 'outer_offset_value',
        'effective_from', 'effective_to', 'status', 'approved_by', 'approved_at',
        'source_type', 'parent_rule_id', 'created_by', 'service_code', 'adjust_rule', 'outer_offset_unit', 'risk_level', 'notes', 'suppress_builtin',
    ];

    protected $casts = [
        'suppress_builtin' => 'boolean', 'effective_from' => 'date', 'effective_to' => 'date', 'approved_at' => 'datetime',
    ];

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
