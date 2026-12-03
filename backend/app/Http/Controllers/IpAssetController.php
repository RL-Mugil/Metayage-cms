<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateShowcaseRequest;
use App\Http\Requests\UploadShowcaseFigureRequest;
use App\Http\Requests\UploadShowcaseGalleryRequest;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\InventionShowcase;
use App\Models\InventionShowcaseFigure;
use App\Models\Project;
use App\Services\IpAssetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "My IP Assets": a client's granted patents as a showcase and its pending ones with progress. Clients read
 * (published content only); firm staff write the showcase.
 */
class IpAssetController extends Controller
{
    public function __construct(private IpAssetService $assets)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isClientRole()) {
            $client = $request->attributes->get('portal_client') ?? Client::forUser($user);
            abort_unless($client, 403, 'No client record linked to your account.');
            $clientId = $client->id;
        } else {
            $request->validate(['client_id' => 'required|integer']);
            $clientId = Client::findOrFail((int) $request->input('client_id'))->id;
        }

        return response()->json($this->assets->forClient($clientId, $user->isClientRole()));
    }

    public function show(Request $request, int $project): JsonResponse
    {
        $p = $this->project($request, $project);

        return response()->json($this->assets->detail($p, $request->user()->isClientRole()));
    }

    public function update(UpdateShowcaseRequest $request, int $project): JsonResponse
    {
        $p = $this->project($request, $project);
        $data = $request->validated();

        DB::transaction(function () use ($p, $data, $request) {
            $showcase = $this->lockedShowcase($p, $request);
            $wasPublished = $showcase->published;
            $showcase->fill(collect($data)->only(['abstract', 'applications', 'advantages', 'uniqueness', 'claims'])->all());
            if (array_key_exists('published', $data)) {
                $showcase->published = (bool) $data['published'];
                $showcase->published_at = $showcase->published ? ($wasPublished ? $showcase->published_at : now()) : null;
            }
            $showcase->save();
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'update', 'subject_type' => 'InventionShowcase', 'subject_id' => $showcase->id,
                'metadata' => ['project_id' => $p->id, 'fields' => array_keys($data)], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json($this->assets->detail($p, false));
    }

    public function uploadFigure(UploadShowcaseFigureRequest $request, int $project): JsonResponse
    {
        $p = $this->project($request, $project);
        $file = $request->file('figure');
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$file->getMimeType()] ?? 'jpg';
        $path = $file->storeAs('showcase', 'fig-'.Str::uuid().'.'.$ext, 'public');

        DB::transaction(function () use ($p, $path, $request) {
            $showcase = $this->lockedShowcase($p, $request);
            $old = $showcase->main_figure_path;
            $showcase->main_figure_path = $path;
            $showcase->save();
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'upload_figure', 'subject_type' => 'InventionShowcase', 'subject_id' => $showcase->id,
                'metadata' => ['project_id' => $p->id, 'path' => $path], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
            if ($old) {
                Storage::disk('public')->delete($old);
            }
        });

        return response()->json($this->assets->detail($p, false));
    }

    /** Remove the main figure (the placeholder shows again). */
    public function removeFigure(Request $request, int $project): JsonResponse
    {
        abort_unless(in_array($request->user()?->role, ['super_admin', 'partner', 'manager', 'associate', 'paralegal', 'galvanizer'], true), 403);
        $p = $this->project($request, $project);

        DB::transaction(function () use ($p, $request) {
            $showcase = $this->lockedShowcase($p, $request);
            $old = $showcase->main_figure_path;
            $showcase->main_figure_path = null;
            $showcase->save();
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'remove_figure', 'subject_type' => 'InventionShowcase', 'subject_id' => $showcase->id,
                'metadata' => ['project_id' => $p->id, 'path' => $old], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
            if ($old) {
                Storage::disk('public')->delete($old);
            }
        });

        return response()->json($this->assets->detail($p, false));
    }

    /** Add one or more extra images to the showcase. */
    public function addGallery(UploadShowcaseGalleryRequest $request, int $project): JsonResponse
    {
        $p = $this->project($request, $project);
        $stored = [];
        foreach ($request->file('figures') as $file) {
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$file->getMimeType()] ?? 'jpg';
            $stored[] = $file->storeAs('showcase', 'gal-'.Str::uuid().'.'.$ext, 'public');
        }

        DB::transaction(function () use ($p, $stored, $request) {
            $showcase = $this->lockedShowcase($p, $request);
            $order = (int) $showcase->figures()->max('sort_order');
            foreach ($stored as $path) {
                $showcase->figures()->create(['path' => $path, 'caption' => $request->input('caption'), 'sort_order' => ++$order]);
            }
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'add_gallery_image', 'subject_type' => 'InventionShowcase', 'subject_id' => $showcase->id,
                'metadata' => ['project_id' => $p->id, 'paths' => $stored], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        });

        return response()->json($this->assets->detail($p, false));
    }

    public function deleteGallery(Request $request, int $project, int $figure): JsonResponse
    {
        abort_unless(in_array($request->user()?->role, ['super_admin', 'partner', 'manager', 'associate', 'paralegal', 'galvanizer'], true), 403);
        $p = $this->project($request, $project);

        DB::transaction(function () use ($p, $figure, $request) {
            $showcase = $this->lockedShowcase($p, $request);
            $image = InventionShowcaseFigure::where('showcase_id', $showcase->id)->findOrFail($figure);
            $path = $image->path;
            $image->delete();
            AuditLog::create(['user_id' => $request->user()->id, 'action' => 'delete_gallery_image', 'subject_type' => 'InventionShowcase', 'subject_id' => $showcase->id,
                'metadata' => ['project_id' => $p->id, 'path' => $path], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
            Storage::disk('public')->delete($path);
        });

        return response()->json($this->assets->detail($p, false));
    }

    /** The engagement, which a client login may only reach inside its own client record. */
    private function project(Request $request, int $id): Project
    {
        $user = $request->user();
        $project = Project::findOrFail($id);
        if ($user->isClientRole()) {
            $client = $request->attributes->get('portal_client') ?? Client::forUser($user);
            abort_unless($client && $client->id === $project->client_id, 404);
        } elseif ($user->role === 'associate') {
            abort_unless(Project::assignedTo($user->id)->whereKey($project->id)->exists(), 403);
        }

        return $project;
    }

    private function lockedShowcase(Project $p, Request $request): InventionShowcase
    {
        $key = IpAssetService::inventionKey($p);
        $existing = InventionShowcase::where('client_id', $p->client_id)->where('invention_number', $key)->lockForUpdate()->first();

        return $existing ?? InventionShowcase::create(['client_id' => $p->client_id, 'invention_number' => $key, 'created_by_id' => $request->user()->id]);
    }
}
