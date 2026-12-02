<?php

declare(strict_types=1);

namespace Reflag;

use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Reflag\Contracts\ContextResolver;
use Reflag\Contracts\ProvidesReflagContext;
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

    private bool $dirty = false;

    /**
     * @param Closure(list<array>): void|null $recorder Internal: receives events instead of sending them.
     */
    public function __construct(ReflagOptions $options = new ReflagOptions(), ?Closure $recorder = null)
    {
        $this->clock = $options->clock ?? new SystemClock();
        $this->warnings = new Warnings($options->logger ?? new NullLogger(), $this->clock);

        $offline = $options->offline ?? self::envBool('REFLAG_OFFLINE');
        $secretKey = $options->secretKey ?? self::env('REFLAG_SECRET_KEY') ?? '';
        if (!$offline && trim($secretKey) === '') {
            throw new InvalidArgumentException('A Reflag secret key is required: set REFLAG_SECRET_KEY or pass secretKey, or enable offline mode');
        }

        $baseUrl = self::validateUrl($options->apiBaseUrl ?? self::env('REFLAG_API_BASE_URL') ?? ReflagOptions::DEFAULT_API_BASE_URL);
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

        $canBuffer = $store->isShared() && $store->supportsAtomicOperations();
        if ($options->telemetryDriver === TelemetryDriver::Cache && !$canBuffer) {
            $this->warnings->warn('driver', 'The Reflag cache telemetry driver needs a shared store with atomic operations; sending per request instead');
        }

        $this->telemetry = new Telemetry(
            match (true) {
                $recorder !== null => static function (array $events) use ($recorder): void {
                    $recorder($events);
                },
                $transport !== null => $transport->postBulk(...),
                default => null,
            },
            $store,
            $prefix,
            $recorder === null && $canBuffer && $options->telemetryDriver !== TelemetryDriver::Request,
            $options->batchSize,
            $options->flushInterval,
            $options->maxPendingEvents,
            $options->maxPendingBatches,
            $options->dedupeWindow,
            $this->clock,
            $this->warnings,
        );

        // Fakes ignore REFLAG_FLAGS_* so tests see only the flags they were given.
        $this->overrides = new Overrides(
            $options->flagOverrides,
            $recorder === null ? Overrides::fromEnvironment(self::env('REFLAG_FLAGS_ENABLED'), self::env('REFLAG_FLAGS_DISABLED')) : [],
        );
    }

    /**
     * Reads a flag.
     *
     * Without a default this is a Boolean read: anything other than a resolved `true` returns
     * `false`. A default selects the expected JSON category (bool, number, string, list or
     * object); a value of another category returns the default and logs a warning. A `null`
     * default accepts any JSON value.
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
            $key = (string) $key; // PHP turns numeric-string keys like "123" into ints.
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
            $key = (string) $key; // PHP turns numeric-string keys like "123" into ints.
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
     *        company model (your team, account or workspace), merged into the context.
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
        $this->queue(Events::user(ReflagContext::normalizeId($userId), $attributes, $active));
    }

    /** @param array<string, mixed>|null $attributes */
    public function updateCompany(string|int $companyId, ?array $attributes = null, string|int|null $userId = null, ?bool $active = null): void
    {
        $this->queue(Events::company(
            ReflagContext::normalizeId($companyId),
            $userId === null ? null : ReflagContext::normalizeId($userId),
            $attributes,
            $active,
        ));
    }

    /**
     * Replaces the client-wide overrides, including any from REFLAG_FLAGS_ENABLED and
     * REFLAG_FLAGS_DISABLED: a map of flag keys to values, or a closure receiving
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
        $this->telemetry->flush();
    }

    /** Sends batches buffered in the shared store (cache driver). Returns the number of events sent. */
    public function drainTelemetry(): int
    {
        $this->telemetry->flush(drain: false);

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
        return $this->options->offline === true;
    }

    public function options(): ReflagOptions
    {
        return $this->options;
    }

    public function droppedEvents(): int
    {
        return $this->telemetry->droppedEvents();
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
        return $context === null
            ? $this->options->contextResolver?->current() ?? new ReflagContext()
            : $this->resolveSubject($context, 'user');
    }

    /** @return array<string, mixed>|null */
    private function resolveCompany(mixed $company): ?array
    {
        return is_array($company) ? $company : $this->resolveSubject($company, 'company')->company;
    }

    /** @param 'user'|'company' $role */
    private function resolveSubject(mixed $subject, string $role): ReflagContext
    {
        return match (true) {
            $subject instanceof ReflagContext => $subject,
            is_array($subject), $subject instanceof ProvidesReflagContext => ReflagContext::from($subject),
            is_object($subject) && $this->options->contextResolver !== null => $this->options->contextResolver->resolve($subject, $role),
            default => throw new TypeError(sprintf(
                'Reflag %s must be an array, ReflagContext or ProvidesReflagContext, got %s. Configure a context resolver to pass other objects.',
                $role === 'user' ? 'context' : 'company',
                get_debug_type($subject),
            )),
        };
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
            $now = $this->clock->now();
            if ($key === null) {
                $flags = $collection->evaluator->evaluateAll($native, $now);
            } elseif ($collection->evaluator->hasFlag($key)) {
                $flags[$key] = $collection->evaluator->evaluateFlag($native, $key, $now);
            }

            if ($collection->source === 'static') {
                // Static values do not identify authored variants.
                foreach ($flags as $name => $result) {
                    $name = (string) $name;
                    $flags[$name] = self::localResult($name, $result['value'] ?? null, array_key_exists('value', $result));
                }
            }
        }

        foreach ($this->overrides->resolve($context) as $name => $value) {
            $name = (string) $name;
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
        if (!$telemetry || !$this->telemetry->isEnabled()) {
            return;
        }

        if (isset($context->company['id'])) {
            $attributes = $context->company;
            unset($attributes['id']);
            $this->queue(Events::company($context->company['id'], $context->userId(), $attributes, $active));
        }

        if (isset($context->user['id'])) {
            $attributes = $context->user;
            unset($attributes['id']);
            $this->queue(Events::user($context->user['id'], $attributes, $active));
        }
    }

    private function queueCheck(ReflagContext $context, array $result, ?int $version): void
    {
        if ($this->telemetry->isEnabled()) {
            $this->queue(Events::check($context, $result, $version));
        }
    }

    private function queue(array $event): void
    {
        $this->dirty = true;
        $this->telemetry->enqueue($event);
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
        $value = filter_var(self::env($name) ?? 'false', FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $value ?? throw new InvalidArgumentException("{$name} must be true or false");
    }
}
