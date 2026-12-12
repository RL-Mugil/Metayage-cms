<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\RenewalSchedule;
use App\Services\RenewalScheduleService;
use App\Support\RenewalPaymentState;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Staff-side renewal tools that span several cases: bulk "paid" and the due-date calendar export. */
class RenewalTrackingController extends Controller
{
    /** Next unpaid renewal of each renewal case, within the days asked for, for the cases this user may see. */
    private function upcoming(Request $request, int $days)
    {
        $user = $request->user();
        abort_if($user->isClientRole() || $user->isInventor(), 403);

        $projects = Project::query()->renewals()->whereNotIn('status', ['Closed', 'Abandoned', 'Refused'])
            ->whereNotNull('patent_application_id');
        if ($user->isGalvanizer()) {
            $user->applyProjectScope($projects);
        } elseif ($user->seesOnlyOwnCases()) {
            $projects->assignedTo($user->id);
        }
        $byApp = $projects->with('client:id,company_name,legal_name,client_code')->get()->keyBy('patent_application_id');

        $rows = RenewalSchedule::query()->whereIn('patent_application_id', $byApp->keys())->where('status', 'Unpaid')
            ->whereDate('due_date', '<=', now()->addDays($days)->toDateString())
            ->with(['invoice', 'decision'])->orderBy('due_date')->get();

        return $rows->map(fn (RenewalSchedule $r) => [$r, $byApp->get($r->patent_application_id)]);
    }

    /**
     * Record several years as paid in one go (a batch paid on the IPO portal). All or nothing:
     * one bad row fails the whole batch and nothing is saved.
     */
    public function bulkPaid(Request $request)
    {
        $v = $request->validate([
            'items' => 'required|array|min:1|max:200',
            'items.*.id' => 'required|integer|exists:renewal_schedules,id',
            'items.*.paid_date' => 'required|date|before_or_equal:today',
            'items.*.reference' => 'nullable|string|max:120',
            'items.*.amount' => 'nullable|numeric|min:0',
            'items.*.currency' => 'nullable|string|size:3',
        ]);
        $user = $request->user();
        $service = app(RenewalScheduleService::class);

        $done = DB::transaction(function () use ($v, $user, $service, $request) {
            $out = [];
            foreach ($v['items'] as $i => $item) {
                $row = RenewalSchedule::with('application.projects')->findOrFail($item['id']);
                $projects = $row->application?->projects ?? collect();
                $project = $projects->first(fn (Project $p) => $p->isRenewal() || strtoupper((string) $p->service_code) === 'MFE') ?? $projects->first();
                if (! $project || ! $user->can('update', $project)) {
                    throw ValidationException::withMessages(["items.$i.id" => 'You cannot update this renewal.']);
                }
                $out[] = $service->markPaid($row, $item, $user, $request->ip(), $request->userAgent())->id;
            }

            return $out;
        });

        return response()->json(['paid' => count($done), 'ids' => $done]);
    }

    /** CSV or ICS of upcoming renewal due dates. */
    public function export(Request $request)
    {
        $v = $request->validate(['format' => 'nullable|in:csv,ics', 'days' => 'nullable|integer|in:30,90,180,365']);
        $format = $v['format'] ?? 'csv';
        $items = $this->upcoming($request, (int) ($v['days'] ?? 90));

        if ($format === 'ics') {
            $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//MyIPStrategy//Renewals//EN', 'CALSCALE:GREGORIAN'];
            foreach ($items as [$r, $p]) {
                $title = $r->display_label.' · '.($p?->docket_number ?? '');
                $lines[] = 'BEGIN:VEVENT';
                $lines[] = 'UID:renewal-'.$r->id.'@myipstrategy';
                $lines[] = 'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z');
                $lines[] = 'DTSTART;VALUE=DATE:'.$r->due_date->format('Ymd');
                $lines[] = 'SUMMARY:'.addcslashes($title, ",;\\");
                $lines[] = 'DESCRIPTION:'.addcslashes(($p?->project_name ?? '').' | '.RenewalPaymentState::label(RenewalPaymentState::for($r)), ",;\\");
                $lines[] = 'END:VEVENT';
            }
            $lines[] = 'END:VCALENDAR';

            return response(implode("\r\n", $lines)."\r\n", 200, ['Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="renewals-'.now()->format('Y-m-d').'.ics"']);
        }

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Docket', 'Title', 'Client', 'Renewal', 'Due date', 'Days', 'Grace ends', 'Due date source', 'Payment state']);
        $today = now()->startOfDay();
        foreach ($items as [$r, $p]) {
            fputcsv($out, [$p?->docket_number, $p?->project_name, $p?->client?->company_name ?: $p?->client?->legal_name, $r->display_label,
                $r->due_date?->toDateString(), (int) $today->diffInDays($r->due_date, false), $r->grace_ends_on?->toDateString(),
                $r->due_date_locked ? 'manual' : 'calculated', RenewalPaymentState::label(RenewalPaymentState::for($r))]);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="renewals-'.now()->format('Y-m-d').'.csv"']);
    }
}
