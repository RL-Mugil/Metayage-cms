<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Model;

class ExternalSyncProposal extends Model
{
    use BelongsToFirm;

    protected $fillable = [
        'project_id', 'patent_application_id', 'source', 'kind', 'event_type', 'proposed_date', 'current_date', 'reference',
        'payload', 'status', 'decided_by_id', 'decided_at', 'decision_note', 'fetched_at',
    ];

    protected $casts = ['proposed_date' => 'date', 'current_date' => 'date', 'payload' => 'array', 'decided_at' => 'datetime', 'fetched_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }
}
