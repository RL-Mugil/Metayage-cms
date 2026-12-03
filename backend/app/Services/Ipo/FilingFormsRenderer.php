<?php

namespace App\Services\Ipo;

/**
 * The shorter IPO filing forms, filled from Form1DataBuilder::build() output and the case's
 * application number and filing date. The wording and layout are those of the forms the Indian Patent
 * Office publishes (ipindia.gov.in, Forms & Official Fees, retrieved 3 Dec 2026). Each form is one
 * bordered box like the official page; the alternatives a form offers are all printed and the ones that
 * do not apply are struck out, as the form's own note directs ("Strike out the column which is/are not
 * applicable"). The date is the day of generation (IST); the signature is the first chosen agent's.
 *
 * Forms: 5 (declaration as to inventorship), 9 (request for publication), 18 (request for examination),
 * 18A (request for expedited examination).
 */
class FilingFormsRenderer
{
    public const FORMS = ['form5', 'form9', 'form18', 'form18a'];

    public const FORM_NAMES = [
        'form5'   => 'Form 5',
        'form9'   => 'Form 9',
        'form18'  => 'Form 18',
        'form18a' => 'Form 18A',
    ];

    public const FORM18A_VARIANTS = ['examine', 'pct', 'convert'];

    private const TICKED = '☒';

    private const UNTICKED = '☐';

    /**
     * @param  array<string, mixed>  $form  Form1DataBuilder::build() output
     * @param  array<string, mixed>  $ctx   application_number, filing_date (d/m/Y), and the form's options
     */
    public function render(string $name, array $form, array $ctx, string $path): void
    {
        $doc = new DocxTableWriter;
        match ($name) {
            'form5'   => $this->form5($doc, $form, $ctx),
            'form9'   => $this->form9($doc, $form, $ctx),
            'form18'  => $this->form18($doc, $form, $ctx),
            'form18a' => $this->form18a($doc, $form, $ctx),
            default   => throw new \InvalidArgumentException("Unknown IPO form {$name}."),
        };
        $doc->save($path);
    }

    // ── Form 5 ───────────────────────────────────────────────────────────────

    private function form5(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $applicants = $form['applicants'] ?: [[]];
        $doc->full($this->title('FORM 5', 'DECLARATION AS TO INVENTORSHIP', '[See section 10(6) and rule 13(6)]'), true)
            ->row([
                ['text' => '1. NAME OF APPLICANT (S)', 'span' => 9, 'bold' => true],
                ['text' => array_map(fn (array $a) => (string) ($a['name'] ?? ''), $applicants), 'span' => 15],
            ])
            ->full('hereby declare that the true and first inventor(s) of the invention disclosed in the complete specification filed in pursuance of my /our application numbered '
                .$this->blank($ctx['application_number'] ?? null).' dated '.$this->blank($ctx['filing_date'] ?? null).' is/are');

        $lines = ['**2. INVENTOR(S)**'];
        foreach ($form['inventors'] ?: [[]] as $inventor) {
            array_push($lines, '(a) NAME: '.($inventor['name'] ?? ''), '(b) NATIONALITY: '.($inventor['nationality'] ?? ''), '(c) ADDRESS: '.Form1DataBuilder::addressLine($inventor), '');
        }
        $doc->full($lines)->full($this->signatureBlock($agent, 'Name of the signatory: '));

        $convention = ! empty($ctx['convention_declaration']);
        $doc->full($this->strikeLines([
            '**3. DECLARATION TO BE GIVEN WHEN THE APPLICATION IN INDIA IS FILED BY THE APPLICANT (S) IN THE CONVENTION COUNTRY: -**',
            'We the applicant(s) in the convention country hereby declare that our right to apply for a patent in India is by way of assignment from the true and first inventor(s).',
        ], ! $convention));
        $doc->full($this->strikeLines($this->signatureBlock($agent, 'Name of the signatory: '), ! $convention));

        $additional = ! empty($ctx['additional_inventors']);
        $doc->full($this->strikeLines([
            '**4. STATEMENT** (to be signed by the additional inventor(s) not mentioned in the application form)',
            'I/We assent to the invention referred to in the above declaration, being included in the complete specification filed in pursuance of the stated application.',
            AgentSignature::datedLine(),
            'Signature of the additional inventor(s): -',
            'Name: -',
        ], ! $additional));

        $doc->full($this->addressee($form))
            ->full([
                '**Note**',
                '*Repeat boxes in case of more than one entry.',
                '*To be signed by the applicant(s) or by authorized registered patent agent otherwise where mentioned.',
                '*Name of the inventor and applicant should be given in full, family name in the beginning.',
                '*Complete address of the inventor should be given stating the postal index no./code, state and country.',
                '*Strike out the column which is/ are not applicable',
            ]);
    }

