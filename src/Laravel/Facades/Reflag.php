<?php

declare(strict_types=1);

namespace Reflag\Laravel\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Reflag\Laravel\Testing\ReflagFake;
use Reflag\ReflagClient;

/**
 * @method static mixed getFlag(string $key, mixed $default = false, mixed $context = null, bool $telemetry = true, ?bool $active = null)
 * @method static bool enabled(string $key, mixed $context = null)
 * @method static bool disabled(string $key, mixed $context = null)
 * @method static mixed value(string $key, mixed $default = null, mixed $context = null)
 * @method static array<string, mixed> getFlags(mixed $context = null, bool $telemetry = true, ?bool $active = null)
 * @method static \Reflag\BootstrappedFlags getFlagsForBootstrap(mixed $context = null, bool $telemetry = true, ?bool $active = null)
 * @method static \Reflag\BoundClient for(mixed $user = null, mixed $company = null, bool $telemetry = true, ?bool $active = null)
 * @method static \Reflag\BoundClient bind(mixed $context, bool $telemetry = true, ?bool $active = null)
 * @method static void updateUser(string|int $userId, ?array $attributes = null, ?bool $active = null)
 * @method static void updateCompany(string|int $companyId, ?array $attributes = null, string|int|null $userId = null, ?bool $active = null)
 * @method static void track(string|int $userId, string $event, ?array $attributes = null, string|int|null $companyId = null, ?bool $active = null)
 * @method static void setFlagOverrides(array|Closure $overrides)
 * @method static void clearFlagOverrides()
 * @method static mixed withFlagOverrides(array|Closure $overrides, callable $callback)
 * @method static array getFlagDefinitions()
 * @method static bool refreshFlags(?int $waitForVersion = null)
 * @method static void flush()
 * @method static int drainTelemetry()
 * @method static \Reflag\ClientStatus status()
 * @method static ?int flagStateVersion()
 *
 * @see ReflagClient
 */
final class Reflag extends Facade
{
    /**
     * Replaces the client with an offline fake that records checks and tracking.
     *
     * @param array<string, mixed>|Closure $flags Flag values, as for overrides.
     */
    public static function fake(array|Closure $flags = []): ReflagFake
    {
        $app = static::getFacadeApplication();
        $fake = new ReflagFake($flags, $app?->bound(\Reflag\Contracts\ContextResolver::class) ? $app->make(\Reflag\Contracts\ContextResolver::class) : null);
        static::swap($fake);
        $app?->instance(ReflagClient::class, $fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return ReflagClient::class;
    }
}
