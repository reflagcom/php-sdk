<?php

declare(strict_types=1);

namespace Reflag\Internal;

use InvalidArgumentException;
use Reflag\ReflagContext;

/**
 * Builders for `/bulk` items. Events are kept as native arrays (so they serialize into any
 * cache) and converted to wire JSON, with maps as objects, only when sent.
 *
 * @internal
 */
final class Events
{
    /** @param array<string, mixed>|null $attributes */
    public static function user(string $userId, ?array $attributes, ?bool $active): array
    {
        return self::withActive(['type' => 'user', 'userId' => $userId] + self::attributes($attributes), $active);
    }

    /** @param array<string, mixed>|null $attributes */
    public static function company(string $companyId, ?string $userId, ?array $attributes, ?bool $active): array
    {
        $event = ['type' => 'company', 'companyId' => $companyId];
        if ($userId !== null) {
            $event['userId'] = $userId;
        }

        return self::withActive($event + self::attributes($attributes), $active);
    }

    /** @param array<string, mixed>|null $attributes */
    public static function track(string $userId, string $event, ?string $companyId, ?array $attributes, ?bool $active): array
    {
        if (trim($event) === '' || !mb_check_encoding($event, 'UTF-8')) {
            throw new InvalidArgumentException('Event names must be non-empty strings');
        }

        $item = ['type' => 'event', 'event' => $event, 'userId' => $userId];
        if ($companyId !== null) {
            $item['companyId'] = $companyId;
        }

        return self::withActive($item + self::attributes($attributes), $active);
    }

    /**
     * A flag check. `evalResult` is the selected variant key, never the JSON payload, and is only
     * present for authored selections (not defaults, overrides or static fallbacks).
     */
    public static function check(ReflagContext $context, array $result, ?int $flagStateVersion): array
    {
        $event = [
            'type' => 'feature-flag-event',
            'action' => 'check',
            'key' => $result['flagKey'],
            'evalContext' => $context->toArray(),
            'evalRuleResults' => array_map(static fn (array $rule): bool => $rule['matched'], $result['ruleResults'] ?? []),
        ];
        if ($flagStateVersion !== null) {
            $event['flagStateVersion'] = $flagStateVersion;
        }

        if (($result['errors'] ?? []) !== []) {
            $event['evalErrors'] = $result['errors'];
        }

        if ($result['resolved']) {
            $event['evalResult'] = $result['variantKey'];
            $event['sourceVersionId'] = $result['sourceVersionId'];
            $event['matchedRuleId'] = $result['matchedRuleId'];
        }

        return $event;
    }

    /** Converts a native event to its wire shape, encoding attribute maps as JSON objects. */
    public static function toWire(array $event): array
    {
        if (array_key_exists('attributes', $event)) {
            $event['attributes'] = (object) $event['attributes'];
        }

        if (array_key_exists('context', $event)) {
            $event['context'] = (object) $event['context'];
        }

        if (array_key_exists('evalContext', $event)) {
            $event['evalContext'] = (object) array_map(static fn ($part) => (object) $part, $event['evalContext']);
        }

        return $event;
    }

    /** @return array{attributes?: array<string, mixed>} */
    private static function attributes(?array $attributes): array
    {
        if ($attributes === null) {
            return [];
        }

        $copied = Json::copy($attributes);
        if ($copied !== [] && array_is_list($copied)) {
            throw new InvalidArgumentException('Attributes must be a map of names to JSON values');
        }

        return ['attributes' => $copied];
    }

    private static function withActive(array $event, ?bool $active): array
    {
        if ($active !== null) {
            $event['context'] = ['active' => $active];
        }

        return $event;
    }
}
