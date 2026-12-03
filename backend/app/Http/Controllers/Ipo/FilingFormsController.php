<?php

namespace App\Http\Controllers\Ipo;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Project;
use App\Services\Ipo\FilingFormsRenderer;
use App\Services\Ipo\Form1DataBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The shorter IPO filing forms (5, 9, 18, 18A) for a case. They reuse what is saved for Form 1
 * (applicants, inventors, agents, office, PCT particulars) and add the case's application number
 * and filing date, which the paralegal can correct in the dialog.
 */
class FilingFormsController extends Controller
{
    public function __construct(
        private readonly Form1DataBuilder $builder,
        private readonly FilingFormsRenderer $renderer,
    ) {}

    /** What the Forms tab shows: the case's application number and date, defaults, and what is missing per form. */
    public function show(Request $request, $id): JsonResponse
    {
        $project = Project::with(['client', 'patentApplication'])->findOrFail($id);
        $this->authorize('prepareIpoForms', $project);
        $input = $this->builder->input($project);
        $form = $this->builder->build($project, $input);
        [$number, $date] = $this->applicationParticulars($project, []);

        return response()->json([
            'application_number' => $number,
            'filing_date'        => $this->isoDate($project, $date),
            'title'              => $form['title'],
            'is_pct'             => $input['application_type'] === 'pct_np',
            'pct'                => $input['pct'],
            'missing'            => collect(FilingFormsRenderer::FORMS)->mapWithKeys(fn (string $name) => [$name => $this->missing($name, $form, $number, $date)])->all(),
        ]);
    }

    public function generate(Request $request, $id, string $name): BinaryFileResponse
    {
        abort_unless(in_array($name, FilingFormsRenderer::FORMS, true), 404);
        $project = Project::with(['client', 'patentApplication'])->findOrFail($id);
        $this->authorize('prepareIpoForms', $project);
        $options = $request->validate([
            'application_number'     => 'nullable|string|max:100',
            'filing_date'            => 'nullable|date',
            'express'                => 'nullable|boolean',                                   // Form 18: PCT express request
            'pct_country'            => 'nullable|string|max:100',                            // Forms 18 / 18A: PCT made in country
            'convention_declaration' => 'nullable|boolean',                                   // Form 5, box 3
            'additional_inventors'   => 'nullable|boolean',                                   // Form 5, box 4
            'variant'                => ['nullable', Rule::in(FilingFormsRenderer::FORM18A_VARIANTS)],
            'request_number'         => 'nullable|string|max:100',                            // Form 18A: request for examination to convert
            'startup'                => 'nullable|boolean',
            'india_isa'              => 'nullable|boolean',
        ]);

        $input = $this->builder->input($project);
        $form = $this->builder->build($project, $input);
        [$number, $date] = $this->applicationParticulars($project, $options);

        $ctx = $options + [
            'application_number' => $number,
            'filing_date'        => $date,
            'pct'                => $input['pct'],
        ];
        $ctx['application_number'] = $number;
        $ctx['filing_date'] = $date;
        if ($name === 'form18' && ! array_key_exists('express', $options)) {
            $ctx['express'] = $input['application_type'] === 'pct_np';
        }
        if ($name === 'form18a' && blank($options['variant'] ?? null)) {
            $ctx['variant'] = $input['application_type'] === 'pct_np' ? 'pct' : 'examine';
        }

        $path = tempnam(sys_get_temp_dir(), $name.'_');
        $this->renderer->render($name, $form, $ctx, $path);

        AuditLog::create([
            'user_id'      => $request->user()->id,
            'action'       => 'ipo_'.$name.'_generated',
            'subject_type' => 'Project',
            'subject_id'   => $project->id,
            'metadata'     => ['form' => FilingFormsRenderer::FORM_NAMES[$name], 'application_number' => $number],
            'ip_address'   => $request->ip(),
            'user_agent'   => $request->userAgent(),
        ]);

        $reference = Str::of($project->docket_number ?: $project->project_code ?: (string) $project->id)
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '_');
        $label = str_replace(' ', '', FilingFormsRenderer::FORM_NAMES[$name]);

        return response()->download($path, "{$label}_{$reference}.docx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend();
    }

    /**
     * The application number and filing date (d/m/Y): what the paralegal typed, else the linked patent
     * application's, else the case's own.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: ?string, 1: ?string}
     */
    private function applicationParticulars(Project $project, array $options): array
    {
        $number = trim((string) ($options['application_number'] ?? ''));
        if ($number === '') {
            $number = trim((string) ($project->patentApplication?->application_number ?: $project->application_number));
        }
        $date = filled($options['filing_date'] ?? null) ? $options['filing_date'] : ($project->patentApplication?->filing_date ?: $project->filing_date);

        return [$number !== '' ? $number : null, $date ? Form1DataBuilder::formatDate((string) $date) : null];
    }

    /** ISO date for the Forms tab's date input, from the same source as the printed date. */
    private function isoDate(Project $project, ?string $printed): ?string
    {
        $raw = $project->patentApplication?->filing_date ?: $project->filing_date;

        return $raw ? \Illuminate\Support\Carbon::parse($raw)->toDateString() : null;
    }

    /** @return string[] */
    private function missing(string $name, array $form, ?string $number, ?string $date): array
    {
        $missing = [];
        if ($number === null) {
            $missing[] = 'The application number is not on the case (enter it here or on the case).';
        }
        if ($date === null) {
            $missing[] = 'The filing date is not on the case.';
        }
        if ($form['applicants'] === []) {
            $missing[] = 'The case has no client, so there is no applicant.';
        }
        if ($name === 'form5' && $form['inventors'] === []) {
            $missing[] = 'No inventors are added to this case.';
        }
        if ($form['agents'] === []) {
            $missing[] = 'No patent agent is selected (Form 1 → Authorised patent agent), so the signature block is blank.';
        }
        if (blank($form['office'] ?? null)) {
            $missing[] = 'The Patent Office is not known (set it in Form 1).';
        }
        if (in_array($name, ['form18', 'form18a'], true) && blank($form['service']['address'] ?? null)) {
            $missing[] = 'Address for service is not set (Settings → IPO Forms).';
        }

        return $missing;
    }
}
