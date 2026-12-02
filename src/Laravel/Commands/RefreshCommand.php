<?php

declare(strict_types=1);

namespace Reflag\Laravel\Commands;

use Illuminate\Console\Command;
use Reflag\ReflagClient;

final class RefreshCommand extends Command
{
    protected $signature = 'reflag:refresh {--wait-for-version= : Wait until Reflag has published this flag state version}';

    protected $description = 'Fetch Reflag flag definitions into the cache (schedule every minute)';

    public function handle(ReflagClient $reflag): int
    {
        if ($reflag->isOffline()) {
            $this->components->warn('Reflag is in offline mode; nothing to refresh.');

            return self::SUCCESS;
        }

        $version = $this->option('wait-for-version');
        if ($version !== null && !ctype_digit((string) $version)) {
            $this->components->error('--wait-for-version must be a non-negative integer.');

            return self::INVALID;
        }

        if (!$reflag->refreshFlags($version === null ? null : (int) $version)) {
            $this->components->error('Could not refresh Reflag flag definitions; see the log for details.');

            return self::FAILURE;
        }

        $this->components->info(sprintf('Reflag flag definitions are current (version %s).', $reflag->flagStateVersion() ?? 'unknown'));

        return self::SUCCESS;
    }
}
