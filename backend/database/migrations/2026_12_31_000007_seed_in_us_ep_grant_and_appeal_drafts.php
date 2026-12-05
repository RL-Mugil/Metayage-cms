<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fuller grant (GRT), appeal (APL) and appeal-response (APR) workflows for India, the US and the EPO, stored as DRAFTS.
 * Where an active workflow already exists for that office and service, approving the draft replaces it for new cases
 * (existing cases keep the stages they have); where none exists (IN APL/APR, US GRT/APR) the draft adds one.
 *
 * Periods written into stage names are the ones set by statute or rule and well established: EPC Rule 71(3) four months
 * to pay the fees and file the claim translations; Article 99 nine-month opposition; Article 108 two months for the notice
 * of appeal and four months for the grounds; USPTO issue fee three months from the notice of allowance; USPTO appeal
 * brief and reply brief two months each (37 CFR 41.37, 41.41). Indian appeal periods are left out until an attorney
 * confirms the current text of the Patents Act.
 */
return new class extends Migration
{
    private const VERSION = 'LIB-4';

    private function s(string $name, ?string $status = 'In Progress', ?array $events = null): array
    {
        return [$name, $status, $events];
    }

    private function library(): array
    {
        $out = [];

        // ── India (IPO) ───────────────────────────────────────────────
        $out[] = ['IN', 'GRT', 'IN grant (IPO), fuller version', [
            $this->s('Grant order received', 'Open', ['granted']),
            $this->s('Patent certificate issued', 'Granted', ['granted']),
            $this->s('Patent number recorded and client advised'),
            $this->s('Accumulated renewal fees docketed (due 3 months from grant recordal, Rule 80(3))'),
            $this->s('Renewal schedule set (years 3 to 20)'),
            $this->s('Form 27 working statement schedule set (once every 3 financial years)'),
            $this->s('Post-grant opposition window monitored (S.25(2), 12 months from the publication of grant)'),
            $this->s('Certificate and grant details sent to the client'),
            $this->s('Completed, patent active', 'Completed'),
        ]];
        foreach ([
            ['APL', 'IN appeal (High Court, S.117A)', 'Appeal'],
            ['APR', 'IN appeal response (High Court, S.117A)', 'Response'],
        ] as [$svc, $name, $kind]) {
            $appellant = $kind === 'Appeal';
            $out[] = ['IN', $svc, $name, [
                $this->s($appellant ? 'Controller\'s order received and appeal deadline docketed' : 'Appeal papers received and response deadline docketed', 'Open', $appellant ? ['refused'] : ['appeal_filed']),
                $this->s($appellant ? 'Order analysed, grounds and options advised to the client' : 'Grounds of appeal analysed'),
                $this->s('Client instructions and fee authority'),
                $this->s($appellant ? 'Memorandum of appeal and grounds drafted' : 'Reply and supporting material drafted'),
                $this->s('Internal review'),
                $this->s('Partner review'),
                $this->s('Client approval'),
                $this->s($appellant ? 'Appeal filed at the High Court, fees paid' : 'Reply filed at the High Court', 'In Progress', $appellant ? ['appeal_filed'] : ['response_filed']),
                $this->s('Hearing dates tracked'),
                $this->s('Hearing attended', 'In Progress', ['hearing_held']),
                $this->s('Judgment awaited', 'On Hold'),
                $this->s('Judgment received and client advised', 'Completed', ['granted', 'refused']),
            ]];
        }

        // ── United States (USPTO) ─────────────────────────────────────
        $out[] = ['US', 'GRT', 'US allowance, issue fee and grant (USPTO)', [
            $this->s('Notice of Allowance received', 'Open', ['us_notice_of_allowance']),
            $this->s('Issue fee deadline docketed (3 months from the notice, not extendable)'),
            $this->s('Allowed claims and any corrected drawings checked with the client'),
            $this->s('Client approval of the issue fee'),
            $this->s('Issue fee paid (and any continuation filed before issue)', 'In Progress', ['us_issue_fee_paid']),
            $this->s('Issue notification received'),
            $this->s('Patent issued, number recorded', 'Granted', ['us_patent_issued']),
            $this->s('Maintenance fee windows docketed (3.5, 7.5 and 11.5 years)'),
            $this->s('Certificate and patent details sent to the client', 'Completed'),
        ]];
        $out[] = ['US', 'APL', 'US ex parte appeal to the PTAB', [
            $this->s('Final rejection or second rejection received, appeal option advised', 'Open', ['us_final_office_action']),
            $this->s('Client instructions and fee authority for the appeal'),
            $this->s('Notice of appeal filed with fee (pre-appeal brief request if used)', 'In Progress', ['us_appeal_notice_filed']),
            $this->s('Appeal brief deadline docketed (2 months from the notice of appeal, extendable)'),
            $this->s('Appeal brief drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Appeal brief filed', 'In Progress', ['response_filed']),
            $this->s('Examiner\'s answer received and reply brief deadline docketed (2 months)'),
            $this->s('Reply brief filed'),
            $this->s('Oral hearing requested or waived'),
            $this->s('PTAB decision received', 'In Progress', ['us_ptab_decision']),
            $this->s('Decision advised to the client, next step agreed (allowance, reopened prosecution or further appeal)', 'Completed'),
        ]];
        $out[] = ['US', 'APR', 'US reply to the Examiner\'s answer (PTAB)', [
            $this->s('Examiner\'s answer received and reply deadline docketed (2 months)', 'Open'),
            $this->s('Answer analysed and new grounds checked'),
            $this->s('Reply brief drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Reply brief filed', 'In Progress', ['response_filed']),
            $this->s('Oral hearing requested or waived'),
            $this->s('PTAB decision received', 'In Progress', ['us_ptab_decision']),
            $this->s('Decision advised to the client', 'Completed'),
        ]];

        // ── European Patent Office ───────────────────────────────────
        $out[] = ['EP', 'GRT', 'EP grant (Rule 71(3) to mention of grant)', [
            $this->s('Communication under Rule 71(3) received (intention to grant)', 'Open', ['acceptance_received']),
            $this->s('Text of the patent checked with the client'),
            $this->s('Client approval of the text, or amendments proposed'),
            $this->s('Fees and claim translations deadline docketed (4 months from the communication)'),
            $this->s('Grant and printing fees paid, translations of the claims filed', 'In Progress', ['grant_fee_paid']),
            $this->s('Decision to grant awaited'),
            $this->s('Mention of grant published, patent specification issued', 'Granted', ['granted']),
            $this->s('Opposition period monitored (9 months from the mention of grant)'),
            $this->s('Validation in the designated states and unitary effect decided (unitary effect request within 1 month of the mention)'),
            $this->s('Renewal schedule set in each state (renewal service takes over)', 'Completed'),
        ]];
        $out[] = ['EP', 'APL', 'EP appeal to the Boards of Appeal (Art. 106 to 108)', [
            $this->s('Decision received and appeal deadline docketed (notice of appeal within 2 months of notification)', 'Open', ['refused']),
            $this->s('Decision analysed and strategy advised to the client'),
            $this->s('Client instructions and fee authority for the appeal'),
            $this->s('Notice of appeal filed and appeal fee paid', 'In Progress', ['appeal_filed']),
            $this->s('Statement of grounds deadline docketed (4 months from notification)'),
            $this->s('Statement of grounds drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Statement of grounds filed', 'In Progress', ['response_filed']),
            $this->s('Board\'s communication and further submissions'),
            $this->s('Oral proceedings attended', 'In Progress', ['hearing_held']),
            $this->s('Board decision awaited', 'On Hold'),
            $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
        ]];
        $out[] = ['EP', 'APR', 'EP appeal response (respondent)', [
            $this->s('Appeal and grounds received, reply deadline docketed', 'Open', ['appeal_filed']),
            $this->s('Grounds of appeal analysed'),
            $this->s('Reply strategy agreed with the client'),
            $this->s('Reply and any auxiliary requests drafted'),
            $this->s('Internal review'),
            $this->s('Client approval'),
            $this->s('Reply filed', 'In Progress', ['response_filed']),
            $this->s('Board\'s communication answered'),
            $this->s('Oral proceedings attended', 'In Progress', ['hearing_held']),
            $this->s('Board decision awaited', 'On Hold'),
            $this->s('Decision received and client advised', 'Completed', ['granted', 'refused']),
        ]];

        return $out;
    }

    public function up(): void
    {
        foreach ($this->library() as [$office, $service, $name, $stages]) {
            if (DB::table('jurisdiction_lifecycle_templates')->where(['jurisdiction' => $office, 'service_code' => $service, 'version' => self::VERSION])->exists()) {
                continue;
            }
            $id = DB::table('jurisdiction_lifecycle_templates')->insertGetId([
                'jurisdiction' => $office, 'service_code' => $service, 'name' => $name, 'version' => self::VERSION,
                'effective_from' => '2026-12-05', 'is_active' => false,
                'notes' => 'Draft. Approving it (a second person) replaces the current workflow for this office and service for new cases; existing cases keep their stages.',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_values($stages) as $i => [$stage, $status, $events]) {
                DB::table('jurisdiction_lifecycle_stages')->insert([
                    'jurisdiction_lifecycle_template_id' => $id,
                    'stage_code' => 'S'.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                    'stage_name' => $stage, 'sequence_order' => $i, 'target_duration_days' => 15,
                    'gate_criteria' => json_encode(array_filter(['project_status' => $status, 'advances_on_event_types' => $events ?: null])),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('jurisdiction_lifecycle_templates')->where(['version' => self::VERSION, 'is_active' => false])->pluck('id');
        DB::table('jurisdiction_lifecycle_stages')->whereIn('jurisdiction_lifecycle_template_id', $ids)->delete();
        DB::table('jurisdiction_lifecycle_templates')->whereIn('id', $ids)->delete();
    }
};
