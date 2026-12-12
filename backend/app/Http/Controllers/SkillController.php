<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\PersonSkill;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff skills: what each person is good at, from three sources - their own entry, a manager's
 * verified entry, and what the firm's own matters show they have handled. Only skill names and
 * levels are handled here; no HR, pay or leave data is read.
 */
class SkillController extends Controller
{
    public function catalog(): JsonResponse
    {
        return response()->json(['skills' => Skill::where('active', true)->orderBy('category')->orderBy('name')->get(['id', 'category', 'code', 'name'])->groupBy('category')]);
    }

    public function mine(Request $request): JsonResponse
    {
        $uid = $request->user()->id;

        return response()->json([
            'skills' => $this->personRows(PersonSkill::where('user_id', $uid)->get()),
            'evidence' => DB::table('person_skill_evidence as e')->join('skills as s', 's.id', '=', 'e.skill_id')->where('e.user_id', $uid)
                ->orderByDesc('e.matters')->get(['s.id as skill_id', 's.name', 's.category', 'e.matters', 'e.hours', 'e.last_worked_on']),
        ]);
    }

    public function saveMine(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $this->apply($request, userId: $request->user()->id, contractorId: null, rows: $data['skills'], source: 'self');

        return $this->mine($request);
    }

    /** Manager / HR view: every active staff member and consultant with their skills. */
    public function people(Request $request): JsonResponse
    {
        $users = User::whereIn('role', User::FIRM_STAFF_ROLES)->where('status', 'Active')->orderBy('name')->get(['id', 'name', 'role']);
        $bySkill = PersonSkill::with('skill:id,name,category')->get()->groupBy(fn ($r) => $r->user_id ? 'u'.$r->user_id : 'c'.$r->contractor_id);
        $map = fn ($rows) => $rows->map(fn ($r) => ['skill_id' => $r->skill_id, 'name' => $r->skill?->name, 'category' => $r->skill?->category, 'level' => $r->level,
            'source' => $r->source, 'verified' => (bool) $r->verified_at])->values();

        return response()->json([
            'people' => $users->map(fn ($u) => ['type' => 'user', 'id' => $u->id, 'name' => $u->name, 'role' => $u->role, 'skills' => $map($bySkill->get('u'.$u->id, collect()))]),
            'consultants' => Contractor::where('status', 'Active')->orderBy('name')->get(['id', 'name'])
                ->map(fn ($c) => ['type' => 'contractor', 'id' => $c->id, 'name' => $c->name, 'role' => 'consultant', 'skills' => $map($bySkill->get('c'.$c->id, collect()))]),
        ]);
    }

    /** A manager sets or corrects someone's levels; this counts as verified. */
    public function setPerson(Request $request, string $type, int $id): JsonResponse
    {
        abort_unless(in_array($type, ['user', 'contractor'], true), 404);
        $type === 'user' ? User::whereIn('role', User::FIRM_STAFF_ROLES)->findOrFail($id) : Contractor::findOrFail($id);
        $data = $this->validated($request);
        $this->apply($request, $type === 'user' ? $id : null, $type === 'contractor' ? $id : null, $data['skills'], 'manager');

        return $this->people($request);
    }

    /** CSV with columns: email, skill, level. skill is a code ("software") or category:code ("office:IN"). */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => 'required|file|mimes:csv,txt|max:1024']);
        $fh = fopen($request->file('file')->getRealPath(), 'r');
        $header = array_map(fn ($h) => strtolower(trim((string) $h, " \t\n\r\0\x0B\xEF\xBB\xBF")), (array) fgetcsv($fh));
        abort_unless(in_array('email', $header, true) && in_array('skill', $header, true) && in_array('level', $header, true), 422, 'The file needs the columns: email, skill, level.');
        $skills = Skill::where('active', true)->get();
        $users = User::whereIn('role', User::FIRM_STAFF_ROLES)->get(['id', 'email'])->mapWithKeys(fn ($u) => [strtolower((string) $u->email) => $u->id]);
        $contractors = Contractor::whereNotNull('email')->get(['id', 'email'])->mapWithKeys(fn ($c) => [strtolower((string) $c->email) => $c->id]);
        $done = 0;
        $errors = [];
        $line = 1;
        while (($cells = fgetcsv($fh)) !== false) {
            $line++;
            if (count(array_filter($cells, 'strlen')) === 0) {
                continue;
            }
            $row = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));
            $email = strtolower(trim($row['email']));
            $key = trim($row['skill']);
            $skill = str_contains($key, ':')
                ? $skills->first(fn ($s) => $s->category.':'.strtolower($s->code) === strtolower($key))
                : $skills->first(fn ($s) => strtolower($s->code) === strtolower($key)) ?? $skills->first(fn ($s) => strtolower($s->name) === strtolower($key));
            $level = (int) $row['level'];
            if (! $skill || $level < 0 || $level > 4 || (! isset($users[$email]) && ! isset($contractors[$email]))) {
                if (count($errors) < 50) {
                    $errors[] = "Line {$line}: ".(! $skill ? "unknown skill '{$key}'" : ($level < 0 || $level > 4 ? 'level must be 0 to 4' : "no staff member or consultant with email '{$email}'"));
                }

                continue;
            }
            $isUser = isset($users[$email]);
            $this->apply($request, $isUser ? $users[$email] : null, $isUser ? null : $contractors[$email], [['skill_id' => $skill->id, 'level' => $level]], 'manager', audit: false);
            $done++;
        }
        fclose($fh);
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'import', 'subject_type' => 'PersonSkill', 'subject_id' => 0,
            'metadata' => ['rows' => $done, 'errors' => count($errors)], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);

        return response()->json(['imported' => $done, 'errors' => $errors]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'skills' => 'required|array|max:200',
            'skills.*.skill_id' => 'required|integer|exists:skills,id',
            'skills.*.level' => 'required|integer|min:0|max:4',   // 0 removes the skill
        ]);
    }

    /** Set (or with level 0 remove) skills for one person, in one transaction with an audit entry. */
    private function apply(Request $request, ?int $userId, ?int $contractorId, array $rows, string $source, bool $audit = true): void
    {
        DB::transaction(function () use ($request, $userId, $contractorId, $rows, $source, $audit) {
            foreach ($rows as $r) {
                $where = ['skill_id' => $r['skill_id']] + ($userId ? ['user_id' => $userId] : ['contractor_id' => $contractorId]);
                if ((int) $r['level'] === 0) {
                    PersonSkill::where($where)->where('source', '!=', 'derived')->delete();
                    continue;
                }
                PersonSkill::updateOrCreate($where, [
                    'level' => (int) $r['level'], 'source' => $source,
                    'verified_by_id' => $source === 'manager' ? $request->user()->id : null,
                    'verified_at' => $source === 'manager' ? now() : null,
                ]);
            }
            if ($audit) {
                AuditLog::create(['user_id' => $request->user()->id, 'action' => 'update', 'subject_type' => 'PersonSkill', 'subject_id' => $userId ?? $contractorId,
                    'metadata' => ['type' => $userId ? 'user' : 'contractor', 'source' => $source, 'count' => count($rows)], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
            }
        });
    }

    private function personRows($rows): array
    {
        $names = Skill::whereIn('id', $rows->pluck('skill_id'))->get(['id', 'name', 'category'])->keyBy('id');

        return $rows->map(fn ($r) => ['skill_id' => $r->skill_id, 'name' => $names[$r->skill_id]->name ?? '', 'category' => $names[$r->skill_id]->category ?? '',
            'level' => $r->level, 'source' => $r->source, 'verified' => (bool) $r->verified_at])->values()->all();
    }
}