    // ── Form 9 ───────────────────────────────────────────────────────────────

    private function form9(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $doc->full($this->title('FORM 9', 'REQUEST FOR PUBLICATION', '[ See section 11A(2); rule 24A ]'), true)
            ->row([
                ['text' => '1. Name, address and nationality of the applicant(s).', 'span' => 9],
                ['text' => array_merge(['I/We'], $this->applicantLines($form)), 'span' => 15],
            ])
            ->row([
                ['text' => '2. To be signed by the applicant or his authorized registered patent agent.', 'span' => 9],
                ['text' => 'hereby request for early publication of my/our application for Patent No. '.$this->blank($ctx['application_number'] ?? null)
                    .' dated '.$this->blank($ctx['filing_date'] ?? null).' under section 11A(2) of the Act.', 'span' => 15],
            ])
            ->row([
                ['text' => '', 'span' => 9],
                ['text' => AgentSignature::datedLine(), 'span' => 15, 'align' => 'center'],
            ])
            ->row([
                ['text' => '3. Name of the natural person who has signed.', 'span' => 9],
                ['text' => $this->signatureBlock($agent, '', true), 'span' => 15],
            ])
            ->full($this->addressee($form, 'The Controller of Patents,', 'At'))
            ->full('Note: - For fee : See First Schedule');
    }

    // ── Form 18 ──────────────────────────────────────────────────────────────

    private function form18(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $express = ! empty($ctx['express']);
        $title = $this->blank($form['title'] ?? null);
        $no = $this->blank($ctx['application_number'] ?? null);
        $date = $this->blank($ctx['filing_date'] ?? null);
        $pct = $ctx['pct'] ?? [];

        $this->officeUseHeader($doc, 'FORM 18', 'REQUEST/EXPRESS REQUEST FOR EXAMINATION OF APPLICATION FOR PATENT', '[See section 11B and rule 20(4)(ii), 24B(1)(i)]');
        $doc->full($this->applicantBlock($form, '1. APPLICANT (S)/OTHER INTERESTED PERSON'));

        $doc->full('2. Statement in case of request for examination made by the applicant(s)', true)
            ->full($this->strikeLines([
                'I/We hereby request that my/our application for patent no. '.$no.' filed on '.$date.' for the invention titled '.$title.' shall be examined under sections 12 and 13 of the Act.',
            ], $express))
            ->full(['Or'])
            ->full($this->strikeLines([
                'I/We hereby make an express request that my/our application for patent no. '.$no.' filed on '.$date.' based on Patent Cooperation Treaty (PCT) application no. '
                    .$this->blank($pct['application_number'] ?? null).' dated '.$this->blank(Form1DataBuilder::formatDate($pct['filing_date'] ?? null)).' made in country '
                    .$this->blank($ctx['pct_country'] ?? null).' shall be examined under sections 12 and 13 of the Act, immediately without waiting for the expiry of 31 months as specified in rule 20(4)(ii).',
            ], ! $express));

        // Made by the applicant, so the "other interested person" statement does not apply.
        $doc->full($this->strikeLines([
            '**3. Statement in case of request for examination made by any other interested person**',
            'I/We the interested person request the examination of the application no. ________ dated ________ filed by the applicant ________ titled ________ under sections 12 and 13 of the Act.',
            'As an evidence of my/our interest in the application for patent following documents are submitted.',
            '(a) ________',
        ], true));

        $doc->full(array_merge(['**4. ADDRESS FOR SERVICE**'], $this->serviceLines($form)))
            ->full($this->signatureBlock($agent, 'Name of the signatory: '))
            ->full($this->addressee($form, 'The Controller of Patent', 'The Patent Office, at'))
            ->full([
                '**NOTE:**',
                '*To be signed by the applicant(s) or by his authorized registered patent agent',
                '*Strike out the column which is/are  not applicable',
            ]);
    }

