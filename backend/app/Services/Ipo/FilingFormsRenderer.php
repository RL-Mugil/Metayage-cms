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
 * Forms: 3 (statement and undertaking under section 8), 5 (declaration as to inventorship), 9 (request for
 * publication), 18 (request for examination), 18A (request for expedited examination), 26 (authorisation of a
 * patent agent) and 28 (small entity / startup / educational institution).
 */
class FilingFormsRenderer
{
    public const FORMS = ['form3', 'form5', 'form9', 'form18', 'form18a', 'form26', 'form28', 'form4', 'form15'];

    /** The only forms a renewal / maintenance matter (REN, RNF) is offered. */
    public const RENEWAL_FORMS = ['form4', 'form15'];

    public const FORM_NAMES = [
        'form3'   => 'Form 3',
        'form26'  => 'Form 26',
        'form28'  => 'Form 28',
        'form5'   => 'Form 5',
        'form9'   => 'Form 9',
        'form18'  => 'Form 18',
        'form18a' => 'Form 18A',
        'form4'   => 'Form 4',
        'form15'  => 'Form 15',
    ];

    public const FORM18A_VARIANTS = ['examine', 'pct', 'convert'];

    public const ENTITIES = ['small_entity', 'startup', 'educational_institution'];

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
            'form3'   => $this->form3($doc, $form, $ctx),
            'form26'  => $this->form26($doc, $form, $ctx),
            'form28'  => $this->form28($doc, $form, $ctx),
            'form5'   => $this->form5($doc, $form, $ctx),
            'form9'   => $this->form9($doc, $form, $ctx),
            'form18'  => $this->form18($doc, $form, $ctx),
            'form18a' => $this->form18a($doc, $form, $ctx),
            'form4'   => $this->form4($doc, $form, $ctx),
            'form15'  => $this->form15($doc, $form, $ctx),
            default   => throw new \InvalidArgumentException("Unknown IPO form {$name}."),
        };
        $doc->save($path);
    }

    // ── Form 4 ───────────────────────────────────────────────────────────────

    /** Request for extension of time (here: renewal fee, rule 80(1A)). Wording of the form published at ipindia.gov.in. */
    private function form4(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $months = filled($ctx['months'] ?? null) ? (string) (int) $ctx['months'] : null;
        $provision = filled($ctx['provision'] ?? null) ? (string) $ctx['provision'] : 'rule 80(1A)';
        $patent = filled($ctx['patent_number'] ?? null) ? (string) $ctx['patent_number'] : ($ctx['application_number'] ?? null);
        $doc->full($this->title('FORM 4', 'REQUEST FOR EXTENSION OF TIME OR CONDONATION OF DELAY',
            '[See sections 53(2), and 142 (4); rules 12(5), 13(6), 24B(6), 24C(11), 80(1A), 130, 131(2) and 138]'), true)
            ->row([
                ['text' => '1. Name of the applicant', 'span' => 9],
                ['text' => array_merge(['I/We'], $this->applicantLines($form)), 'span' => 15],
            ])
            ->row([
                ['text' => '2. To be signed by the applicant or his authorized registered patent agent', 'span' => 9],
                ['text' => ['hereby request for extension of time for '.$this->blank($months).' month(s) under section/rule '.$provision
                    .' in connection with my/our application/Patent No. '.$this->blank($patent).'.',
                    'The reasons for making the request are as follows:-', $this->blank($ctx['reasons'] ?? null)], 'span' => 15],
            ])
            ->row([
                ['text' => '3. Name of the natural person who has signed', 'span' => 9],
                ['text' => $this->signatureBlock($agent, '', true), 'span' => 15],
            ])
            ->full($this->addressee($form, 'The Controller of Patents,', 'At'))
            ->full('Note. - For fee: See First Schedule.');
    }

    // ── Form 15 ──────────────────────────────────────────────────────────────

    /** Application for restoration of a patent (section 60, rule 84). Wording of the form published at ipindia.gov.in. */
    private function form15(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $patent = filled($ctx['patent_number'] ?? null) ? (string) $ctx['patent_number'] : ($ctx['application_number'] ?? null);
        $granted = filled($ctx['grant_date'] ?? null) ? (string) $ctx['grant_date'] : null;
        $year = filled($ctx['renewal_year'] ?? null) ? (string) $ctx['renewal_year'] : null;
        $doc->full($this->title('FORM 15', 'APPLICATION FOR THE RESTORATION OF PATENT', '[See section 60; rule 84]'), true)
            ->row([
                ['text' => '1. Insert the name, address, nationality of the applicant(s).', 'span' => 9],
                ['text' => array_merge(['I/We'], $this->applicantLines($form), [
                    'hereby apply for an order of the Controller for the restoration of Patent No. '.$this->blank($patent)
                        .' dated '.$this->blank($granted).' granted to '.$this->blank($this->namesLine($form)),
                    'The circumstances which led to the failure to pay the renewal fee for the year '.$this->blank($year)
                        .' on or before '.$this->blank($ctx['due_on'] ?? null).' are as follows:',
                    $this->blank($ctx['reasons'] ?? null),
                    'I/We declare that I/We have not assigned the patent to any other person(s) and that the facts and matters stated herein are true to the best of my/our knowledge information and belief.',
                    AgentSignature::datedLine(),
                ]), 'span' => 15],
            ])
            ->row([
                ['text' => '2. To be signed by the applicant(s) or by his authorised registered patent agent.', 'span' => 9],
                ['text' => ['Signature:', ...(($image = AgentSignature::imageFor($agent)) ? [['image' => $image]] : []), '('.Form1DataBuilder::signatory($agent).')'], 'span' => 15],
            ])
            ->row([
                ['text' => '3. Name of the natural person who has signed.', 'span' => 9],
                ['text' => $this->addressee($form, 'The Controller of Patents,', 'At'), 'span' => 15],
            ])
            ->full('Note: For fee : See First Schedule.');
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

    // ── Form 3 ───────────────────────────────────────────────────────────────

    private function form3(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $applicants = $form['applicants'] ?: [[]];
        $joint = count($applicants) > 1;
        $others = array_slice($applicants, 1);
        $foreign = array_values(array_filter($ctx['foreign'] ?? [], fn ($row) => is_array($row) && array_filter($row, fn ($v) => filled($v)) !== []));
        $hasForeign = $foreign !== [];
        $no = $this->blank($ctx['application_number'] ?? null);
        $date = $this->blank($ctx['filing_date'] ?? null);

        $doc->full($this->title('FORM 3', 'STATEMENT AND UNDERTAKING UNDER SECTION 8', '(See sub-rule (2) and (3) of Rule 12)'), true);
        $doc->row([
            ['text' => '1. Name of the applicant(s).', 'span' => 9],
            ['text' => ['I/We '.$this->namesLine($form), 'hereby declare:'], 'span' => 15],
        ]);

        $doc->row([
            ['text' => array_merge(['2. Name, address and nationality of the joint applicant.'], $joint ? $this->applicantLines(['applicants' => $others]) : []), 'span' => 9],
            ['text' => [
                '(i) that I/We who have made the application for patent number '.$no.' in India, dated '.$date.', '.($joint ? '~~alone~~/jointly with '.$this->namesLine(['applicants' => $others]) : 'alone~~/jointly with ........~~').',',
                $this->strike('(ii) that I/We have not made any application for the same/substantially the same invention outside India', $hasForeign),
                'Or',
                $this->strike('(iii) that I/We have made for the same/ substantially same invention, application(s) for patent in the other countries, the particulars of which are given below:', ! $hasForeign),
            ], 'span' => 15],
        ]);

        $head = ['Name of the country', 'Date of application', 'Application No.', 'Status of the application', 'Date of publication', 'Date of disposal'];
        $doc->row(array_map(fn (string $h) => ['text' => $this->strike($h, ! $hasForeign), 'span' => 4], $head));
        $rows = $hasForeign ? $foreign : [[], []];
        foreach ($rows as $row) {
            $doc->row(array_map(fn (string $key) => [
                'text' => in_array($key, ['application_date', 'publication_date', 'disposal_date'], true) ? Form1DataBuilder::formatDate($row[$key] ?? null) : (string) ($row[$key] ?? ''),
                'span' => 4,
            ], ['country', 'application_date', 'application_number', 'status', 'publication_date', 'disposal_date']));
        }

        $assignee = trim((string) ($ctx['assignee'] ?? ''));
        $doc->row([
            ['text' => '3. Name and address of the assignee', 'span' => 9],
            ['text' => [
                $this->strike('(i) that the rights in the application(s) filed in India has/have been assigned to '.($assignee !== '' ? $assignee : '........'), $assignee === ''),
                '(ii) that I/We undertake that upto the date of grant of the patent by the Controller, I/We would keep him informed in writing regarding the details of corresponding applications for patents filed outside India in accordance with the provisions contained in section 8 and rule 12.',
                AgentSignature::datedLine(),
            ], 'span' => 15],
        ]);
        $signature = $this->signatureBlock($agent, 'Name: ');
        array_shift($signature);   // the date is printed above, in box 3
        $doc->row([
            ['text' => '4. To be signed by the applicant or his authorized registered patent agent.', 'span' => 9],
            ['text' => $signature, 'span' => 15],
        ])->row([
            ['text' => '5. Name of the natural person who has signed.', 'span' => 9],
            ['text' => array_merge(['('.Form1DataBuilder::signatory($agent).')'], $this->addressee($form, 'The Controller of Patents,', 'The Patent Office,')), 'span' => 15],
        ])->full('Note. - Strike out whichever is not applicable.');
    }

    // ── Form 26 ──────────────────────────────────────────────────────────────

    private function form26(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agents = $form['agents'];
        $service = $form['service'] ?? [];
        $address = trim(implode(', ', array_filter([$service['name'] ?? null, $service['address'] ?? null], fn ($v) => filled($v))));
        $authorised = [];
        foreach ($agents ?: [[]] as $agent) {
            $authorised[] = $agent ? Form1DataBuilder::signatory($agent) : '';
            $authorised[] = $address;
            $authorised[] = 'Nationality: Indian';
        }
        $matter = trim((string) ($ctx['matter'] ?? ''));
        if ($matter === '') {
            $matter = 'Application for patent no. '.$this->blank($ctx['application_number'] ?? null).' filed on '.$this->blank($ctx['filing_date'] ?? null).' titled '.$this->blank($form['title'] ?? null);
        }

        $applicantLines = [];
        foreach ($form['applicants'] ?: [[]] as $applicant) {
            array_push($applicantLines, (string) ($applicant['name'] ?? ''), Form1DataBuilder::addressLine($applicant), trim('Nationality: '.($applicant['nationality'] ?? '')));
        }

        $doc->full($this->title('FORM 26', 'FORM FOR AUTHORISATION OF A PATENT AGENT/OR ANY PERSON IN A MATTER OR PROCEEDING UNDER THE ACT', '[See sections 127 and 132; and rule 135]'), true)
            ->row([
                ['text' => ['1. Insert name, address and nationality.', '', '2. Insert the name, address and nationality of the person(s) to be authorized.', '', '3. State the particular matter or proceeding for which the authorisation is made.'], 'span' => 9],
                ['text' => array_merge(
                    ['I/We '.($applicantLines[0] ?? '')],
                    array_slice($applicantLines, 1),
                    ['hereby authorise'],
                    $authorised,
                    ['to act on my/our behalf in connection with '.$matter],
                    ['', 'and request that all notices, requisitions and communication relating thereto may be sent to such person at the above address unless otherwise specified.'],
                    ['', $this->strike('I/We hereby revoke all previous authorisation, if any made, in respect of same matter or proceeding.', ! empty($ctx['strike_revocation']))],
                    ['', $this->strike('I/We hereby assent to the action already taken by the said person in the above-matter.', ! empty($ctx['strike_assent']))],
                    ['', 'Dated this ........ day of ........ /20 ....'],
                ), 'span' => 15],
            ])
            ->row([
                ['text' => ['4. To be signed by the person(s) making this authorisation.', '5. Name of the natural person who has signed along with designation and official seal, if any.'], 'span' => 9],
                ['text' => ['Signature ..........................', '', '(..........................................)', '', 'To', 'The Controller of Patents', 'The Patent Office', 'at '.(filled($form['office'] ?? null) ? $form['office'] : '.......................')], 'span' => 15],
            ])
            ->full('To be stamped under the Indian Stamp Act, 1899 (2 of 1899).', true);
    }

    // ── Form 28 ──────────────────────────────────────────────────────────────

    private function form28(DocxTableWriter $doc, array $form, array $ctx): void
    {
        $agent = $form['agents'][0] ?? null;
        $entity = in_array($ctx['entity'] ?? null, self::ENTITIES, true) ? $ctx['entity'] : 'small_entity';
        $patentee = ! empty($ctx['patentee']);
        $foreign = ! empty($ctx['foreign_entity']);
        $applicants = $form['applicants'] ?: [[]];
        $who = [];
        foreach ($applicants as $applicant) {
            array_push($who, (string) ($applicant['name'] ?? ''), Form1DataBuilder::addressLine($applicant), trim('Nationality: '.($applicant['nationality'] ?? '')));
        }
        $no = $this->blank($ctx['application_number'] ?? null);
        $patentNo = $this->blank($ctx['patent_number'] ?? null);

        $claims = [
            'small_entity'            => 'a small entity in accordance with rule 2(fa)',
            'startup'                 => 'a startup in accordance with rule 2(fb)',
            'educational_institution' => 'an educational institution in accordance with rule 2(ca)',
        ];
        $claim = implode(' or ', array_map(fn (string $key) => $this->strike($claims[$key], $key !== $entity), array_keys($claims)));
        $subject = $patentee
            ? '~~applicant/~~ patentee in respect of the ~~patent application no. '.$no.' or~~ patent no. '.$patentNo
            : 'applicant~~/ patentee~~ in respect of the patent application no. '.$no.' ~~or patent no. ~~';

        $doc->full($this->title('FORM 28', 'TO BE SUBMITTED BY A SMALL ENTITY /STARTUP/EDUCATIONAL INSTITUTION', '[See rules 2 (fa), 2(fb), 2(ca) and 7]'), true)
            ->row([
                ['text' => '1 Insert name, address and nationality.', 'span' => 9],
                ['text' => array_merge(['I/We '.($who[0] ?? '')], array_slice($who, 1), [$subject, 'hereby declare that I/we am/are '.$claim.' and submit the following document(s) as proof:']), 'span' => 15],
            ]);

        $indian = ! $foreign;
        $docs = [
            'small_entity' => ['i. For claiming the status of a small entity:', 'A. For an Indian applicant: Evidence of registration under the Micro, Small and Medium Enterprises Act, 2006 (27 of 2006).', 'B. In case of a foreign entity: Any other document.'],
            'startup' => ['ii. For claiming the status of a startup', 'A. For an Indian applicant: Any document as evidence of eligibility, as defined in rule 2(fb).', 'B. In case of a foreign entity: Any other document.'],
            'educational_institution' => ['iii. For claiming the status of an educational institution', 'A. For an Indian applicant: Any document as evidence of eligibility', 'B. In case of a foreign educational institution: Any other document.'],
        ];
        $lines = ['**2. Documents to be submitted**'];
        foreach ($docs as $key => [$heading, $indianLine, $foreignLine]) {
            $chosen = $key === $entity;
            $lines[] = $this->strike($heading, ! $chosen);
            $lines[] = $this->strike($indianLine, ! $chosen || ! $indian);
            $lines[] = $this->strike($foreignLine, ! $chosen || $indian);
        }
        $proof = trim((string) ($ctx['proof'] ?? ''));
        $lines[] = 'Document(s) submitted: '.($proof !== '' ? $proof : '________');
        $doc->full($lines);

        $signature = $this->signatureBlock($agent, 'Name: ');
        $date = array_shift($signature);
        $doc->row([
            ['text' => '3. To be signed by the applicant(s) / patentee (s) / authorised registered patent agent.', 'span' => 9],
            ['text' => ['The information provided herein is correct to the best of my/our knowledge and belief.', $date], 'span' => 15],
        ])->row([
            ['text' => ['4. Name of the natural person who has signed.', 'Designation and official seal, if any, of the person who has signed.'], 'span' => 9],
            ['text' => array_merge($signature, ['(Designation) '.($agent ? 'Registered Patent Agent' : '')], ['To', 'The Controller of Patents,', 'The Patent Office,', 'At '.(filled($form['office'] ?? null) ? $form['office'] : '................................')]), 'span' => 15],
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
