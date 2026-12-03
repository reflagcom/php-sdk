<?php

declare(strict_types=1);

namespace Reflag\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use InvalidArgumentException;
use Reflag\Contracts\ContextResolver;
use Reflag\Contracts\FlagsFallbackProvider;
use Reflag\Fallback\ReflagFallbackProviders;
use Reflag\Fallback\SnapshotJson;
use Reflag\Internal\Overrides;
use Reflag\Laravel\Commands\FlushCommand;
use Reflag\Laravel\Commands\ListenCommand;
use Reflag\Laravel\Commands\RefreshCommand;
use Reflag\Laravel\Middleware\EnsureFlagsAreEnabled;
use Reflag\ReflagClient;
use Reflag\ReflagOptions;
use Reflag\TelemetryDriver;

final class ReflagServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/reflag.php', 'reflag');

        $this->app->singleton(ContextResolver::class, function (Application $app): ContextResolver {
            $config = $app['config']->get('reflag.context', []);
            $class = $config['resolver'] ?? AuthContextResolver::class;

            return $app->make($class, ['guard' => $config['guard'] ?? null, 'company' => $config['company'] ?? null]);
        });

        $this->app->singleton(ReflagClient::class, fn (Application $app): ReflagClient => new ReflagClient($this->options($app)));
        $this->app->alias(ReflagClient::class, 'reflag');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/reflag.php' => config_path('reflag.php')], 'reflag-config');
            $this->commands([RefreshCommand::class, FlushCommand::class, ListenCommand::class]);
        }

        // Route::get(...)->middleware('reflag:new-dashboard')
        $this->app['router']->aliasMiddleware('reflag', EnsureFlagsAreEnabled::class);

        $flush = function (): void {
            if ($this->app->resolved(ReflagClient::class)) {
                $this->app->make(ReflagClient::class)->terminate();
            }
        };

        // After the response has been sent (PHP-FPM, Octane) or the console command finished.
        $this->app->terminating($flush);

        // Queue workers are long-running: flush after every job.
        $events = $this->app['events'];
        $events->listen(JobProcessed::class, $flush);
        $events->listen(JobExceptionOccurred::class, $flush);
        $events->listen(Looping::class, $flush);

        // Only when views are compiled, so API, queue and console requests skip loading Blade.
        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            // @flag('key') … @elseflag('other') … @else … @endflag, and @unlessflag('key').
            $blade->if('flag', static fn (string $key, mixed $context = null): bool => app(ReflagClient::class)->getFlag($key, false, $context) === true);

            // <script>window.reflagBootstrap = @reflagBootstrap;</script>
            $blade->directive('reflagBootstrap', static fn (string $expression): string => '<?php echo app(\\' . ReflagClient::class . '::class)->getFlagsForBootstrap(' . $expression . ')->toHtmlSafeJson(); ?>');
        });
    }

    private function options(Application $app): ReflagOptions
    {
        $config = $app['config']->get('reflag', []);
        $cache = $app['cache']->store($config['cache_store'] ?? null);
        $logger = $app['log']->channel($config['log_channel'] ?? null);

        $environment = Overrides::fromEnvironment($config['flags_enabled'] ?? null, $config['flags_disabled'] ?? null);

        return new ReflagOptions(
            secretKey: self::stringOrNull($config['secret_key'] ?? null),
            apiBaseUrl: self::stringOrNull($config['api_base_url'] ?? null),
            offline: filter_var($config['offline'] ?? false, FILTER_VALIDATE_BOOL),
            store: new LaravelStore($cache),
            fallbackProvider: $this->fallback($app, $config['fallback'] ?? []),
            logger: $logger,
            // Bind "reflag.http_client" to a PSR-18 client to customize transport (proxies, TLS).
            httpClient: $app->bound('reflag.http_client') ? $app->make('reflag.http_client') : null,
            contextResolver: $app->make(ContextResolver::class),
            telemetryDriver: TelemetryDriver::from($config['telemetry_driver'] ?? 'auto'),
            flagOverrides: array_replace($environment, $config['overrides'] ?? []),
            pushUrl: self::stringOrNull($config['push_url'] ?? null),
            refreshInterval: (float) ($config['refresh_interval'] ?? 60),
            fetchTimeout: (float) ($config['fetch_timeout'] ?? 10),
            fetchRetries: (int) ($config['fetch_retries'] ?? 3),
            coldStartWait: (float) ($config['cold_start_wait'] ?? 5),
            batchSize: (int) ($config['batch_size'] ?? 100),
            flushInterval: (float) ($config['flush_interval'] ?? 10),
        );
    }

    private function fallback(Application $app, array $config): ?FlagsFallbackProvider
    {
        $driver = $config['driver'] ?? null;
        $prefix = $config['prefix'] ?? SnapshotJson::DEFAULT_PREFIX;

        return match ($driver) {
            null, '', 'none' => null,
            'static' => ReflagFallbackProviders::static($config['flags'] ?? []),
            'file' => ReflagFallbackProviders::file($config['directory'] ?? storage_path('reflag')),
            'disk' => new DiskFallbackProvider($app['filesystem']->disk($config['disk'] ?? null), $prefix),
            'redis' => ReflagFallbackProviders::redis($app['redis']->connection($config['connection'] ?? 'default')),
            's3' => ReflagFallbackProviders::s3($app->make(\Aws\S3\S3Client::class), self::required($config, 'bucket'), $prefix),
            'gcs' => ReflagFallbackProviders::gcs($app->make(\Google\Cloud\Storage\StorageClient::class), self::required($config, 'bucket'), $prefix),
            'azure' => ReflagFallbackProviders::azureBlob(self::required($config, 'azure_sas_url'), $prefix),
            default => self::custom($app, $driver),
        };
    }

    private static function custom(Application $app, string $class): FlagsFallbackProvider
    {
        $provider = $app->make($class);
        if (!$provider instanceof FlagsFallbackProvider) {
            throw new InvalidArgumentException("Reflag fallback driver {$class} must implement FlagsFallbackProvider");
        }

        return $provider;
    }

    private static function required(array $config, string $key): string
    {
        $value = $config[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException("reflag.fallback.{$key} is required for this fallback driver");
        }

        return $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
