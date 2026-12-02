<?php

declare(strict_types=1);

namespace Reflag\Laravel\Commands;

use Illuminate\Console\Command;
use Reflag\FlagUpdatesListener;
use Reflag\ReflagClient;

final class ListenCommand extends Command
{
    protected $signature = 'reflag:listen
        {--max-time=0 : Stop after this many seconds (0 = run until stopped)}
        {--no-drain : Do not send buffered telemetry while listening}';

    protected $description = 'Keep cached Reflag flag definitions up to date through push updates (run under Supervisor)';

    private bool $stopping = false;

    public function handle(ReflagClient $reflag): int
    {
        if ($reflag->isOffline()) {
            $this->components->error('Reflag is in offline mode; push sync is unavailable.');

            return self::FAILURE;
        }

        if (extension_loaded('pcntl')) {
            $this->trap([SIGTERM, SIGINT, SIGQUIT], function (): void {
                $this->stopping = true;
            });
        }

        $this->components->info('Listening for Reflag flag updates…');
        (new FlagUpdatesListener($reflag, drainTelemetry: !$this->option('no-drain')))->run(
            fn (): bool => $this->stopping,
            (float) $this->option('max-time'),
            function (string $event, array $data): void {
                match ($event) {
                    'connected' => $this->components->info('Connected; definitions refreshed.'),
                    'updated' => $this->line(sprintf('  Flags updated to version %d.', $data['flagStateVersion'])),
                    'disconnected' => $this->components->warn(sprintf('Disconnected; reconnecting in %ds.', (int) $data['retryIn'])),
                    default => null,
                };
            },
        );

        return self::SUCCESS;
    }
}
