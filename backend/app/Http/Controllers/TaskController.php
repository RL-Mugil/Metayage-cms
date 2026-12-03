<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\AuditLog;
use App\Http\PaginationHelper;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use App\Services\GoogleCalendarService;

class TaskController extends Controller
{
    public function inertiaIndex(Request $request)
    {
        return Inertia::render('Tasks');
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = Task::with('project', 'assignee', 'documents:id,file_name')
            ->visibleTo($user, $request->attributes->get('portal_client'));

        if ($request->filled('status') && $request->status !== 'All') {
            $query->where('status', $request->status);
        }
        if (in_array($request->input('owner'), ['client', 'firm'], true)) {
            $query->where('owner', $request->input('owner'));
        }
        if ($request->filled('search')) {
            $like = '%'.addcslashes(trim((string) $request->search), '%_\\').'%';
            $query->where(fn ($q) => $q->where('title', 'ilike', $like)
                ->orWhereHas('project', fn ($p) => $p->where('docket_number', 'ilike', $like)));
        }

        // Sorting: whitelisted columns only; related names sort by a sub-select. Undated tasks always last.
        $dir = strtolower((string) $request->input('sort_dir')) === 'desc' ? 'desc' : 'asc';
        match ((string) $request->input('sort_by')) {
            'title' => $query->orderBy('title', $dir),
            'status' => $query->orderBy('status', $dir),
            'priority' => $query->orderByRaw("CASE priority WHEN 'Critical' THEN 1 WHEN 'High' THEN 2 WHEN 'Normal' THEN 3 WHEN 'Medium' THEN 3 ELSE 4 END ".$dir),
            'owner' => $query->orderBy('owner', $dir),
            'project' => $query->orderBy(Project::select('docket_number')->whereColumn('projects.id', 'tasks.project_id'), $dir),
            'assignee' => $query->orderBy(\App\Models\User::select('name')->whereColumn('users.id', 'tasks.assignee_id'), $dir),
            'created_at' => $query->orderBy('created_at', $dir),
            default => $query->orderByRaw('due_date IS NULL')->orderBy('due_date', $request->filled('sort_by') ? $dir : 'asc'),
        };
        $query->orderBy('id', 'desc');
        $page = PaginationHelper::paginate($query, $request);

        // A client (or inventor) sees every task on their cases, but only the safe view of it.
        if ($user->isClientRole() || $user->isInventor()) {
            $page['data'] = collect($page['data'])->map(fn ($task) => $task->clientView())->values();
        }

        return response()->json($page);
    }

    /** One task by id (the page's ?open= deep link), in the shape this user may see. */
    public function show(Request $request, $id)
    {
        $user = $request->user();
        $task = Task::with('project', 'assignee', 'documents:id,file_name')->visibleTo($user, $request->attributes->get('portal_client'))->findOrFail($id);

        return response()->json($user->isClientRole() || $user->isInventor() ? $task->clientView() : $task);
    }

