<?php

namespace App\Console\Commands;

use App\Services\Tips\ClientTipGenerator;
use Illuminate\Console\Command;

/** Drafts proactive client messages from the docket. Nothing reaches a client until staff approve it. */
class GenerateClientTips extends Command
{
    protected $signature = 'tips:generate';

    protected $description = 'Draft proactive client tips (renewals, deadlines) for staff review';

    public function handle(ClientTipGenerator $generator): int
    {
        $this->info('Drafted '.$generator->run().' client tip(s).');

        return self::SUCCESS;
    }
}
