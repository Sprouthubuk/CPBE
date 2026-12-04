<?php

namespace App\Console\Commands;

use App\Services\PricingAssistant;
use Illuminate\Console\Command;

class PricingAssistantCheck extends Command
{
    protected $signature = 'platform:pricing-assistant';

    protected $description = 'Ask the AI pricing assistant about each live competition that is due a check (SOW 2.19)';

    public function handle(PricingAssistant $assistant): int
    {
        $n = $assistant->checkLive();
        if ($n) {
            $this->info("Checked {$n} competition(s).");
        }

        return self::SUCCESS;
    }
}
