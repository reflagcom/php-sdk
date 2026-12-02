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

    /** @return array<string, mixed> */
    public function getFlags(): array
    {
        return $this->client->getFlags($this->context, $this->telemetry, $this->active);
    }

    public function getFlagsForBootstrap(): BootstrappedFlags
    {
        return $this->client->getFlagsForBootstrap($this->context, $this->telemetry, $this->active);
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
