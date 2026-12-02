<?php

declare(strict_types=1);

namespace Reflag;

use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Reflag\Contracts\ContextResolver;
use Reflag\Contracts\ProvidesReflagContext;
use Reflag\Contracts\SharedStore;
use Reflag\Internal\Collection;
use Reflag\Internal\Definitions;
use Reflag\Internal\Events;
use Reflag\Internal\Json;
use Reflag\Internal\Overrides;
use Reflag\Internal\SystemClock;
use Reflag\Internal\Telemetry;
use Reflag\Internal\Transport;
use Reflag\Internal\Warnings;
use Reflag\Store\InMemoryStore;
use Throwable;
use TypeError;

/**
 * Reflag server SDK client.
 *
 * Flags are evaluated locally against cached definitions. Definitions live in a shared store
 * (in Laravel, your cache) and are revalidated in the background. Telemetry is queued during
 * the request and delivered when it ends ({@see terminate()}).
 *
 * Create one client per process (Laravel registers it as a singleton). It is safe to reuse
 * across requests in long-running servers.
 */
class ReflagClient
{
    private readonly ReflagOptions $options;

    private readonly ClockInterface $clock;

    private readonly Warnings $warnings;

    private readonly Definitions $definitions;

    private readonly Telemetry $telemetry;

    private readonly Overrides $overrides;

    private readonly bool $offline;

    private readonly bool $recording;

    private bool $dirty = false;

    /**
     * @param Closure(list<array>): void|null $recorder Internal: receives events instead of sending them.
     */
    public function __construct(ReflagOptions $options = new ReflagOptions(), ?Closure $recorder = null)
    {
        $this->clock = $options->clock ?? new SystemClock();
        $this->warnings = new Warnings($options->logger ?? new NullLogger(), $this->clock);
        $this->recording = $recorder !== null;

        $offline = $options->offline ?? self::envBool('REFLAG_OFFLINE');
        $secretKey = $options->secretKey ?? self::env('REFLAG_SECRET_KEY') ?? '';
        if (!$offline && trim($secretKey) === '') {
            throw new InvalidArgumentException('A Reflag secret key is required: set REFLAG_SECRET_KEY or pass secretKey, or enable offline mode');
        }

        $baseUrl = self::validateUrl($options->apiBaseUrl ?? self::env('REFLAG_API_BASE_URL') ?? ReflagOptions::DEFAULT_API_BASE_URL);
        $this->offline = $offline;
        $this->options = $options->with(secretKey: $secretKey, apiBaseUrl: $baseUrl, offline: $offline);

        $namespace = Json::canonicalHash(['secret' => $secretKey, 'endpoint' => $baseUrl, 'protocol' => 2]);
        $prefix = 'reflag:' . substr($namespace, 0, 16) . ':';
        $store = $options->store ?? new InMemoryStore($this->clock);
        $transport = $offline ? null : new Transport($baseUrl, $secretKey, $options->fetchTimeout, $options->httpClient);

        $this->definitions = new Definitions(
            $transport,
            $store,
            $prefix,
            $namespace,
            $options->fallbackProvider,
            $options->refreshInterval,
            $options->minRefreshInterval,
            $options->fetchTimeout,
            $options->fetchRetries,
            $options->coldStartWait,
            $this->clock,
            $this->warnings,
        );

        $buffered = match ($options->telemetryDriver) {
            TelemetryDriver::Request => false,
            TelemetryDriver::Cache => self::bufferable($store, true, $this->warnings),
            TelemetryDriver::Auto => self::bufferable($store, false, $this->warnings),
        };
        $this->telemetry = new Telemetry(
            $transport,
            $store,
            $prefix,
            $buffered && !$this->recording,
            $options->batchSize,
            $options->flushInterval,
            $options->maxPendingEvents,
            $options->maxPendingBatches,
            $options->dedupeWindow,
            $this->clock,
            $this->warnings,
            $recorder,
        );

        $this->overrides = new Overrides(
            $options->flagOverrides,
            Overrides::fromEnvironment(self::env('REFLAG_FLAGS_ENABLED'), self::env('REFLAG_FLAGS_DISABLED')),
        );
    }