    // ── Form 18A ─────────────────────────────────────────────────────────────

    private function form18a(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $variant = in_array($ctx['variant'] ?? null, self::FORM18A_VARIANTS, true) ? $ctx['variant'] : 'examine';
        $no = $this->blank($ctx['application_number'] ?? null);
        $date = $this->blank($ctx['filing_date'] ?? null);
        $title = $this->blank($form['title'] ?? null);
        $pct = $ctx['pct'] ?? [];
        $names = $this->namesLine($form);

        $this->officeUseHeader($doc, 'FORM 18 A', 'REQUEST FOR EXPEDITED EXAMINATION OF APPLICATION FOR PATENT', '[See section 11B and Rule 24C]');
        $doc->full($this->applicantBlock($form, '1. APPLICANT(s)'));

        $examine = 'I/We '.$names.' hereby request that my/our application for patent no. '.$no.' filed on '.$date.' for the invention titled '.$title.' shall be examined under sections 12 and 13 of the Act.';
        $viaPct = 'I/We '.$names.' hereby request that my/our application for patent no. '.$no.' filed on '.$date.' for the invention titled '.$title
            .' based on Patent Cooperation Treaty (PCT) application no. '.$this->blank($pct['application_number'] ?? null).' dated '.$this->blank(Form1DataBuilder::formatDate($pct['filing_date'] ?? null))
            .' made in country '.$this->blank($ctx['pct_country'] ?? null).' shall be examined under sections 12 and 13 of the Act, immediately without waiting for the expiry of 31 months as specified in rule 20(4)(ii).';
        $convert = 'I/We hereby request that my/our request for examination bearing no. '.$this->blank($ctx['request_number'] ?? null).' for application for patent no. '.$no.' filed on '.$date
            .' for the invention titled '.$title.' may be converted to a request for expedited examination of patent application under rule 24C and the application shall be examined under sections 12 and 13 of the Act.';

        $doc->full([$this->strike($examine, $variant !== 'examine'), 'or', $this->strike($viaPct, $variant !== 'pct'), 'or', $this->strike($convert, $variant !== 'convert')]);

        $startup = ! empty($ctx['startup']);
        $isa = ! empty($ctx['india_isa']);
        $doc->full([
            '3. The applicant(s) to indicate (by ticking the appropriate box) any of the grounds applicable in case of request for expedited examination made by on any of the following grounds:',
            ($startup ? self::TICKED : self::UNTICKED).' that the applicant is a startup, or',
            ($isa ? self::TICKED : self::UNTICKED).' that India has been indicated as the competent International Searching Authority or elected as an International Preliminary Examining Authority in the corresponding international application.',
        ]);

        $doc->full(array_merge(['ADDRESS FOR SERVICE IN INDIA:'], $this->serviceLines($form)))
            ->full($this->signatureBlock($agent, 'Name of the signatory: '))
            ->full($this->addressee($form, 'The Controller of Patent', 'The Patent Office, at'))
            ->full([
                'NOTE:',
                'To be signed by the applicant(s) or by his/ their authorized registered patent agent',
                '"Strike out the column(s) which is/ are not applicable."',
                'For fee: See First Schedule.',
            ]);
    }

    // ── Shared pieces ────────────────────────────────────────────────────────

    /** @return string[] */
    private function title(string $form, string $heading, string $see): array
    {
        return [$form, 'THE PATENTS ACT, 1970', '(39 of 1970)', '&', 'The Patents Rules, 2003', $heading, $see];
    }

    /** Forms 18 and 18A: the title on the left and the Patent Office's "for office use only" box on the right. */
    private function officeUseHeader(DocxTableWriter $doc, string $form, string $heading, string $see): void
    {
        $doc->row([
            ['text' => $this->title($form, $heading, $see), 'span' => 13, 'bold' => true, 'align' => 'center'],
            ['text' => ['**(FOR OFFICE USE ONLY)**', 'RQ. No:', 'Filing Date:', 'Amount of Fee Paid:', 'CBR No:', 'Signature:'], 'span' => 11],
        ]);
    }

