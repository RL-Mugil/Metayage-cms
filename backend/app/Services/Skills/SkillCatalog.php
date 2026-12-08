<?php

namespace App\Services\Skills;

use App\Models\Skill;

/** Keeps the skills table in line with config/skills.php. Never deletes: a removed entry is switched off. */
class SkillCatalog
{
    public static function sync(): int
    {
        $cfg = config('skills');
        $wanted = [];
        $n = 0;
        foreach ($cfg['domains'] as $code => [$name, $keywords]) {
            $wanted[] = ['domain', $code, $name, $keywords];
        }
        foreach ($cfg['offices'] as $code => $name) {
            $wanted[] = ['office', $code, $name, null];
        }
        foreach ($cfg['services'] as $code => [$name]) {
            $wanted[] = ['service', $code, $name, null];
        }
        foreach ($cfg['languages'] as $code => $name) {
            $wanted[] = ['language', $code, $name, null];
        }
        $keep = [];
        foreach ($wanted as [$category, $code, $name, $keywords]) {
            $skill = Skill::updateOrCreate(['category' => $category, 'code' => $code], ['name' => $name, 'keywords' => $keywords, 'active' => true]);
            $keep[] = $skill->id;
            $n++;
        }
        Skill::whereNotIn('id', $keep)->update(['active' => false]);

        return $n;
    }

    /** service_code => service skill code, from config. */
    public static function serviceMap(): array
    {
        $map = [];
        foreach (config('skills.services') as $skill => [, $codes]) {
            foreach ($codes as $code) {
                $map[strtoupper($code)] = $skill;
            }
        }

        return $map;
    }

    /** Level 1-4 for a number of matters handled, from config. */
    public static function levelFor(int $matters): int
    {
        $level = 0;
        foreach (config('skills.derived_levels') as $min => $lvl) {
            if ($matters >= $min) {
                $level = $lvl;
            }
        }

        return $level;
    }
}