    /**
     * Reads a flag.
     *
     * Without a default this is a Boolean read: anything other than a resolved `true` returns
     * `false`. A default selects the expected JSON category (bool, number, string, list or
     * object); a value of another category returns the default and logs a warning. Use
     * {@see value()} (default `null`) to accept any JSON value.
     *
     * @param array<string, mixed>|ReflagContext|ProvidesReflagContext|object|null $context
     *        Defaults to the context resolver's current context (in Laravel, the signed-in user).
     */
    public function getFlag(string $key, mixed $default = false, mixed $context = null, bool $telemetry = true, ?bool $active = null): mixed
    {
        if ($key === '') {
            throw new InvalidArgumentException('Flag keys must be non-empty');
        }

        $default = Json::copy($default);
        $context = $this->resolveContext($context);
        [$flags, $collection] = $this->evaluate($context, $key, $telemetry, $active);
        $result = $flags[$key];
        $this->warnDiagnostics($result);

        $hasValue = array_key_exists('value', $result);
        $useDefault = !$hasValue || ($default !== null && !Json::categoryMatches(Json::category($default), Json::category($result['value'])));
        if ($useDefault && $hasValue) {
            $this->warnings->warn('type:' . $key, 'Reflag flag {flag} returned an unexpected JSON type; using the default', ['flag' => $key]);
        }

        if ($telemetry) {
            $this->queueCheck($context, $useDefault ? ['resolved' => false] + $result : $result, $collection?->version);
        }

        return Json::toNative($useDefault ? $default : $result['value']);
    }

    /** Whether a Boolean flag is enabled for the context. */
    public function enabled(string $key, mixed $context = null): bool
    {
        return $this->getFlag($key, false, $context) === true;
    }

    public function disabled(string $key, mixed $context = null): bool
    {
        return !$this->enabled($key, $context);
    }

    /** Reads a multivariate flag's value. With the default `null`, any JSON value is accepted. */
    public function value(string $key, mixed $default = null, mixed $context = null): mixed
    {
        return $this->getFlag($key, $default, $context);
    }

    /**
     * Every flag's value for the context (`null` when a flag has no value). Registers a check
     * for each flag.
     *
     * @return array<string, mixed>
     */
    public function getFlags(mixed $context = null, bool $telemetry = true, ?bool $active = null): array
    {
        $context = $this->resolveContext($context);
        [$flags, $collection] = $this->evaluate($context, null, $telemetry, $active);
        $values = [];
        foreach ($flags as $key => $result) {
            $this->warnDiagnostics($result);
            if ($telemetry) {
                $this->queueCheck($context, $result, $collection?->version);
            }

            $values[$key] = Json::toNative($result['value'] ?? null);
        }

        return $values;
    }

    /**
     * Flag results for a client-side SDK. Does not register checks. The context is included in
     * full; see {@see BootstrappedFlags}.
     */
    public function getFlagsForBootstrap(mixed $context = null, bool $telemetry = true, ?bool $active = null): BootstrappedFlags
    {
        $context = $this->resolveContext($context);
        [$flags, $collection] = $this->evaluate($context, null, $telemetry, $active);
        $public = [];
        foreach ($flags as $key => $result) {
            if ($collection === null || !$collection->evaluator->hasFlag($key) || $collection->evaluator->isSecret($key)) {
                continue;
            }

            $result['errors'] = array_map(static function (array $error): array {
                unset($error['source']);

                return $error;
            }, $result['errors']);
            $public[$key] = $result;
        }

        return new BootstrappedFlags($context, $public, $collection?->version);
    }

    /**
     * Binds a context for several reads.
     *
     * @param array<string, mixed>|ReflagContext|object|null $user    A full context array, a
     *        ReflagContext, or a user model. Null uses the current context.
     * @param array<string, mixed>|object|null               $company Company attributes or a
     *        company/team model, merged into the context.
     */
    public function for(mixed $user = null, mixed $company = null, bool $telemetry = true, ?bool $active = null): BoundClient
    {
        $context = $this->resolveContext($user);
        if ($company !== null) {
            $context = $context->withCompany($this->resolveCompany($company));
        }

        return $this->bind($context, $telemetry, $active);
    }

    /** Binds an explicit context. Binding syncs the user and company to Reflag unless telemetry is off. */
    public function bind(mixed $context, bool $telemetry = true, ?bool $active = null): BoundClient
    {
        $context = $this->resolveContext($context);
        $this->syncContext($context, $telemetry, $active);

        return new BoundClient($this, $context, $telemetry, $active);
    }

    /**
     * Updates a user's attributes in Reflag. Sent even when automatic telemetry is disabled.
     *
     * @param array<string, mixed>|null $attributes Conventional names include name, email, avatar.
     * @param bool|null                 $active     Whether this counts as activity ("Last seen").
     */
    public function updateUser(string|int $userId, ?array $attributes = null, ?bool $active = null): void
    {
        $this->queue(Events::user(ReflagContext::normalizeId($userId), $attributes, $active), true);
    }

    /** @param array<string, mixed>|null $attributes */
    public function updateCompany(string|int $companyId, ?array $attributes = null, string|int|null $userId = null, ?bool $active = null): void
    {
        $this->queue(Events::company(
            ReflagContext::normalizeId($companyId),
            $userId === null ? null : ReflagContext::normalizeId($userId),
            $attributes,
            $active,
        ), true);
    }

