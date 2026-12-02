<?php

declare(strict_types=1);

namespace Reflag\Internal;

use Closure;
use InvalidArgumentException;
use Reflag\ReflagContext;

/**
 * Local flag overrides, applied after evaluation. Base overrides are client-wide; scoped layers
 * pushed by {@see \Reflag\ReflagClient::withFlagOverrides()} win over them and are removed when
 * their callback returns.
 *
 * @internal
 */
final class Overrides
{
    /**
     * @var array<string, mixed> From REFLAG_FLAGS_ENABLED / REFLAG_FLAGS_DISABLED. Part of the base
     *      overrides, below the configured ones, so replacing the base clears them too.
     */
    private array $environment;

    private Closure $base;

    /** @var array<int, Closure> */
    private array $scopes = [];

    private int $nextScope = 0;

    public function __construct(array|Closure $overrides, array $environment)
    {
        $this->environment = $environment;
        $this->base = self::factory($overrides);
    }

    public function set(array|Closure $overrides): void
    {
        $this->environment = [];
        $this->base = self::factory($overrides);
    }

    public function push(array|Closure $overrides): int
    {
        $id = $this->nextScope++;
        $this->scopes[$id] = self::factory($overrides);

        return $id;
    }

    public function pop(int $id): void
    {
        unset($this->scopes[$id]);
    }

    /** @return array<string, mixed> Override values for the context, keyed by flag. */
    public function resolve(ReflagContext $context): array
    {
        $values = $this->environment;
        foreach ([$this->base, ...array_values($this->scopes)] as $factory) {
            $result = Json::copyMap($factory($context), 'Flag override callbacks must return a map of flag keys to values');
            foreach ($result as $key => $value) {
                if ((string) $key === '') {
                    throw new InvalidArgumentException('Flag override keys must be non-empty');
                }

                $values[(string) $key] = $value;
            }
        }

        return $values;
    }

    /** @return array<string, bool> */
    public static function fromEnvironment(?string $enabled, ?string $disabled): array
    {
        $values = [];
        foreach ([[$enabled, true], [$disabled, false]] as [$list, $value]) {
            foreach (explode(',', (string) $list) as $key) {
                $key = trim($key);
                if ($key !== '') {
                    $values[$key] = $value;
                }
            }
        }

        return $values;
    }

    private static function factory(array|Closure $overrides): Closure
    {
        if ($overrides instanceof Closure) {
            return $overrides;
        }

        $copied = Json::copyMap($overrides, 'Flag overrides must map flag keys to values');

        return static fn (): array => $copied;
    }
}
