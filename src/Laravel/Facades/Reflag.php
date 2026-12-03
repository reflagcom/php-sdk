<?php

declare(strict_types=1);

namespace Reflag\Laravel\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Reflag\Laravel\Testing\ReflagFake;
use Reflag\ReflagClient;

/**
 * @method static mixed getFlag(string $key, mixed $default = false, mixed $context = null, bool $telemetry = true, ?bool $active = null)
 * @method static array<string, mixed> getFlags(mixed $context = null, bool $telemetry = true, ?bool $active = null)
 * @method static \Reflag\BootstrappedFlags getFlagsForBootstrap(mixed $context = null, bool $telemetry = true, ?bool $active = null)
 * @method static \Reflag\BoundClient for(mixed $user = null, mixed $company = null, bool $telemetry = true, ?bool $active = null)
 * @method static \Reflag\BoundClient bind(mixed $context, bool $telemetry = true, ?bool $active = null)
 * @method static void updateUser(string|int $userId, ?array $attributes = null, ?bool $active = null)
 * @method static void updateCompany(string|int $companyId, ?array $attributes = null, string|int|null $userId = null, ?bool $active = null)
 * @method static void setFlagOverrides(array|Closure $overrides)
 * @method static void clearFlagOverrides()
 * @method static mixed withFlagOverrides(array|Closure $overrides, callable $callback)
 * @method static array getFlagDefinitions()
 * @method static bool refreshFlags(?int $waitForVersion = null)
 * @method static void flush()
 * @method static int drainTelemetry()
 * @method static \Reflag\ClientStatus status()
 * @method static ?int flagStateVersion()
 * @method static void assertFlagChecked(string $key, ?\Closure $callback = null) After {@see fake()}.
 * @method static void assertFlagNotChecked(string $key) After {@see fake()}.
 * @method static void assertUserUpdated(string|int $userId) After {@see fake()}.
 * @method static void assertCompanyUpdated(string|int $companyId) After {@see fake()}.
 * @method static list<array<string, mixed>> recorded(?string $type = null) After {@see fake()}.
 *
 * @see ReflagClient
 */
final class Reflag extends Facade
{
    /**
     * Replaces the client with an offline fake that records flag checks and attribute updates.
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