    /** @param array<string, mixed>|null $attributes */
    public function track(string|int $userId, string $event, ?array $attributes = null, string|int|null $companyId = null, ?bool $active = null): void
    {
        $this->queue(Events::track(
            ReflagContext::normalizeId($userId),
            $event,
            $companyId === null ? null : ReflagContext::normalizeId($companyId),
            $attributes,
            $active,
        ), false);
    }

    /**
     * Replaces the client-wide overrides: a map of flag keys to values, or a closure receiving
     * the ReflagContext and returning such a map. Overrides apply after evaluation, so they do
     * not change flags that depend on the overridden flag.
     *
     * @param array<string, mixed>|Closure(ReflagContext): array<string, mixed> $overrides
     */
    public function setFlagOverrides(array|Closure $overrides): void
    {
        $this->overrides->set($overrides);
    }

    public function clearFlagOverrides(): void
    {
        $this->overrides->set([]);
    }

    /**
     * Runs a callback with an extra override layer that wins over the base overrides, and
     * removes it afterwards, even when the callback throws.
     *
     * @template T
     *
     * @param array<string, mixed>|Closure(ReflagContext): array<string, mixed> $overrides
     * @param callable(): T                                                      $callback
     *
     * @return T
     */
    public function withFlagOverrides(array|Closure $overrides, callable $callback): mixed
    {
        $id = $this->overrides->push($overrides);
        try {
            return $callback();
        } finally {
            $this->overrides->pop($id);
        }
    }

    /**
     * The current definitions as native arrays: `['flags' => [...], 'segments' => [...]]`.
     *
     * @return array{flags: list<array<string, mixed>>, segments: list<array<string, mixed>>}
     */
    public function getFlagDefinitions(): array
    {
        $collection = $this->definitions->current();

        return $collection === null ? ['flags' => [], 'segments' => []] : Json::toNative($collection->toWire());
    }

    /**
     * Fetches definitions now and stores them in the shared store. With a target version, waits
     * for the server to reach it. Returns whether usable definitions were confirmed.
     */
    public function refreshFlags(?int $waitForVersion = null): bool
    {
        return $this->definitions->refresh($waitForVersion);
    }

    /** Delivers queued telemetry: directly, or into the shared buffer with the cache driver. */
    public function flush(): void
    {
        try {
            $this->telemetry->flush();
        } catch (Throwable $error) {
            $this->warnings->warn('flush', 'Reflag telemetry flush failed: {error}', ['error' => $error::class]);
        }
    }

    /** Sends batches buffered in the shared store (cache driver). Returns the number of events sent. */
    public function drainTelemetry(): int
    {
        try {
            $this->telemetry->flush(false);
        } catch (Throwable $error) {
            $this->warnings->warn('flush', 'Reflag telemetry flush failed: {error}', ['error' => $error::class]);
        }

        return $this->telemetry->drain();
    }

    /**
     * End-of-request work: flushes telemetry and revalidates stale definitions. Laravel calls
     * this after the response is sent; plain PHP apps should call it at the end of each request
     * or job (it also runs when the client is destroyed).
     */
    public function terminate(): void
    {
        $this->dirty = false;
        $this->flush();
        try {
            $this->definitions->refreshIfStale();
        } catch (Throwable $error) {
            $this->warnings->warn('refresh', 'Reflag background refresh failed: {error}', ['error' => $error::class]);
        }
    }

    public function status(): ClientStatus
    {
        return $this->definitions->status();
    }

    public function flagStateVersion(): ?int
    {
        return $this->definitions->meta()['version'] ?? null;
    }

    public function isOffline(): bool
    {
        return $this->offline;
    }

    public function options(): ReflagOptions
    {
        return $this->options;
    }

    public function droppedEvents(): int
    {
        return $this->telemetry->droppedEvents();
    }

    /** @internal */
    public function warn(string $identity, string $message): void
    {
        $this->warnings->warn($identity, $message);
    }

    public function __destruct()
    {
        if ($this->dirty) {
            try {
                $this->terminate();
            } catch (Throwable) {
                // Never throw from a destructor.
            }
        }
    }

    /** Converts any accepted context form to a ReflagContext. */
    public function resolveContext(mixed $context): ReflagContext
    {
        return match (true) {
            $context === null => $this->options->contextResolver?->current() ?? new ReflagContext(),
            $context instanceof ReflagContext => $context,
            is_array($context), $context instanceof ProvidesReflagContext => ReflagContext::from($context),
            is_object($context) && $this->options->contextResolver !== null => $this->options->contextResolver->resolve($context, 'user'),
            default => throw new TypeError(sprintf(
                'Reflag context must be an array, ReflagContext or ProvidesReflagContext, got %s. Configure a context resolver to pass other objects.',
                get_debug_type($context),
            )),
        };
    }

