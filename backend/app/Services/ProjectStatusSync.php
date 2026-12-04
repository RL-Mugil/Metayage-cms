<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Project;

/**
 * Keeps a project's status in step with its workflow stage. A lifecycle stage can carry gate_criteria.project_status:
 * the status the project takes while that stage is the active one (Open, In Progress, On Hold ...). A project whose
 * stages carry none (the older lists) is never touched. Closed, Granted, Refused, Abandoned, Completed and Archived
 * are never reopened by a stage move; when every stage is complete the project becomes Completed.
 */
class ProjectStatusSync
{
    private const TERMINAL = ['Granted', 'Refused', 'Abandoned', 'Closed', 'Completed', 'Archived'];

    public function sync(Project $project, ?int $userId = null, string $source = 'stage'): void
    {
        $current = (string) Project::withoutGlobalScopes()->whereKey($project->id)->value('status');
        if (\App\Support\CaseStatuses::isFinished($current)) {
            return;
        }
        $stages = $project->stages()->orderBy('sequence_order')->get();
        if ($stages->isEmpty() || $stages->every(fn ($s) => ! isset(($s->gate_criteria ?? [])['project_status']))) {
            return;
        }
        $active = $stages->firstWhere('status', 'In Progress') ?? $stages->firstWhere('status', 'Pending');
        $target = $active ? (($active->gate_criteria ?? [])['project_status'] ?? null) : 'Completed';
        if (! $target || $target === $current) {
            return;
        }
        $project->update(['status' => $target]);
        AuditLog::create([
            'user_id' => $userId, 'action' => 'status_auto', 'subject_type' => 'Project', 'subject_id' => $project->id,
            'metadata' => ['from' => $current, 'to' => $target, 'stage' => $active?->stage_name, 'source' => $source],
        ]);
    }
}
