<?php

declare(strict_types=1);

namespace Reflag;

/**
 * A client bound to one context, for evaluating several flags for the same user and company.
 * It shares its parent's definitions, telemetry queue and lifecycle.
 */
final class BoundClient
{
    /** @internal Use {@see ReflagClient::for()} or {@see ReflagClient::bind()}. */
    public function __construct(
        private readonly ReflagClient $client,
        public readonly ReflagContext $context,
        public readonly bool $telemetry = true,
        public readonly ?bool $active = null,
    ) {
    }

    /** Reads a flag. With no default this is a Boolean read; see {@see ReflagClient::getFlag()}. */
    public function getFlag(string $key, mixed $default = false): mixed
    {
        return $this->client->getFlag($key, $default, $this->context, $this->telemetry, $this->active);
    }

    public function enabled(string $key): bool
    {
        return $this->getFlag($key) === true;
    }

    public function disabled(string $key): bool
    {
        return !$this->enabled($key);
    }

    /** Reads a multivariate value. With the default `null`, any JSON value is accepted. */
    public function value(string $key, mixed $default = null): mixed
    {
        return $this->getFlag($key, $default);
    }

    /** @return array<string, mixed> */
    public function getFlags(): array
    {
        return $this->client->getFlags($this->context, $this->telemetry, $this->active);
    }

    public function getFlagsForBootstrap(): BootstrappedFlags
    {
        return $this->client->getFlagsForBootstrap($this->context, $this->telemetry, $this->active);
    }

    /**
     * Tracks an event for the bound user (and company). A no-op when telemetry is disabled for
     * this binding.
     *
     * @param array<string, mixed>|null $attributes
     */
    public function track(string $event, ?array $attributes = null, ?bool $active = null): void
    {
        if (!$this->telemetry) {
            return;
        }

        $userId = $this->context->userId();
        if ($userId === null) {
            $this->client->warn('bound-no-user', 'Cannot track an event for a bound context without a user ID');

            return;
        }

        $this->client->track($userId, $event, $attributes, $this->context->companyId(), $active ?? $this->active);
    }

    /** Returns a new binding with additional or replaced context. */
    public function with(array|ReflagContext $context): self
    {
        return new self($this->client, $this->context->merge(ReflagContext::from($context)), $this->telemetry, $this->active);
    }

    public function flush(): void
    {
        $this->client->flush();
    }
}