    /** @return array<string, mixed>|null */
    private function resolveCompany(mixed $company): ?array
    {
        if (is_array($company)) {
            return $company;
        }

        $context = match (true) {
            $company instanceof ReflagContext => $company,
            $company instanceof ProvidesReflagContext => ReflagContext::from($company),
            is_object($company) && $this->options->contextResolver !== null => $this->options->contextResolver->resolve($company, 'company'),
            default => throw new TypeError('Reflag company must be an array or a model the context resolver supports'),
        };

        return $context->company;
    }

    /**
     * @return array{array<string, array>, ?Collection}
     */
    private function evaluate(ReflagContext $context, ?string $key, bool $telemetry, ?bool $active): array
    {
        $this->dirty = true;
        $this->syncContext($context, $telemetry, $active);
        $collection = $this->definitions->current();
        $native = $context->toArray();
        $flags = [];
        if ($collection !== null) {
            if ($key === null) {
                $flags = $collection->evaluator->evaluateAll($native);
            } elseif ($collection->evaluator->hasFlag($key)) {
                $flags[$key] = $collection->evaluator->evaluateFlag($native, $key);
            }

            if ($collection->source === 'static') {
                // Static values do not identify authored variants.
                foreach ($flags as $name => $result) {
                    $flags[$name] = self::localResult($name, $result['value'] ?? null, array_key_exists('value', $result));
                }
            }
        }

        foreach ($this->overrides->resolve($context) as $name => $value) {
            if ($key === null || $key === $name) {
                $flags[$name] = self::localResult($name, $value, true);
            }
        }

        if ($key !== null && !isset($flags[$key])) {
            $flags[$key] = self::localResult($key, null, false);
        }

        return [$flags, $collection];
    }

    private static function localResult(string $key, mixed $value, bool $hasValue): array
    {
        $result = ['flagKey' => $key, 'resolved' => false, 'ruleResults' => [], 'errors' => []];
        if ($hasValue) {
            $result['value'] = $value;
        }

        return $result;
    }

    private function syncContext(ReflagContext $context, bool $telemetry, ?bool $active): void
    {
        if (!$telemetry || !$this->sendsTelemetry()) {
            return;
        }

        if ($context->company !== null && isset($context->company['id'])) {
            $attributes = $context->company;
            unset($attributes['id']);
            $this->queue(Events::company($context->company['id'], $context->userId(), $attributes, $active), true);
        }

        if ($context->user !== null && isset($context->user['id'])) {
            $attributes = $context->user;
            unset($attributes['id']);
            $this->queue(Events::user($context->user['id'], $attributes, $active), true);
        }
    }

    private function queueCheck(ReflagContext $context, array $result, ?int $version): void
    {
        if ($this->sendsTelemetry()) {
            $this->queue(Events::check($context, $result, $version), true);
        }
    }

    private function queue(array $event, bool $dedupe): void
    {
        if (!$this->sendsTelemetry()) {
            return;
        }

        $this->dirty = true;
        $this->telemetry->enqueue($event, $dedupe);
    }

    private function sendsTelemetry(): bool
    {
        return !$this->offline || $this->recording;
    }

    private function warnDiagnostics(array $result): void
    {
        if (($result['errors'] ?? []) === []) {
            return;
        }

        $codes = implode(',', array_unique(array_map(static fn (array $error): string => $error['code'], $result['errors'])));
        $this->warnings->warn(
            'diagnostics:' . $result['flagKey'] . ':' . $codes,
            'Reflag flag {flag} could not evaluate some targeting rules: {codes}',
            ['flag' => $result['flagKey'], 'codes' => $codes],
        );
    }

    private static function bufferable(SharedStore $store, bool $explicit, Warnings $warnings): bool
    {
        if ($store->isShared() && $store->supportsAtomicOperations()) {
            return true;
        }

        if ($explicit) {
            $warnings->warn('driver', 'The Reflag cache telemetry driver needs a shared store with atomic operations; sending per request instead');
        }

        return false;
    }

    private static function validateUrl(string $url): string
    {
        $parts = parse_url($url);
        if (
            $parts === false
            || !in_array($parts['scheme'] ?? null, ['https', 'http'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('The Reflag API base URL must be an absolute HTTP(S) URL without credentials, query or fragment');
        }

        return rtrim($url, '/') . '/';
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function envBool(string $name): bool
    {
        $value = self::env($name);
        if ($value === null) {
            return false;
        }

        return match (strtolower($value)) {
            'true', '1', 'on', 'yes' => true,
            'false', '0', 'off', 'no' => false,
            default => throw new InvalidArgumentException("{$name} must be true or false"),
        };
    }
}
