<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    use BelongsToFirm, SoftDeletes;

    protected static function booted(): void
    {
        static::saved(function (self $project): void {
            if ($project->wasRecentlyCreated || $project->wasChanged(['docket_number', 'client_id'])) {
                app(\App\Services\ZohoUinLinker::class)->linkProject($project);
                // Finance register rows (from Zoho) whose UIN is this case's docket.
                rescue(fn () => app(\App\Services\ZohoRegisterImporter::class)->linkProject($project), null, false);
            }
        });
    }

    protected $fillable = [
        'project_code', 'matter_reference', 'client_id', 'ip_record_id', 'invention_family_id', 'project_type', 'project_name',
        'invention_title', 'technology_field', 'parent_project_id', 'priority_date',
        'assigned_partner_id', 'assigned_manager_id', 'assigned_team',
        'start_date', 'target_filing_date', 'hard_deadline',
        'idf_received_date', 'advance_payment_date', 'partial_payment_date', 'full_payment_date',
        'status', 'urgency', 'tags', 'tracker_status_synced_at',
        // IP matter fields
        'docket_number', 'original_docket', 'invention_number', 'docket_trak_ref', 'application_number', 'patent_office_code', 'service_code',
        'case_type', 'filing_date', 'patent_granted', 'secondary_manager_id', 'patent_engineer_id', 'notes', 'circle',
        'google_task_ids', 'patent_application_id', 'jurisdiction_lifecycle_template_id',
        'lifecycle_template_version', 'docket_reviewer_id', 'created_by_id',
    ];

    protected $casts = [
        'assigned_team'       => 'array',
        'tags'                => 'array',
        'priority_date'       => 'date',
        'start_date'          => 'date',
        'target_filing_date'  => 'date',
        'hard_deadline'       => 'date',
        'filing_date'         => 'date',
        'patent_granted'      => 'boolean',
        'idf_received_date'   => 'date',
        'advance_payment_date'=> 'date',
        'partial_payment_date'=> 'date',
        'full_payment_date'   => 'date',
        'google_task_ids'     => 'array',
        'tracker_status_synced_at' => 'datetime',
    ];

    /**
     * A renewal is an ordinary project row whose service code is REN (real data) or
     * RNF (code dictionary / auto-created engagements). Always check both.
     */
    public const RENEWAL_CODES = ['REN', 'RNF'];

    public function scopeRenewals(Builder $query): Builder
    {
        return $query->whereIn(\Illuminate\Support\Facades\DB::raw('UPPER(projects.service_code)'), self::RENEWAL_CODES);
    }

    /** Everything except renewals; rows with no service code stay in. */
    public function scopeExcludingRenewals(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereNull('projects.service_code')
            ->orWhereNotIn(\Illuminate\Support\Facades\DB::raw('UPPER(projects.service_code)'), self::RENEWAL_CODES));
    }

    public function isRenewal(): bool
    {
        return in_array(strtoupper((string) $this->service_code), self::RENEWAL_CODES, true);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /**
     * Cases a user created or is assigned to: PR, PCM, SCM, attorney, or a task
     * on the case. The visibility rule for case-scoped staff (see
     * User::seesOnlyOwnCases()); keep in sync with ProjectPolicy::view().
     */
    public function scopeAssignedTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('created_by_id', $userId)
            ->orWhere('patent_engineer_id', $userId)
            ->orWhere('assigned_manager_id', $userId)
            ->orWhere('secondary_manager_id', $userId)
            ->orWhere('assigned_partner_id', $userId)
            ->orWhereHas('tasks', fn ($t) => $t->where('assignee_id', $userId)));
    }

    public function isAssignedTo(int $userId): bool
    {
        return in_array($userId, array_map('intval', array_filter([
            $this->created_by_id, $this->patent_engineer_id, $this->assigned_manager_id,
            $this->secondary_manager_id, $this->assigned_partner_id,
        ])), true) || $this->tasks()->where('assignee_id', $userId)->exists();
    }

    public function ipRecord(): BelongsTo
    {
        return $this->belongsTo(IpRecord::class);
    }

    public function parentProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'parent_project_id');
    }

    public function patentApplication(): BelongsTo
    {
        return $this->belongsTo(PatentApplication::class, 'patent_application_id');
    }

    public function inventionFamily(): BelongsTo
    {
        return $this->belongsTo(InventionFamily::class);
    }

    public function lifecycleTemplate(): BelongsTo
    {
        return $this->belongsTo(JurisdictionLifecycleTemplate::class, 'jurisdiction_lifecycle_template_id');
    }

    public function docketReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'docket_reviewer_id');
    }

    /** Inventors named on this case, in filing order (project_inventors.sequence). */
    public function inventors(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Inventor::class, 'project_inventors')
            ->withPivot('sequence')->withTimestamps()->orderByPivot('sequence');
    }

    /** Replace the case's inventors with these ids, keeping the given order. */
    public function syncInventors(array $inventorIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $inventorIds)));
        // Only inventors visible in the current firm (Inventor's firm scope) can be linked.
        $allowed = Inventor::whereIn('id', $ids)->pluck('id')->all();
        $ordered = [];
        foreach (array_values(array_intersect($ids, $allowed)) as $position => $id) {
            $ordered[$id] = ['sequence' => $position];
        }
        $this->inventors()->sync($ordered);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_partner_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_manager_id');
    }

    public function stages(): HasMany
    {
        return $this->hasMany(ProjectStage::class)->orderBy('sequence_order');
    }

    /** The work-stage log (Lifecycle tab): stages started / completed on dates. */
    public function stageEvents(): HasMany
    {
        return $this->hasMany(ProjectStageEvent::class)->orderByDesc('event_date')->orderByDesc('id');
    }

    public function secondaryManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'secondary_manager_id');
    }

    public function patentEngineer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'patent_engineer_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}
