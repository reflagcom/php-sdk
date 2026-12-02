<?php

declare(strict_types=1);

namespace Reflag\Internal;

use InvalidArgumentException;
use stdClass;

/**
 * A validated protocol-v2 collection and its prepared evaluator. Collections are replaced
 * atomically: a collection that fails validation is never partially published.
 *
 * @internal
 */
final class Collection
{
    private const OPERATORS = [
        'IS', 'IS_NOT', 'ANY_OF', 'NOT_ANY_OF', 'CONTAINS', 'NOT_CONTAINS', 'GT', 'LT',
        'AFTER', 'BEFORE', 'DATE_AFTER', 'DATE_BEFORE', 'SET', 'NOT_SET', 'IS_TRUE', 'IS_FALSE',
    ];

    public readonly Evaluator $evaluator;

    /**
     * @param list<array> $flags    Wire flags; variant values keep their decoded wire form.
     * @param list<array> $segments
     * @param string      $source   "live" for authored definitions, "static" for value-only fallbacks.
     */
    private function __construct(
        public readonly array $flags,
        public readonly array $segments,
        public readonly ?int $version,
        public readonly string $source,
    ) {
        $this->evaluator = new Evaluator($flags, $segments);
    }

    /**
     * Validates a decoded collection (objects as stdClass or arrays) and prepares it.
     *
     * @throws InvalidArgumentException without echoing raw definitions or values.
     */
    public static function prepare(mixed $collection, ?int $version, string $source = 'live'): self
    {
        $collection = self::object($collection);
        $flags = self::listOf($collection['flags'] ?? null);
        $segments = self::listOf($collection['segments'] ?? null);

        $preparedFlags = [];
        foreach ($flags as $flag) {
            $preparedFlags[] = self::flag($flag);
        }

        $preparedSegments = [];
        foreach ($segments as $segment) {
            $segment = self::object($segment);
            self::require(is_string($segment['key'] ?? null));
            $preparedSegments[] = ['key' => $segment['key'], 'filter' => self::filter($segment['filter'] ?? null)];
        }

        try {
            return new self($preparedFlags, $preparedSegments, $version, $source);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Invalid protocol-v2 flag collection');
        }
    }

    /** Rebuilds a collection that was already validated, for example from the shared cache. */
    public static function restore(array $flags, array $segments, ?int $version, string $source): self
    {
        return new self($flags, $segments, $version, $source);
    }

    public static function isVersion(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= Json::MAX_SAFE_INTEGER;
    }

    /** The wire collection, with objects as stdClass, suitable for JSON encoding. */
    public function toWire(): array
    {
        return [
            'flags' => array_map(static function (array $flag): array {
                $flag['variants'] = (object) $flag['variants'];

                return $flag;
            }, $this->flags),
            'segments' => $this->segments,
        ];
    }

    private static function flag(mixed $value): array
    {
        $flag = self::object($value);
        self::require(is_string($flag['key'] ?? null) && $flag['key'] !== '');
        self::require(is_string($flag['sourceVersionId'] ?? null) && $flag['sourceVersionId'] !== '');

        $variants = $flag['variants'] ?? null;
        self::require($variants instanceof stdClass || (is_array($variants) && !array_is_list($variants)));
        $variants = $variants instanceof stdClass ? get_object_vars($variants) : $variants;
        self::require($variants !== []);
        $copied = [];
        foreach ($variants as $key => $variantValue) {
            self::require((string) $key !== '');
            $copied[(string) $key] = self::wireValue($variantValue);
        }

        $rules = self::listOf($flag['rules'] ?? null);
        self::require($rules !== []);
        $ids = [];
        $preparedRules = [];
        foreach ($rules as $rule) {
            $rule = self::object($rule);
            $id = $rule['id'] ?? null;
            self::require(is_string($id) && $id !== '' && !isset($ids[$id]));
            $ids[$id] = true;
            $preparedRules[] = [
                'id' => $id,
                'filter' => self::filter($rule['filter'] ?? null),
                'result' => self::result($rule['result'] ?? null, $copied),
            ];
        }

        $last = $preparedRules[count($preparedRules) - 1];
        self::require($last['filter']['type'] === 'constant' && $last['filter']['value'] === true);
        self::require($last['result']['type'] === 'variant');

        $prepared = [
            'key' => $flag['key'],
            'sourceVersionId' => $flag['sourceVersionId'],
            'variants' => $copied,
            'rules' => $preparedRules,
        ];
        // Only an explicit false lets a flag leave the server in bootstrap payloads.
        if (array_key_exists('secret', $flag)) {
            $prepared['secret'] = $flag['secret'] !== false;
        }

        return $prepared;
    }

