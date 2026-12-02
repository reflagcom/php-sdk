<?php

declare(strict_types=1);

namespace Reflag;

use InvalidArgumentException;
use JsonSerializable;
use Reflag\Contracts\ProvidesReflagContext;
use Reflag\Internal\Json;

/**
 * The user, company and other attributes flags are evaluated against.
 *
 * Well-known fields are `id`, `name`, `email` (users only) and `avatar`; everything else is
 * an attribute. IDs may be non-empty strings or integers and are sent as strings. Attribute
 * names are case-sensitive. Nested arrays are supported and flattened to dotted paths for
 * targeting, for example `company.address.country`.
 */
final class ReflagContext implements JsonSerializable
{
    /** @var array<string, mixed>|null */
    public readonly ?array $user;

    /** @var array<string, mixed>|null */
    public readonly ?array $company;

    /** @var array<string, mixed> */
    public readonly array $other;

    /**
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>|null $company
     * @param array<string, mixed>      $other
     */
    public function __construct(?array $user = null, ?array $company = null, array $other = [])
    {
        $this->user = self::entity($user, 'user');
        $this->company = self::entity($company, 'company');
        $copied = Json::copy($other);
        if (!is_array($copied) || ($copied !== [] && array_is_list($copied))) {
            throw new InvalidArgumentException('Reflag context "other" must be a map of attributes');
        }

        $this->other = $copied;
    }

    /**
     * Builds a context from an array (`['user' => [...], 'company' => [...], 'other' => [...]]`),
     * an object implementing {@see ProvidesReflagContext}, or another ReflagContext.
     */
    public static function from(array|self|ProvidesReflagContext|null $context): self
    {
        if ($context === null) {
            return new self();
        }

        if ($context instanceof self) {
            return $context;
        }

        if ($context instanceof ProvidesReflagContext) {
            return self::from($context->toReflagContext());
        }

        $unknown = array_diff(array_keys($context), ['user', 'company', 'other']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Reflag context accepts only user, company and other keys');
        }

        foreach (['user', 'company', 'other'] as $key) {
            if (isset($context[$key]) && !is_array($context[$key])) {
                throw new InvalidArgumentException("Reflag context \"{$key}\" must be an array");
            }
        }

        return new self($context['user'] ?? null, $context['company'] ?? null, $context['other'] ?? []);
    }

    /** Returns a copy where the given context's non-empty parts replace this one's. */
    public function merge(self $context): self
    {
        return new self(
            $context->user ?? $this->user,
            $context->company ?? $this->company,
            array_replace($this->other, $context->other),
        );
    }

    public function withUser(?array $user): self
    {
        return new self($user, $this->company, $this->other);
    }

    public function withCompany(?array $company): self
    {
        return new self($this->user, $company, $this->other);
    }

    public function withOther(array $other): self
    {
        return new self($this->user, $this->company, $other);
    }

    public function userId(): ?string
    {
        return $this->user['id'] ?? null;
    }

    public function companyId(): ?string
    {
        return $this->company['id'] ?? null;
    }

    /** @return array{user?: array<string, mixed>, company?: array<string, mixed>, other?: array<string, mixed>} */
    public function toArray(): array
    {
        return array_filter(
            ['user' => $this->user, 'company' => $this->company, 'other' => $this->other],
            static fn ($value) => $value !== null && $value !== [],
        );
    }

    public function jsonSerialize(): array
    {
        $result = [];
        foreach ($this->toArray() as $key => $value) {
            $result[$key] = (object) $value;
        }

        return $result;
    }

    /** Normalizes an ID: non-empty string, or integer within the JavaScript-safe range. */
    public static function normalizeId(mixed $value): string
    {
        if (is_string($value) && $value !== '' && mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (is_int($value) && abs($value) <= Json::MAX_SAFE_INTEGER) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return self::normalizeId((string) $value);
        }

        throw new InvalidArgumentException('Reflag IDs must be non-empty strings or integers');
    }

    /** @return array<string, mixed>|null */
    private static function entity(?array $entity, string $kind): ?array
    {
        if ($entity === null) {
            return null;
        }

        $attributes = $entity['attributes'] ?? [];
        unset($entity['attributes']);
        if (!is_array($attributes)) {
            throw new InvalidArgumentException("Reflag {$kind} attributes must be an array");
        }

        if (array_intersect_key($attributes, $entity) !== []) {
            throw new InvalidArgumentException("Reflag {$kind} attributes collide with top-level fields");
        }

        $id = $entity['id'] ?? null;
        unset($entity['id']);
        $entity = Json::copy($entity + $attributes);
        if ($entity !== [] && array_is_list($entity)) {
            throw new InvalidArgumentException("Reflag {$kind} context must be a map of attributes");
        }

        $wellKnown = $kind === 'user' ? ['name', 'email', 'avatar'] : ['name', 'avatar'];
        foreach ($wellKnown as $field) {
            if (!array_key_exists($field, $entity)) {
                continue;
            }

            if ($entity[$field] === null) {
                unset($entity[$field]);
            } elseif (!is_string($entity[$field])) {
                throw new InvalidArgumentException("Reflag {$kind} {$field} must be a string");
            }
        }

        if ($id !== null) {
            $entity = ['id' => self::normalizeId($id)] + $entity;
        }

        return $entity === [] ? null : $entity;
    }
}
