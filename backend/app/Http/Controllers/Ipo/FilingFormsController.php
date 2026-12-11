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
 * The shorter IPO filing forms (3, 5, 9, 18, 18A, 26, 28) for a case. They reuse what is saved for Form 1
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
            'grant_number'       => $project->patentApplication?->grant_number,
            'grant_date'         => $project->patentApplication?->grant_date?->format('d/m/Y'),
            'is_pct'             => $input['application_type'] === 'pct_np',
            'pct'                => $input['pct'],
            'foreign_default'    => $this->foreignDefault($input),
            'entity_default'     => $this->entityDefault($input),
            'foreign_applicant'  => $this->foreignApplicant($form),
            'agents'             => array_map(fn (array $a) => Form1DataBuilder::signatory($a), $form['agents']),
            'summary'            => $this->summary($form),
            'missing'            => collect(FilingFormsRenderer::FORMS)->filter(fn (string $name) => $project->isRenewal() === in_array($name, FilingFormsRenderer::RENEWAL_FORMS, true))->mapWithKeys(fn (string $name) => [$name => $this->missing($name, $form, $number, $date)])->all(),
        ]);
    }

    public function generate(Request $request, $id, string $name): BinaryFileResponse
    {
        abort_unless(in_array($name, FilingFormsRenderer::FORMS, true), 404);
        $project = Project::with(['client', 'patentApplication'])->findOrFail($id);
        $this->authorize('prepareIpoForms', $project);
        // A renewal matter is offered Forms 4 and 15 only; every other matter is not offered them.
        abort_unless($project->isRenewal() === in_array($name, FilingFormsRenderer::RENEWAL_FORMS, true), 404);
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
            'foreign'                          => 'nullable|array|max:30',                     // Form 3: corresponding applications outside India
            'foreign.*.country'                => 'nullable|string|max:100',
            'foreign.*.application_date'       => 'nullable|date',
            'foreign.*.application_number'     => 'nullable|string|max:100',
            'foreign.*.status'                 => 'nullable|string|max:150',
            'foreign.*.publication_date'       => 'nullable|date',
            'foreign.*.disposal_date'          => 'nullable|date',
            'assignee'               => 'nullable|string|max:500',                            // Form 3, box 3(i)
            'matter'                 => 'nullable|string|max:1000',                           // Form 26
            'strike_revocation'      => 'nullable|boolean',
            'strike_assent'          => 'nullable|boolean',
            'entity'                 => ['nullable', Rule::in(FilingFormsRenderer::ENTITIES)], // Form 28
            'patentee'               => 'nullable|boolean',
            'patent_number'          => 'nullable|string|max:100',
            'foreign_entity'         => 'nullable|boolean',
            'proof'                  => 'nullable|string|max:500',
            'months'                 => 'nullable|integer|min:1|max:6',                       // Form 4
            'provision'              => 'nullable|string|max:100',                           // Form 4
            'reasons'                => 'nullable|string|max:3000',                          // Forms 4 and 15
            'grant_date'             => 'nullable|string|max:20',                            // Form 15
            'renewal_year'           => 'nullable|string|max:20',                            // Form 15
            'due_on'                 => 'nullable|string|max:30',                            // Form 15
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
        if ($name === 'form3' && ! array_key_exists('foreign', $options)) {
            $ctx['foreign'] = $this->foreignDefault($input);
        }
        if ($name === 'form28') {
            $ctx['entity'] = $options['entity'] ?? $this->entityDefault($input);
            if (! array_key_exists('foreign_entity', $options)) {
                $ctx['foreign_entity'] = $this->foreignApplicant($form);
            }
        }
        if (in_array($name, ['form4', 'form15'], true) && blank($options['patent_number'] ?? null)) {
            $ctx['patent_number'] = $project->patentApplication?->grant_number ?: $number;
        }
        if ($name === 'form15') {
            $ctx['grant_date'] ??= $project->patentApplication?->grant_date?->format('d/m/Y');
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

    /**
     * What the forms print from the portal, for the dialog's "Details used" list. Changed in Form 1, on the
     * client, or in Settings → IPO Forms, not here.
     *
     * @return array<string, mixed>
     */
    private function summary(array $form): array
    {
        $party = fn (array $p) => ['name' => (string) ($p['name'] ?? ''), 'nationality' => (string) ($p['nationality'] ?? ''), 'address' => Form1DataBuilder::addressLine($p)];
        $service = $form['service'] ?? [];

        return [
            'applicants' => array_map($party, $form['applicants']),
            'inventors'  => array_map($party, $form['inventors']),
            'office'     => $form['office'],
            'service'    => array_values(array_filter([$service['name'] ?? null, $service['address'] ?? null, $service['email'] ?? null, $service['mobile'] ?? null], fn ($v) => filled($v))),
        ];
    }

    /**
     * Form 3's table, prefilled from the convention (priority) applications saved in Form 1: those are
     * corresponding applications outside India. The paralegal adds status, publication and disposal dates.
     *
     * @return array<int, array<string, ?string>>
     */
    private function foreignDefault(array $input): array
    {
        if ($input['application_type'] !== 'convention') {
            return [];
        }

        return array_values(array_map(fn (array $row) => [
            'country'            => $row['country'] ?? null,
            'application_date'   => $row['filing_date'] ?? null,
            'application_number' => $row['application_number'] ?? null,
            'status'             => null,
            'publication_date'   => null,
            'disposal_date'      => null,
        ], $input['convention']));
    }

    /** Form 28: the entity kind that matches the applicant category chosen in Form 1. */
    private function entityDefault(array $input): string
    {
        return match ($input['applicant_category'] ?? null) {
            'startup'     => 'startup',
            'educational' => 'educational_institution',
            default       => 'small_entity',
        };
    }

    /** True when the first applicant is not an Indian entity (Form 28 then lists the foreign-entity proof). */
    private function foreignApplicant(array $form): bool
    {
        $country = strtolower(trim((string) ($form['applicants'][0]['country'] ?? '')));

        return $country !== '' && ! in_array($country, ['india', 'in', 'indian'], true);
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
            $missing[] = $name === 'form26'
                ? 'No patent agent is selected (Form 1 → Authorised patent agent), so nobody is named as authorised.'
                : 'No patent agent is selected (Form 1 → Authorised patent agent), so the signature block is blank.';
        }
        if ($name === 'form26' && blank($form['service']['address'] ?? null)) {
            $missing[] = 'The agent\'s address is not set (Settings → IPO Forms, address for service).';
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
