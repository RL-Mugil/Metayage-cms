<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Inventor;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/** IPO Forms 5, 9, 18 and 18A: filled from the case and the saved Form 1 details, in the Patent Office's own wording. */
class IpoFilingFormsTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    private User $paralegal;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $client = Client::create([
            'client_code' => '397M', 'client_type' => 'organization',
            'legal_name' => 'Acme Robotics Private Limited', 'company_name' => 'Acme Robotics',
            'nationality' => 'India', 'country' => 'India', 'state' => 'Karnataka', 'status' => 'Active',
            'address_house' => '12', 'address_street' => 'MG Road', 'city' => 'Bengaluru', 'pincode' => '560001',
            'contact_email' => 'ip@acme.test', 'phone' => '9876543210',
        ]);
        $this->paralegal = $this->user('paralegal', 'para@firm.test');
        $this->project = Project::create([
            'project_code' => '397M001INCPT', 'docket_number' => '397M001INCPT', 'client_id' => $client->id,
            'project_type' => 'Patent', 'project_name' => 'Gripper', 'invention_title' => 'Adaptive Robotic Gripper',
            'patent_office_code' => 'IN', 'service_code' => 'CPT', 'status' => 'Open', 'patent_engineer_id' => $this->paralegal->id,
            'application_number' => '202641012345', 'filing_date' => '2026-03-14',
        ]);
        $inventor = Inventor::create([
            'full_name' => 'KUMAR Ravi', 'nationality' => 'Indian', 'country_of_residence' => 'India',
            'address_house' => '4', 'address_street' => 'Lake View', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'country' => 'India', 'pincode' => '600001',
        ]);
        $this->project->syncInventors([$inventor->id]);

        $this->agent = $this->user('partner', 'agent@firm.test', 'Arjun Mehta');
        $this->agent->update(['patent_agent_no' => 'IN/PA-1234']);
        foreach (['name' => 'Metayage Private Limited', 'address' => '207 EGPI Arcadia, Bangalore', 'email' => 'filing@firm.test', 'mobile' => '9000000002'] as $key => $value) {
            DB::table('system_settings')->updateOrInsert(['key' => 'ipo_service_'.$key], ['value' => $value]);
        }

        Sanctum::actingAs($this->paralegal);
        $this->putJson("/api/projects/{$this->project->id}/ipo-forms/form1", [
            'application_type' => 'ordinary', 'sub_type' => 'none', 'applicant_category' => 'other_than_natural', 'agent_user_ids' => [$this->agent->id],
        ])->assertOk();
    }

    private function user(string $role, string $email, string $name = 'User'): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function generate(string $form, array $options = []): string
    {
        $response = $this->postJson("/api/projects/{$this->project->id}/ipo-forms/{$form}/generate", $options)->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->baseResponse->getFile()->getPathname()) === true);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }

    /** @param  string[]  $expected */
    private function assertHas(string $xml, array $expected): void
    {
        foreach ($expected as $text) {
            $this->assertStringContainsString(htmlspecialchars($text, ENT_XML1 | ENT_QUOTES), $xml, "Missing: {$text}");
        }
    }

    public function test_the_forms_tab_gets_the_case_particulars_and_what_is_missing(): void
    {
        $data = $this->getJson("/api/projects/{$this->project->id}/ipo-forms/filing")->assertOk()->json();

        $this->assertSame('202641012345', $data['application_number']);
        $this->assertSame('2026-03-14', $data['filing_date']);
        $this->assertSame('Adaptive Robotic Gripper', $data['title']);
        $this->assertFalse($data['is_pct']);
        $this->assertSame([], $data['missing']['form9']);

        $this->project->update(['application_number' => null, 'filing_date' => null]);
        $missing = $this->getJson("/api/projects/{$this->project->id}/ipo-forms/filing")->assertOk()->json('missing.form18');
        $this->assertContains('The application number is not on the case (enter it here or on the case).', $missing);
        $this->assertContains('The filing date is not on the case.', $missing);
    }

    public function test_form5_names_the_inventors_and_strikes_the_boxes_that_do_not_apply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-23 05:00:00', 'UTC'));
        $xml = $this->generate('form5');
        Carbon::setTestNow();

        $this->assertHas($xml, [
            'FORM 5', 'DECLARATION AS TO INVENTORSHIP', '[See section 10(6) and rule 13(6)]', 'Acme Robotics Private Limited',
            'my /our application numbered 202641012345 dated 14/03/2026 is/are',
            '(a) NAME: KUMAR Ravi', '(b) NATIONALITY: Indian', '(c) ADDRESS: 4, Lake View, Chennai, Tamil Nadu - 600001, India',
            'Arjun Mehta (IN/PA-1234)', 'Dated this 23rd day of November 2026', 'The Patent Office, at Chennai',
        ]);
        // Boxes 3 and 4 are struck out unless asked for.
        $this->assertStringContainsString('<w:strike/>', $xml);

        $kept = $this->generate('form5', ['convention_declaration' => true, 'additional_inventors' => true]);
        $this->assertLessThan(substr_count($xml, '<w:strike/>'), substr_count($kept, '<w:strike/>'));
    }

    public function test_form9_is_the_request_for_early_publication(): void
    {
        $xml = $this->generate('form9');

        $this->assertHas($xml, [
            'FORM 9', 'REQUEST FOR PUBLICATION', '[ See section 11A(2); rule 24A ]', 'Acme Robotics Private Limited', 'Nationality: India',
            'hereby request for early publication of my/our application for Patent No. 202641012345 dated 14/03/2026 under section 11A(2) of the Act.',
            'Note: - For fee : See First Schedule',
        ]);
    }

    public function test_the_application_number_and_date_can_be_corrected_in_the_dialog(): void
    {
        $xml = $this->generate('form9', ['application_number' => '202699999999', 'filing_date' => '2026-05-01']);

        $this->assertHas($xml, ['Patent No. 202699999999 dated 01/05/2026']);
        $this->assertStringNotContainsString('202641012345', $xml);
    }

    public function test_form18_is_the_applicants_request_unless_the_case_is_pct(): void
    {
        $xml = $this->generate('form18');

        $this->assertHas($xml, [
            'FORM 18', 'REQUEST/EXPRESS REQUEST FOR EXAMINATION OF APPLICATION FOR PATENT', '[See section 11B and rule 20(4)(ii), 24B(1)(i)]',
            '(FOR OFFICE USE ONLY)', 'I/We hereby request that my/our application for patent no. 202641012345 filed on 14/03/2026 for the invention titled Adaptive Robotic Gripper shall be examined under sections 12 and 13 of the Act.',
            'Metayage Private Limited', '207 EGPI Arcadia, Bangalore', 'Arjun Mehta (IN/PA-1234)',
        ]);
        // The express request and the interested-person statement are printed but struck out.
        $this->assertStringContainsString('<w:strike/>', $xml);

        // A PCT national phase case defaults to the express request.
        $this->putJson("/api/projects/{$this->project->id}/ipo-forms/form1", [
            'application_type' => 'pct_np', 'sub_type' => 'none', 'applicant_category' => 'other_than_natural', 'agent_user_ids' => [$this->agent->id],
            'pct' => ['application_number' => 'PCT/IN2025/050123', 'filing_date' => '2025-02-01'],
        ])->assertOk();
        $pct = $this->generate('form18', ['pct_country' => 'India']);
        $this->assertHas($pct, [
            'I/We hereby make an express request that my/our application for patent no. 202641012345 filed on 14/03/2026 based on Patent Cooperation Treaty (PCT) application no. PCT/IN2025/050123 dated 01/02/2025 made in country India shall be examined under sections 12 and 13 of the Act, immediately without waiting for the expiry of 31 months as specified in rule 20(4)(ii).',
        ]);
    }

    public function test_form18a_ticks_the_chosen_ground_and_strikes_the_other_requests(): void
    {
        $xml = $this->generate('form18a', ['variant' => 'examine', 'startup' => true]);

        $this->assertHas($xml, [
            'FORM 18 A', 'REQUEST FOR EXPEDITED EXAMINATION OF APPLICATION FOR PATENT', '[See section 11B and Rule 24C]',
            'I/We Acme Robotics Private Limited hereby request that my/our application for patent no. 202641012345 filed on 14/03/2026 for the invention titled Adaptive Robotic Gripper shall be examined under sections 12 and 13 of the Act.',
            '☒ that the applicant is a startup, or',
            '☐ that India has been indicated as the competent International Searching Authority or elected as an International Preliminary Examining Authority in the corresponding international application.',
            'ADDRESS FOR SERVICE IN INDIA:', 'For fee: See First Schedule.',
        ]);
        $this->assertStringContainsString('<w:strike/>', $xml);

        $convert = $this->generate('form18a', ['variant' => 'convert', 'request_number' => 'RQ-5521', 'india_isa' => true]);
        $this->assertHas($convert, [
            'my/our request for examination bearing no. RQ-5521 for application for patent no. 202641012345 filed on 14/03/2026',
            'may be converted to a request for expedited examination of patent application under rule 24C',
            '☒ that India has been indicated as the competent International Searching Authority',
        ]);
    }

    public function test_an_unknown_form_is_not_found_and_a_stranger_cannot_generate(): void
    {
        $this->postJson("/api/projects/{$this->project->id}/ipo-forms/form99/generate")->assertNotFound();

        Sanctum::actingAs($this->user('client', 'client@acme.test'));
        $this->postJson("/api/projects/{$this->project->id}/ipo-forms/form9/generate")->assertForbidden();
        $this->getJson("/api/projects/{$this->project->id}/ipo-forms/filing")->assertForbidden();
    }

    public function test_generating_is_recorded_in_the_audit_log(): void
    {
        $this->generate('form18');

        $this->assertDatabaseHas('audit_logs', ['action' => 'ipo_form18_generated', 'subject_id' => $this->project->id]);
    }
}