    /**
     * A client acts on a task that is theirs (owner = client): upload what is asked and/or mark their part
     * done. It then waits for the firm to review. Firm-owned tasks cannot be touched, only asked about.
     */
    public function clientAction(Request $request, $id)
    {
        $user = $request->user();
        abort_unless($user->isClientRole(), 403);
        $task = Task::with('project', 'documents:id,file_name')->visibleTo($user, $request->attributes->get('portal_client'))->findOrFail($id);
        abort_unless($task->owner === 'client', 403, 'This task is with us. Use "Ask us" to request an update.');
        abort_if($task->status === 'Completed', 422, 'This task is already completed.');

        $data = $request->validate([
            'action' => 'required|in:upload,done',
            'document_ids' => 'nullable|array|max:10',
            'document_ids.*' => 'integer',
            'note' => 'nullable|string|max:2000',
        ]);
        $documentIds = collect($data['document_ids'] ?? [])->unique()->values();
        if ($documentIds->isNotEmpty()) {
            abort_unless(\App\Support\ClientAccess::can($user, 'documents'), 403, 'Your portal access does not include documents.');
            // Only documents on this client's own case (or that this login uploaded itself).
            $allowed = \App\Models\Document::whereIn('id', $documentIds)->where(fn ($q) => $q->where('project_id', $task->project_id)->orWhere('uploaded_by_id', $user->id))->pluck('id');
            abort_unless($allowed->count() === $documentIds->count(), 422, 'One of those documents is not on this case.');
        }
        if ($data['action'] === 'upload') {
            abort_if($documentIds->isEmpty(), 422, 'Choose or upload a document first.');
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($task, $documentIds, $data, $user, $request) {
            if ($documentIds->isNotEmpty()) {
                $task->documents()->syncWithoutDetaching($documentIds->all());
            }
            $task->update(['status' => 'Review']);   // the client has done their part; the firm checks it
            AuditLog::create(['user_id' => $user->id, 'action' => 'client_task_'.$data['action'], 'subject_type' => 'Task', 'subject_id' => $task->id,
                'metadata' => ['documents' => $documentIds->all(), 'note' => $data['note'] ?? null], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
            $notify = collect([$task->assignee_id, $task->reviewer_id, $task->project?->assigned_manager_id, $task->project?->patent_engineer_id])->filter()->unique()->values();
            $did = $data['action'] === 'upload' ? 'uploaded for' : 'marked done';
            $note = ! empty($data['note']) ? ': '.mb_substr($data['note'], 0, 200) : '.';
            \App\Support\Notifier::push($notify->all(), 'task_client_done', 'Client completed a task',
                $user->name.' has '.$did.' "'.$task->title.'"'.$note, '/tasks', ['task_id' => $task->id]);
        });
        Cache::increment('dashboard_v');

        return response()->json($task->fresh(['project', 'documents:id,file_name'])->clientView());
    }

    public function store(StoreTaskRequest $request)
    {
        $user = $request->user();
        $this->authorize('create', \App\Models\Task::class);
        $validated = $request->validated();

        if ($user->isGalvanizer()) {
            $project = Project::findOrFail($validated['project_id']);
            if (! $user->canAccessCircle($project->circle)) {
                return response()->json(['message' => 'Selected case is outside your assigned circle.'], 403);
            }
        }

        $documentIds = $validated['document_ids'] ?? [];
        unset($validated['document_ids']);

        $validated['assignee_id']   = $validated['assignee_id'] ?? $user->id;
        $validated['reviewer_id']   = $validated['reviewer_id'] ?? $user->id;
        $validated['assigned_by_id'] = $user->id;
        $validated['status'] = 'Pending';

        $task = Task::create($validated);
        if ($documentIds) {
            $task->documents()->sync($documentIds);
        }
        $task->load('documents:id,file_name');

        // In-app notification for the assignee (skip if assigning to self)
        if ($task->assignee_id && $task->assignee_id !== $user->id) {
            \App\Support\Notifier::push(
                $task->assignee_id,
                'task_assigned',
                'Task Assigned',
                "{$user->name} assigned you: {$task->title}",
                '/tasks',
                ['task_id' => $task->id],
            );
        }

        // Audit Log
        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'create',
            'subject_type' => 'Task',
            'subject_id' => $task->id,
            'metadata' => ['title' => $task->title],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        // Sync to Google Tasks if assignee has connected their Google account
        if ($task->due_date && $task->assignee_id) {
            rescue(fn () => app(GoogleCalendarService::class)->syncTaskItem($task->fresh()->load('assignee', 'project')));
        }

        Cache::increment('dashboard_v');
        return response()->json($task, 201);
    }

    public function update(UpdateTaskRequest $request, $id)
    {
        $user = $request->user();
        $task = Task::findOrFail($id);
        $this->authorize('update', $task);
        $validated = $request->validated();

        $previousAssignee = $task->assignee_id;
        $previousStatus   = $task->status;
        $previousDue      = $task->due_date ? $task->due_date->toDateString() : null;
        $previousGTaskId  = $task->google_task_id;

        $documentIdsProvided = array_key_exists('document_ids', $validated);
        $documentIds = $validated['document_ids'] ?? [];
        unset($validated['document_ids']);

        $task->update($validated);
        if ($documentIdsProvided) {
            $task->documents()->sync($documentIds);
        }

        // Notify the new assignee when a task is reassigned to someone else.
        if (array_key_exists('assignee_id', $validated)
            && $task->assignee_id
            && (int) $task->assignee_id !== (int) $previousAssignee
            && (int) $task->assignee_id !== (int) $user->id) {
            \App\Support\Notifier::push(
                $task->assignee_id,
                'task_assigned',
                'Task reassigned to you',
                "{$user->name} reassigned you: {$task->title}",
                '/tasks',
                ['task_id' => $task->id],
            );
        }

        // Audit Log
        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'update',
            'subject_type' => 'Task',
            'subject_id' => $task->id,
            'metadata' => $validated,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $freshTask   = $task->fresh()->load('assignee', 'project');
        $gcalService = app(GoogleCalendarService::class);

        $nowCompleted  = $freshTask->status === 'Completed' && $previousStatus !== 'Completed';
        $dueChanged    = array_key_exists('due_date', $validated)
            && ($freshTask->due_date ? $freshTask->due_date->toDateString() : null) !== $previousDue;
        $assigneeSwapped = array_key_exists('assignee_id', $validated)
            && (int) $freshTask->assignee_id !== (int) $previousAssignee;

        rescue(function () use ($gcalService, $freshTask, $nowCompleted, $dueChanged, $assigneeSwapped, $previousAssignee, $previousGTaskId) {
            if ($nowCompleted) {
                // Mark complete in Google Tasks for the assignee
                if ($previousGTaskId && $freshTask->assignee) {
                    $gcalService->markGoogleTaskComplete($freshTask->assignee, $previousGTaskId);
                }
                return;
            }

            if ($assigneeSwapped && $previousGTaskId) {
                // Remove old assignee's task; new assignee gets one below
                $oldAssignee = \App\Models\User::find($previousAssignee);
                if ($oldAssignee) $gcalService->deleteTask($oldAssignee, $previousGTaskId);
                $freshTask->google_task_id = null;
                $freshTask->saveQuietly();
            }

            if ($dueChanged || $assigneeSwapped) {
                $gcalService->syncTaskItem($freshTask);
            }
        });

        Cache::increment('dashboard_v');
        return response()->json($task->load('documents:id,file_name'));
    }

    public function addTimeEntry(Request $request)
    {
        $user = $request->user();
        if ($user->isClientRole()) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'task_id' => 'nullable|exists:tasks,id',
            'duration_hours' => 'required|numeric|min:0.1',
            'entry_date' => 'required|date',
            'description' => 'required|string',
            'billable' => 'boolean',
        ]);

        if (! in_array($user->role, ['super_admin', 'partner', 'manager'])) {
            $project = Project::findOrFail($validated['project_id']);
            if ($user->isGalvanizer()) {
                if (! $user->canAccessCircle($project->circle)) {
                    return response()->json(['message' => 'Selected case is outside your assigned circle.'], 403);
                }
            } else {
            $isTeamMember = $project->assigned_manager_id === $user->id
                || $project->assigned_partner_id === $user->id
                || $project->patent_engineer_id === $user->id
                || $project->tasks()->where('assignee_id', $user->id)->exists();
            if (! $isTeamMember) {
                return response()->json(['message' => 'You are not assigned to this project.'], 403);
            }
            }
        }

        if (! empty($validated['task_id'])) {
            $task = Task::findOrFail($validated['task_id']);
            if ($task->project_id !== (int) $validated['project_id']) {
                return response()->json(['message' => 'The task does not belong to the selected project.'], 422);
            }
        }

        $validated['user_id'] = $user->id;
        $validated['status'] = 'Draft';

        $entry = TimeEntry::create($validated);

        // Increment actual hours on the task if present
        if ($entry->task_id) {
            $task = Task::find($entry->task_id);
            $task->increment('actual_hours', $entry->duration_hours);
        }

        // Audit Log
        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'time_log',
            'subject_type' => 'TimeEntry',
            'subject_id' => $entry->id,
            'metadata' => ['duration_hours' => $entry->duration_hours, 'project_id' => $entry->project_id],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json($entry, 201);
    }

    public function destroy(Request $request, $id)
    {
        $task = Task::findOrFail($id);
        $this->authorize('delete', $task);

        if ($task->google_task_id && $task->assignee_id) {
            rescue(fn () => app(GoogleCalendarService::class)->removeTaskItem($task->load('assignee')));
        }

        $task->delete();
        Cache::increment('dashboard_v');
        return response()->json(['message' => 'Task deleted']);
    }
}
