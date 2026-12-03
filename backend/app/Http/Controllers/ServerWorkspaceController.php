<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Services\ServerWorkspaceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Throwable;

class ServerWorkspaceController extends Controller
{
    public function __construct(private ServerWorkspaceService $workspace) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        try { return response()->json(['data' => $this->workspace->list((string) $request->query('path', ''), (string) $request->query('query', ''), (string) $request->query('sort', 'name'), (string) $request->query('direction', 'asc'), $request->boolean('trash'))]); }
        catch (Throwable $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function upload(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request); $request->validate(['path' => 'nullable|string|max:1000', 'file' => 'required|file|max:25600']);
        try { $path = $this->workspace->upload((string) $request->input('path', ''), $request->file('file')); $this->audit($request, 'server_workspace_upload', $path); return response()->json(['path' => $path], 201); }
        catch (Throwable $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function folder(Request $request): JsonResponse { return $this->mutate($request, 'server_workspace_create_folder', fn () => $this->workspace->createFolder((string) $request->input('path', ''), (string) $request->input('name', ''))); }
    public function rename(Request $request): JsonResponse { return $this->mutate($request, 'server_workspace_rename', fn () => $this->workspace->rename((string) $request->input('path', ''), (string) $request->input('name', ''))); }
    public function move(Request $request): JsonResponse { return $this->mutate($request, 'server_workspace_move', fn () => $this->workspace->move((string) $request->input('path', ''), (string) $request->input('destination', ''))); }
    public function trash(Request $request): JsonResponse { return $this->mutate($request, 'server_workspace_trash', fn () => $this->workspace->trash((string) $request->input('path', ''))); }
    public function restore(Request $request): JsonResponse { return $this->mutate($request, 'server_workspace_restore', fn () => $this->workspace->restore((string) $request->input('path', ''))); }

    public function file(Request $request)
    {
        $this->authorizeSuperAdmin($request);
        try { $path = $this->workspace->file((string) $request->query('path', '')); $this->audit($request, 'server_workspace_download', (string) $request->query('path', '')); return Response::file($path, ['Content-Disposition' => $request->boolean('download') ? 'attachment; filename="'.basename($path).'"' : 'inline; filename="'.basename($path).'"']); }
        catch (Throwable $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    public function activity(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        return response()->json(['data' => AuditLog::query()->where('action', 'like', 'server_workspace_%')->latest()->limit(100)->get(['id', 'action', 'metadata', 'user_id', 'created_at'])]);
    }

    private function mutate(Request $request, string $action, callable $callback): JsonResponse
    {
        $this->authorizeSuperAdmin($request);
        try { $path = $callback(); $this->audit($request, $action, $path); return response()->json(['path' => $path]); }
        catch (Throwable $e) { return response()->json(['message' => $e->getMessage()], 422); }
    }

    private function audit(Request $request, string $action, string $path): void
    {
        DB::transaction(fn () => AuditLog::create(['user_id' => $request->user()->id, 'action' => $action, 'subject_type' => 'ServerWorkspace', 'subject_id' => 0, 'metadata' => ['path' => $path], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]));
    }

    private function authorizeSuperAdmin(Request $request): void { abort_unless($request->user()?->role === 'super_admin', 403); }
}
