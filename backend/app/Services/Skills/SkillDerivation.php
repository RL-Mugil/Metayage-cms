<?php

namespace App\Services\Skills;

use App\Models\PersonSkill;
use App\Models\Skill;
use Illuminate\Support\Facades\DB;

/**
 * Reads what people have actually worked on: matters where they were the manager, secondary manager or
 * patent engineer, and hours logged. Produces evidence per person and skill, suggested (derived) levels
 * where nobody has set one, and files matters under a technology domain from their free-text field.
 * Never overwrites a level a person or manager has set.
 */
class SkillDerivation
{
    /** Domain skill id for a technology description, or null when none or more than one domain match equally. */
    public static function classify(string $text, array $domains): ?int
    {
        $text = mb_strtolower($text);
        $best = null;
        $bestHits = 0;
        $tie = false;
        foreach ($domains as $id => $keywords) {
            $hits = 0;
            foreach ($keywords as $k) {
                if (preg_match('/\b'.preg_quote(mb_strtolower($k), '/').'/u', $text)) {
                    $hits++;
                }
            }
            if ($hits > $bestHits) {
                $best = $id;
                $bestHits = $hits;
                $tie = false;
            } elseif ($hits > 0 && $hits === $bestHits) {
                $tie = true;
            }
        }

        return ($bestHits > 0 && ! $tie) ? $best : null;
    }

    /** File matters with no domain yet. Returns how many were classified. */
    public function classifyProjects(): int
    {
        $domains = Skill::where('category', 'domain')->where('active', true)->get()->mapWithKeys(fn ($s) => [$s->id => (array) $s->keywords])->all();
        $count = 0;
        DB::table('projects')->whereNull('technology_skill_id')->whereNull('deleted_at')->whereNotNull('technology_field')->where('technology_field', '!=', '')
            ->orderBy('id')->select('id', 'technology_field')->chunk(500, function ($rows) use ($domains, &$count) {
                foreach ($rows as $r) {
                    if ($id = self::classify((string) $r->technology_field, $domains)) {
                        DB::table('projects')->where('id', $r->id)->update(['technology_skill_id' => $id]);
                        $count++;
                    }
                }
            });

        return $count;
    }

    /** @return int number of evidence rows written */
    public function deriveEvidence(): int
    {
        $skillId = Skill::where('active', true)->get()->groupBy('category')->map(fn ($g) => $g->pluck('id', 'code'));
        $serviceMap = SkillCatalog::serviceMap();
        $hours = DB::table('time_entries')->groupBy('project_id', 'user_id')->selectRaw('project_id, user_id, sum(duration_hours) h, max(entry_date) d')->get()
            ->groupBy('project_id');

        $acc = [];   // [user_id][skill_id] => [matters, hours, last]
        $touch = function (int $user, ?int $skill, float $h, ?string $last) use (&$acc) {
            if (! $skill) {
                return;
            }
            $a = &$acc[$user][$skill];
            $a = $a ?? ['matters' => 0, 'hours' => 0.0, 'last' => null];
            $a['matters']++;
            $a['hours'] += $h;
            if ($last && (! $a['last'] || $last > $a['last'])) {
                $a['last'] = $last;
            }
        };

        DB::table('projects')->whereNull('deleted_at')
            ->select('id', 'service_code', 'patent_office_code', 'technology_skill_id', 'assigned_manager_id', 'secondary_manager_id', 'patent_engineer_id', 'updated_at')
            ->orderBy('id')->chunk(1000, function ($projects) use ($skillId, $serviceMap, $hours, $touch) {
                foreach ($projects as $p) {
                    $people = [];
                    foreach ([$p->assigned_manager_id, $p->secondary_manager_id, $p->patent_engineer_id] as $uid) {
                        if ($uid) {
                            $people[(int) $uid] = ['h' => 0.0, 'd' => substr((string) $p->updated_at, 0, 10)];
                        }
                    }
                    foreach ($hours->get($p->id, collect()) as $t) {
                        $people[(int) $t->user_id] = ['h' => (float) $t->h, 'd' => (string) $t->d ?: ($people[(int) $t->user_id]['d'] ?? null)];
                    }
                    $skills = array_filter([
                        $p->technology_skill_id ? (int) $p->technology_skill_id : null,
                        $p->patent_office_code ? ($skillId['office'][strtoupper($p->patent_office_code)] ?? null) : null,
                        $p->service_code && isset($serviceMap[strtoupper($p->service_code)]) ? ($skillId['service'][$serviceMap[strtoupper($p->service_code)]] ?? null) : null,
                    ]);
                    foreach ($people as $uid => $info) {
                        foreach ($skills as $sid) {
                            $touch($uid, (int) $sid, $info['h'], $info['d']);
                        }
                    }
                }
            });

        $now = now();
        $rows = 0;
        DB::transaction(function () use ($acc, $now, &$rows) {
            DB::table('person_skill_evidence')->delete();
            $batch = [];
            foreach ($acc as $uid => $skills) {
                foreach ($skills as $sid => $a) {
                    $batch[] = ['user_id' => $uid, 'skill_id' => $sid, 'matters' => $a['matters'], 'hours' => round($a['hours'], 2), 'last_worked_on' => $a['last'], 'computed_at' => $now];
                }
            }
            foreach (array_chunk($batch, 500) as $chunk) {
                DB::table('person_skill_evidence')->insert($chunk);
            }
            $rows = count($batch);
        });

        return $rows;
    }

    /** Suggested levels from evidence, only where nobody has set a level. Existing derived rows follow the evidence. */
    public function deriveLevels(): int
    {
        $count = 0;
        $evidence = DB::table('person_skill_evidence')->get();
        $explicit = PersonSkill::whereIn('source', ['self', 'manager'])->whereNotNull('user_id')->get(['user_id', 'skill_id'])->map(fn ($r) => $r->user_id.'|'.$r->skill_id)->flip();
        $seen = [];
        foreach ($evidence as $e) {
            $key = $e->user_id.'|'.$e->skill_id;
            $level = SkillCatalog::levelFor((int) $e->matters);
            if ($level < 1 || isset($explicit[$key])) {
                continue;
            }
            PersonSkill::updateOrCreate(['user_id' => $e->user_id, 'skill_id' => $e->skill_id], ['level' => $level, 'source' => 'derived']);
            $seen[] = $key;
            $count++;
        }
        // A derived suggestion with no evidence left (matters reassigned or removed) is dropped.
        PersonSkill::where('source', 'derived')->whereNotNull('user_id')->get(['id', 'user_id', 'skill_id'])
            ->reject(fn ($r) => in_array($r->user_id.'|'.$r->skill_id, $seen, true))->each->delete();

        return $count;
    }
}