    /** @return string[] */
    private function applicantBlock(array $form, string $heading): array
    {
        $lines = ['**'.$heading.'**'];
        foreach ($form['applicants'] ?: [[]] as $applicant) {
            array_push($lines, '(a) NAME: '.($applicant['name'] ?? ''), '(b) NATIONALITY: '.($applicant['nationality'] ?? ''), '(c) ADDRESS: '.Form1DataBuilder::addressLine($applicant));
        }

        return $lines;
    }

    /** Name, address and nationality, one block per applicant (Form 9's box 1). @return string[] */
    private function applicantLines(array $form): array
    {
        $lines = [];
        foreach ($form['applicants'] ?: [[]] as $applicant) {
            array_push($lines, (string) ($applicant['name'] ?? ''), Form1DataBuilder::addressLine($applicant), trim('Nationality: '.($applicant['nationality'] ?? '')));
        }

        return $lines;
    }

    /** "A, B and C" for the applicants' names. */
    private function namesLine(array $form): string
    {
        $names = array_values(array_filter(array_map(fn (array $a) => trim((string) ($a['name'] ?? '')), $form['applicants'] ?: [])));
        if (count($names) > 1) {
            return implode(', ', array_slice($names, 0, -1)).' and '.end($names);
        }

        return $names[0] ?? '________';
    }

    /** The firm's address for service (Settings → IPO Forms). @return string[] */
    private function serviceLines(array $form): array
    {
        $service = $form['service'] ?? [];
        $lines = array_filter([
            $service['name'] ?? null,
            $service['address'] ?? null,
            filled($service['mobile'] ?? null) ? 'Mobile: '.$service['mobile'] : null,
            filled($service['phone'] ?? null) ? 'Phone: '.$service['phone'] : null,
            filled($service['email'] ?? null) ? 'Email: '.$service['email'] : null,
        ], fn ($line) => filled($line));

        return $lines === [] ? [''] : array_values($lines);
    }

    /**
     * "Dated this …", the signature (image when the agent has one) and the signatory's name.
     *
     * @return array<int, string|array<string, mixed>>
     */
    private function signatureBlock(?array $agent, string $nameLabel, bool $nameOnly = false): array
    {
        $lines = [AgentSignature::datedLine(), 'Signature:'];
        if ($image = AgentSignature::imageFor($agent)) {
            $lines[] = ['image' => $image];
        }
        $name = Form1DataBuilder::signatory($agent);
        $lines[] = $nameOnly ? '('.$name.')' : $nameLabel.$name;
        if ($agent) {
            $lines[] = 'Agent for the Applicant(s)';
        }

        return $lines;
    }

    /** "To, The Controller of Patent / The Patent Office, at <office>". @return string[] */
    private function addressee(array $form, string $controller = 'The Controller of Patent', string $at = 'The Patent Office, at'): array
    {
        $office = (string) ($form['office'] ?? '');
        if ($at === 'At') {
            return ['To', $controller, 'The Patent Office,', 'At '.($office !== '' ? $office : '..........')];
        }

        return ['To', $controller, $at.' '.($office !== '' ? $office : '..........')];
    }

    private function blank(?string $value): string
    {
        return filled($value) ? (string) $value : '________';
    }

    private function strike(string $text, bool $strike): string
    {
        return $strike && $text !== '' ? '~~'.$text.'~~' : $text;
    }

    /**
     * @param  array<int, string|array<string, mixed>>  $lines
     * @return array<int, string|array<string, mixed>>
     */
    private function strikeLines(array $lines, bool $strike): array
    {
        if (! $strike) {
            return $lines;
        }

        return array_map(function ($line) {
            if (! is_string($line) || $line === '') {
                return $line;
            }
            // The writer does not nest markers: a struck line loses its bold.
            return '~~'.str_replace('**', '', $line).'~~';
        }, $lines);
    }
}
