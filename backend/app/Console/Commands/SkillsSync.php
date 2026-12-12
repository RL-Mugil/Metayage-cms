<?php

namespace App\Console\Commands;

use App\Services\Skills\SkillCatalog;
use App\Services\Skills\SkillDerivation;
use Illuminate\Console\Command;

class SkillsSync extends Command
{
    protected $signature = 'skills:sync {--derive : Also file matters under a domain and derive evidence and suggested levels}';

    protected $description = 'Sync the skill taxonomy from config/skills.php; with --derive, learn skills from past matters';

    public function handle(SkillDerivation $derivation): int
    {
        $this->info('Taxonomy: '.SkillCatalog::sync().' skills.');
        if ($this->option('derive')) {
            $this->info('Matters filed under a domain: '.$derivation->classifyProjects());
            $this->info('Evidence rows: '.$derivation->deriveEvidence());
            $this->info('Suggested levels: '.$derivation->deriveLevels());
        }

        return self::SUCCESS;
    }
}