    /** @param array<string, mixed> $variants */
    private static function result(mixed $value, array $variants): array
    {
        $result = self::object($value);
        if (($result['type'] ?? null) === 'percentageDistribution') {
            self::require(is_string($result['key'] ?? null) && $result['key'] !== '');
            self::require(is_string($result['attribute'] ?? null) && $result['attribute'] !== '');
            $allocations = self::listOf($result['allocations'] ?? null);
            self::require($allocations !== []);
            $total = 0;
            $prepared = [];
            foreach ($allocations as $allocation) {
                $allocation = self::object($allocation);
                $percentage = $allocation['percentage'] ?? null;
                // The evaluator supports thousandths; the wire contract requires integers.
                self::require((is_int($percentage) || is_float($percentage)) && floor($percentage) == $percentage);
                self::require($percentage >= 0 && $percentage <= 100);
                $total += (int) $percentage;
                $prepared[] = [
                    'percentage' => $percentage,
                    'destination' => self::destination($allocation['destination'] ?? null, $variants, true),
                ];
            }

            self::require($total === 100);

            return [
                'type' => 'percentageDistribution',
                'key' => $result['key'],
                'attribute' => $result['attribute'],
                'allocations' => $prepared,
            ];
        }

        return self::destination($result, $variants, false);
    }

    /** @param array<string, mixed> $variants */
    private static function destination(mixed $value, array $variants, bool $allowNextRule): array
    {
        $destination = self::object($value);
        if ($allowNextRule && ($destination['type'] ?? null) === 'nextRule') {
            return ['type' => 'nextRule'];
        }

        self::require(($destination['type'] ?? null) === 'variant');
        $key = $destination['variantKey'] ?? null;
        self::require(is_string($key) && array_key_exists($key, $variants));

        return ['type' => 'variant', 'variantKey' => $key];
    }

    private static function filter(mixed $value): array
    {
        $filter = self::object($value);
        switch ($filter['type'] ?? null) {
            case 'constant':
                self::require(is_bool($filter['value'] ?? null));

                return ['type' => 'constant', 'value' => $filter['value']];
            case 'context':
                self::require(is_string($filter['field'] ?? null));
                self::require(in_array($filter['operator'] ?? null, self::OPERATORS, true));
                $values = array_key_exists('values', $filter) ? self::listOf($filter['values']) : [];
                foreach ($values as $item) {
                    self::require(is_string($item));
                }

                return ['type' => 'context', 'field' => $filter['field'], 'operator' => $filter['operator'], 'values' => $values];
            case 'rolloutPercentage':
                self::require(is_string($filter['key'] ?? null) && is_string($filter['partialRolloutAttribute'] ?? null));
                $threshold = $filter['partialRolloutThreshold'] ?? null;
                self::require(is_int($threshold) && $threshold >= 0 && $threshold <= 100000);

                return [
                    'type' => 'rolloutPercentage',
                    'key' => $filter['key'],
                    'partialRolloutAttribute' => $filter['partialRolloutAttribute'],
                    'partialRolloutThreshold' => $threshold,
                ];
            case 'flag':
                self::require(is_string($filter['key'] ?? null) && is_string($filter['variantKey'] ?? null));

                return ['type' => 'flag', 'key' => $filter['key'], 'variantKey' => $filter['variantKey']];
            case 'segment':
                self::require(is_string($filter['key'] ?? null));

                return ['type' => 'segment', 'key' => $filter['key']];
            case 'negation':
                return ['type' => 'negation', 'filter' => self::filter($filter['filter'] ?? null)];
            case 'group':
                self::require(in_array($filter['operator'] ?? null, ['and', 'or'], true));

                return [
                    'type' => 'group',
                    'operator' => $filter['operator'],
                    'filters' => array_map(self::filter(...), self::listOf($filter['filters'] ?? null)),
                ];
            default:
                throw self::invalid();
        }
    }

    /** Copies a variant value, keeping objects as stdClass. */
    private static function wireValue(mixed $value): mixed
    {
        try {
            return Json::copy($value);
        } catch (InvalidArgumentException) {
            throw self::invalid();
        }
    }

    /** @return array<string, mixed> */
    private static function object(mixed $value): array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }

        self::require(is_array($value) && ($value === [] || !array_is_list($value)));

        return $value;
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array
    {
        self::require(is_array($value) && array_is_list($value));

        return $value;
    }

    /** @phpstan-assert true $condition */
    private static function require(bool $condition): void
    {
        if (!$condition) {
            throw self::invalid();
        }
    }

    private static function invalid(): InvalidArgumentException
    {
        // Never include raw response bodies or comparison/context values.
        return new InvalidArgumentException('Invalid protocol-v2 flag collection');
    }
}
