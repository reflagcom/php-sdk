<?php

declare(strict_types=1);

namespace Reflag\Laravel\Commands;

use Illuminate\Console\Command;
use Reflag\ReflagClient;

final class FlushCommand extends Command
{
    protected $signature = 'reflag:flush';

    protected $description = 'Send buffered Reflag telemetry (schedule every minute with the cache telemetry driver)';

    public function handle(ReflagClient $reflag): int
    {
        if ($reflag->isOffline()) {
            return self::SUCCESS;
        }

        $sent = 0;
        // Bounded: each drain sends up to 1,000 buffered request batches.
        for ($i = 0; $i < 20; $i++) {
            $batch = $reflag->drainTelemetry();
            $sent += $batch;
            if ($batch === 0) {
                break;
            }
        }

        $this->components->info("Sent {$sent} Reflag telemetry events.");

        return self::SUCCESS;
    }
}
