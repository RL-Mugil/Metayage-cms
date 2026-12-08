<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Contractor;
use App\Models\PersonSkill;
use App\Models\Project;
use App\Models\Skill;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Skills\SkillCatalog;
use App\Services\Skills\SkillDerivation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SkillsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $email): User
    {
        return User::create(['name' => ucfirst($role), 'email' => $email, 'password' => bcrypt('password'), 'role' => $role, 'status' => 'Active']);
    }

    private function skill(string $category, string $code): Skill
    {
        return Skill::where('category', $category)->where('code', $code)->firstOrFail();
    }

    public function test_taxonomy_is_seeded_and_sync_is_repeatable_without_losing_people(): void
    {
        $this->assertGreaterThan(20, Skill::count());
        $u = $this->user('associate', 'a@sk.test');
        PersonSkill::create(['user_id' => $u->id, 'skill_id' => $this->skill('domain', 'software')->id, 'level' => 3, 'source' => 'self']);

        SkillCatalog::sync();

        $this->assertSame(1, PersonSkill::count());
        $this->assertSame(1, Skill::where('category', 'domain')->where('code', 'software')->count());
    }

    public function test_classify_picks_one_domain_and_leaves_ties_alone(): void
    {
        $domains = [1 => ['software', 'algorithm'], 2 => ['mechanical', 'gear']];

        $this->assertSame(1, SkillDerivation::classify('A machine learning algorithm for software testing', $domains));
        $this->assertSame(2, SkillDerivation::classify('Planetary gear assembly', $domains));
        $this->assertNull(SkillDerivation::classify('A software-driven gear', $domains));       // one hit each: unclear
        $this->assertNull(SkillDerivation::classify('Packaging', $domains));
    }

    public function test_evidence_and_suggested_levels_come_from_past_matters_and_never_overwrite_set_levels(): void
    {
        $eng = $this->user('associate', 'eng@sk.test');
        $client = Client::create(['client_code' => '901M', 'client_type' => 'organization', 'legal_name' => 'Skill Co', 'company_name' => 'Skill Co', 'nationality' => 'India', 'status' => 'Active']);
        $software = $this->skill('domain', 'software');
        foreach (range(1, 3) as $i) {
            $p = Project::create(['project_code' => "SK{$i}", 'docket_number' => "SK{$i}", 'client_id' => $client->id, 'project_type' => 'Patent', 'project_name' => 'M', 'status' => 'Open',
                'patent_office_code' => 'IN', 'service_code' => 'FER', 'technology_field' => 'machine learning software', 'patent_engineer_id' => $eng->id]);
            TimeEntry::create(['user_id' => $eng->id, 'project_id' => $p->id, 'duration_hours' => 4, 'entry_date' => now()->subDays($i)->toDateString(), 'billable' => true, 'status' => 'Submitted']);
        }
        PersonSkill::create(['user_id' => $eng->id, 'skill_id' => $this->skill('office', 'IN')->id, 'level' => 4, 'source' => 'manager']);
        $d = app(SkillDerivation::class);

        $this->assertSame(3, $d->classifyProjects());
        $d->deriveEvidence();
        $d->deriveLevels();

        $ev = DB::table('person_skill_evidence')->where('user_id', $eng->id)->where('skill_id', $software->id)->first();
        $this->assertSame(3, $ev->matters);
        $this->assertEquals(12.0, (float) $ev->hours);
        $this->assertSame(2, PersonSkill::where('user_id', $eng->id)->where('skill_id', $software->id)->value('level'));            // 3 matters = level 2
        $this->assertSame('derived', PersonSkill::where('user_id', $eng->id)->where('skill_id', $software->id)->value('source'));
        $this->assertSame(['level' => 4, 'source' => 'manager'], PersonSkill::where('user_id', $eng->id)->where('skill_id', $this->skill('office', 'IN')->id)->first(['level', 'source'])->only(['level', 'source']));   // untouched
        $this->assertNotNull(PersonSkill::where('user_id', $eng->id)->where('skill_id', $this->skill('service', 'examination')->id)->first());
    }

    public function test_a_person_sets_their_own_skills_and_can_remove_them_but_not_derived_rows_of_others(): void
    {
        $me = $this->user('associate', 'me@sk.test');
        $other = $this->user('associate', 'other@sk.test');
        $sw = $this->skill('domain', 'software');
        PersonSkill::create(['user_id' => $other->id, 'skill_id' => $sw->id, 'level' => 2, 'source' => 'derived']);

        $this->actingAs($me)->putJson('/api/skills/mine', ['skills' => [['skill_id' => $sw->id, 'level' => 3]]])->assertOk()->assertJsonPath('skills.0.level', 3);
        $this->actingAs($me)->putJson('/api/skills/mine', ['skills' => [['skill_id' => $sw->id, 'level' => 0]]])->assertOk()->assertJsonPath('skills', []);
        $this->actingAs($me)->putJson('/api/skills/mine', ['skills' => [['skill_id' => $sw->id, 'level' => 9]]])->assertStatus(422);
        $this->assertSame(1, PersonSkill::where('user_id', $other->id)->count());
    }

    public function test_managers_verify_team_skills_and_others_cannot(): void
    {
        $manager = $this->user('manager', 'mgr@sk.test');
        $member = $this->user('associate', 'mem@sk.test');
        $sw = $this->skill('domain', 'software');

        $this->actingAs($manager)->putJson("/api/skills/people/user/{$member->id}", ['skills' => [['skill_id' => $sw->id, 'level' => 4]]])->assertOk();
        $row = PersonSkill::where('user_id', $member->id)->first();
        $this->assertSame('manager', $row->source);
        $this->assertSame($manager->id, $row->verified_by_id);
        $this->assertNotNull($row->verified_at);

        $this->actingAs($member)->getJson('/api/skills/people')->assertForbidden();
        $this->actingAs($member)->putJson("/api/skills/people/user/{$manager->id}", ['skills' => [['skill_id' => $sw->id, 'level' => 1]]])->assertForbidden();
        $this->actingAs($this->user('client', 'cl@sk.test'))->getJson('/api/skills/mine')->assertForbidden();
    }

    public function test_csv_import_sets_levels_for_staff_and_consultants_and_reports_bad_rows(): void
    {
        $manager = $this->user('hr', 'hr@sk.test');
        $staff = $this->user('associate', 'staff@sk.test');
        $consultant = Contractor::create(['contractor_code' => 'CON1', 'name' => 'Freelance Agent', 'email' => 'freelance@sk.test', 'status' => 'Active']);
        $csv = "email,skill,level\nstaff@sk.test,office:IN,3\nstaff@sk.test,software,2\nfreelance@sk.test,hearing,4\nnobody@sk.test,software,2\nstaff@sk.test,unknownthing,1\nstaff@sk.test,software,7\n";
        $file = UploadedFile::fake()->createWithContent('skills.csv', $csv);

        $res = $this->actingAs($manager)->postJson('/api/skills/import', ['file' => $file])->assertOk();

        $this->assertSame(3, $res->json('imported'));
        $this->assertCount(3, $res->json('errors'));
        $this->assertSame(3, PersonSkill::where('user_id', $staff->id)->where('skill_id', $this->skill('office', 'IN')->id)->value('level'));
        $this->assertSame(4, PersonSkill::where('contractor_id', $consultant->id)->value('level'));
        $this->actingAs($staff)->postJson('/api/skills/import', ['file' => UploadedFile::fake()->createWithContent('s.csv', $csv)])->assertForbidden();
    }
}
