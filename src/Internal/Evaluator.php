<?php

declare(strict_types=1);

namespace Reflag\Internal;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Protocol-v2 collection evaluator.
 *
 * Construct once per accepted collection. Evaluation resolves flag and segment references
 * recursively, memoizing dependency results only within a single evaluation call.
 *
 * Flag and filter definitions are native arrays; variant values keep their decoded wire form
 * (objects as stdClass) so `{}` and `[]` stay distinct.
 *
 * @internal
 */
final class Evaluator
{
    private const INVALID = 'invalid';

    private const MAX_REFERENCE_DEPTH = 64;

    private const MAX_COMBINED_DEPTH = 128;

    /** @var array<string, array> */
    private array $flags = [];

    /** @var array<string, array> */
    private array $segments = [];

    /**
     * @param list<array> $flags
     * @param list<array> $segments
     */
    public function __construct(array $flags, array $segments)
    {
        foreach ($flags as $flag) {
            if (isset($this->flags[$flag['key']])) {
                throw new InvalidArgumentException('Duplicate flag key');
            }

            foreach ($flag['rules'] as $index => $rule) {
                $flag['rules'][$index]['filter'] = self::prepareFilter($rule['filter']);
                if (($rule['result']['type'] ?? null) === 'percentageDistribution') {
                    $flag['rules'][$index]['result'] = self::prepareDistribution($rule['id'], $rule['result']);
                }
            }

            $this->flags[$flag['key']] = $flag;
        }

        foreach ($segments as $segment) {
            if (isset($this->segments[$segment['key']])) {
                throw new InvalidArgumentException('Duplicate segment key');
            }

            $this->segments[$segment['key']] = self::prepareFilter($segment['filter']);
        }

        $this->validateReferences();
    }

    public function hasFlag(string $key): bool
    {
        return isset($this->flags[$key]);
    }

    /** @return list<string> */
    public function flagKeys(): array
    {
        return array_map('strval', array_keys($this->flags));
    }

    public function isSecret(string $key): bool
    {
        return ($this->flags[$key]['secret'] ?? true) !== false;
    }

    /**
     * Evaluates every flag against one normalized context.
     *
     * @return array<string, array>
     */
    public function evaluateAll(array $context, ?DateTimeImmutable $now = null): array
    {
        $state = new EvaluationState(Compat::flattenContext($context), $now ?? self::now());
        $results = [];
        foreach ($this->flags as $key => $_) {
            $results[(string) $key] = $this->flag((string) $key, $state);
        }

        return $results;
    }

    /** Evaluates one flag and its dependencies, but not unrelated flags. */
    public function evaluateFlag(array $context, string $key, ?DateTimeImmutable $now = null): array
    {
        if (!isset($this->flags[$key])) {
            throw new InvalidArgumentException('Unknown flag');
        }

        return $this->flag($key, new EvaluationState(Compat::flattenContext($context), $now ?? self::now()));
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function flag(string $key, EvaluationState $state): array
    {
        if (isset($state->flags[$key])) {
            return $state->flags[$key];
        }

        $flag = $this->flags[$key];
        $errors = [];
        $ruleResults = [];
        $result = [
            'flagKey' => $key,
            'resolved' => false,
            'sourceVersionId' => $flag['sourceVersionId'],
        ];

        foreach ($flag['rules'] as $rule) {
            $ruleErrors = [];
            $matched = $this->predicate($rule['filter'], $state, $ruleErrors, $errors);
            foreach ($ruleErrors as $id => $error) {
                $errors[$id] = $error;
            }

            $ruleResult = ['ruleId' => $rule['id'], 'matched' => $matched && $ruleErrors === []];
            if (!$ruleResult['matched']) {
                $ruleResults[] = $ruleResult;
                continue;
            }

            $destination = $rule['result'];
            if ($destination['type'] === 'percentageDistribution') {
                if (isset($destination['error'])) {
                    $ruleResults[] = $ruleResult;
                    self::invalidDefinition($errors, $destination['error']);
                    break;
                }

                $field = $destination['attribute'];
                if (!array_key_exists($field, $state->context)) {
                    $ruleResults[] = $ruleResult;
                    self::missingField($errors, $field);
                    continue;
                }

                $value = $state->context[$field];
                if (is_array($value)) {
                    $ruleResults[] = $ruleResult;
                    self::unsupportedArray($errors, $field, 'percentageDistribution');
                    continue;
                }

                // Preserve every bucket except the inclusive endpoint; 0% stays empty.
                $bucket = min(Compat::hashInt($destination['key'] . '.' . $value), 99999);
                $allocations = $destination['allocations'];
                $index = 0;
                while ($index < count($allocations) - 1 && $bucket >= $allocations[$index]['upperBound']) {
                    $index++;
                }

                $ruleResult['allocationIndex'] = $index;
                $destination = $allocations[$index]['destination'];
            }

            $ruleResult['destination'] = $destination['type'] === 'nextRule'
                ? ['type' => 'nextRule']
                : ['type' => 'variant', 'variantKey' => $destination['variantKey']];
            $ruleResults[] = $ruleResult;
            if ($destination['type'] === 'nextRule') {
                continue;
            }

            $variant = $destination['variantKey'];
            if (!array_key_exists($variant, $flag['variants'])) {
                self::invalidDefinition($errors, sprintf('Unknown variant %s in rule %s', $variant, $rule['id']));
                break;
            }

            $result['resolved'] = true;
            $result['value'] = $flag['variants'][$variant];
            $result['variantKey'] = $variant;
            $result['matchedRuleId'] = $rule['id'];
            if (isset($ruleResult['allocationIndex'])) {
                $result['allocationIndex'] = $ruleResult['allocationIndex'];
            }

            break;
        }

        if (!$result['resolved'] && !isset($errors[self::INVALID])) {
            self::invalidDefinition($errors, 'No rule selected a variant; a catch-all default is required');
        }

        $result['ruleResults'] = $ruleResults;
        $result['errors'] = array_values($errors);

        return $state->flags[$key] = $result;
    }

    /**
     * @param array<string, array> $errors      Errors that make this predicate uncertain.
     * @param array<string, array> $diagnostics Diagnostics reported on the flag result.
     */
    private function predicate(array $filter, EvaluationState $state, array &$errors, array &$diagnostics): bool
    {
        switch ($filter['type']) {
            case 'constant':
                return $filter['value'] === true;

            case 'context':
                $field = $filter['field'];
                if (!array_key_exists($field, $state->context)) {
                    if ($filter['operator'] !== 'SET' && $filter['operator'] !== 'NOT_SET') {
                        self::missingField($errors, $field);

                        return false;
                    }

                    return self::compare('', $filter, $state->now, $errors);
                }

                return self::compare($state->context[$field], $filter, $state->now, $errors);

            case 'rolloutPercentage':
                $field = $filter['partialRolloutAttribute'];
                if (!array_key_exists($field, $state->context)) {
                    self::missingField($errors, $field);

                    return false;
                }

                $value = $state->context[$field];
                if (is_array($value)) {
                    self::unsupportedArray($errors, $field, 'rolloutPercentage');

                    return false;
                }

                return Compat::hashInt($filter['key'] . '.' . $value) < $filter['partialRolloutThreshold'];

            case 'flag':
                $result = $this->flag($filter['key'], $state);
                $matched = $result['resolved'] && ($result['variantKey'] ?? null) === $filter['variantKey'];
                // A valid selection wins over diagnostics in independent sibling rules.
                // An uncertain nonmatch must not become a grant through negation.
                if ($matched) {
                    self::propagate($result['errors'], 'flag', $filter['key'], $diagnostics);
                } else {
                    self::propagate($result['errors'], 'flag', $filter['key'], $diagnostics, $errors);
                }

                return $matched;

            case 'segment':
                $key = $filter['key'];
                if (!isset($state->segments[$key])) {
                    $segmentErrors = [];
                    $segmentDiagnostics = [];
                    $matched = $this->predicate($this->segments[$key], $state, $segmentErrors, $segmentDiagnostics);
                    $state->segments[$key] = [$matched, array_values($segmentErrors), array_values($segmentDiagnostics)];
                }

                [$matched, $segmentErrors, $segmentDiagnostics] = $state->segments[$key];
                // Every reference propagates diagnostics, even when the predicate was cached.
                self::propagate($segmentDiagnostics, 'segment', $key, $diagnostics);
                // Segments are predicates, not sets of independent enable rules.
                self::propagate($segmentErrors, 'segment', $key, $diagnostics, $errors);

                return $matched && $segmentErrors === [];

            case 'group':
                $isAnd = $filter['operator'] === 'and';
                foreach ($filter['filters'] as $child) {
                    $matched = $this->predicate($child, $state, $errors, $diagnostics);
                    if ($isAnd && !$matched) {
                        return false;
                    }

                    if (!$isAnd && $matched) {
                        return true;
                    }
                }

                return $isAnd;

            case 'negation':
                return !$this->predicate($filter['filter'], $state, $errors, $diagnostics);

            default:
                self::invalidDefinition($errors, 'Unsupported filter type');

                return false;
        }
    }

    /**
     * @param string|list<string>  $value
     * @param array<string, array> $errors
     */
    private static function compare(string|array $value, array $filter, DateTimeImmutable $now, array &$errors): bool
    {
        $operator = $filter['operator'];
        $field = $filter['field'];
        $target = $filter['values'][0] ?? null;

        if ($operator === 'ANY_OF' || $operator === 'NOT_ANY_OF') {
            $matched = false;
            foreach (is_array($value) ? $value : [$value] as $candidate) {
                if (isset($filter['valueSet'][$candidate])) {
                    $matched = true;
                    break;
                }
            }

            return $operator === 'ANY_OF' ? $matched : !$matched;
        }

        if (is_array($value)) {
            switch ($operator) {
                case 'IS':
                    return $target !== null && count($value) === 1 && $value[0] === $target;
                case 'IS_NOT':
                    return $target !== null && !(count($value) === 1 && $value[0] === $target);
                case 'CONTAINS':
                    return $target !== null && in_array($target, $value, true);
                case 'NOT_CONTAINS':
                    return $target !== null && !in_array($target, $value, true);
                case 'SET':
                    return $value !== [];
                case 'NOT_SET':
                    return $value === [];
                default:
                    self::unsupportedArray($errors, $field, $operator);

                    return false;
            }
        }

        switch ($operator) {
            case 'CONTAINS':
                return $target !== null && str_contains(mb_strtolower($value), mb_strtolower($target));
            case 'NOT_CONTAINS':
                return $target !== null && !str_contains(mb_strtolower($value), mb_strtolower($target));
            case 'GT':
            case 'LT':
                $left = Compat::parseNumber($value);
                $right = Compat::parseNumber($target);
                if (!is_finite($left) || !is_finite($right)) {
                    return self::invalidComparison($errors, $field, $operator);
                }

                return $operator === 'GT' ? $left > $right : $left < $right;
            case 'AFTER':
            case 'BEFORE':
            case 'DATE_AFTER':
            case 'DATE_BEFORE':
                $left = Compat::parseDate($value);
                $right = ($operator === 'AFTER' || $operator === 'BEFORE')
                    ? Compat::daysAgo($now, Compat::parseNumber($target))
                    : Compat::parseDate($target);
                if ($left === null || $right === null) {
                    return self::invalidComparison($errors, $field, $operator);
                }

                return match ($operator) {
                    'AFTER' => $left > $right,
                    'BEFORE' => $left < $right,
                    'DATE_AFTER' => $left >= $right,
                    default => $left <= $right,
                };
            case 'SET':
                return $value !== '';
            case 'NOT_SET':
                return $value === '';
            case 'IS':
                return $value === $target;
            case 'IS_NOT':
                return $value !== $target;
            case 'IS_TRUE':
                return $value === 'true';
            case 'IS_FALSE':
                return $value === 'false';
            default:
                return self::invalidComparison($errors, $field, $operator);
        }
    }

    /**
     * @param list<array>               $values
     * @param array<string, array>      $diagnostics
     * @param array<string, array>|null $errors
     *
     * @param-out array<string, array>      $diagnostics
     * @param-out ($errors is null ? null : array<string, array>) $errors
     */
    private static function propagate(array $values, string $type, string $key, array &$diagnostics, ?array &$errors = null): void
    {
        foreach ($values as $error) {
            $diagnostic = isset($error['source']) ? $error : $error + ['source' => ['type' => $type, 'key' => $key]];
            $identity = implode("\0", [
                'propagated',
                $diagnostic['code'],
                $diagnostic['field'] ?? '',
                $diagnostic['operator'] ?? '',
                $diagnostic['message'],
                $diagnostic['source']['type'],
                $diagnostic['source']['key'],
            ]);
            $diagnostics[$identity] = $diagnostic;
            if ($errors !== null) {
                $errors[$identity] = $diagnostic;
            }
        }
    }

    /** @param array<string, array> $errors */
    private static function missingField(array &$errors, string $field): void
    {
        $errors['missing:' . $field] = [
            'code' => 'MISSING_CONTEXT_FIELD',
            'field' => $field,
            'message' => sprintf('Context field "%s" is required to evaluate targeting rules.', $field),
        ];
    }

    /** @param array<string, array> $errors */
    private static function unsupportedArray(array &$errors, string $field, string $operator): void
    {
        $errors['array:' . $field . ':' . $operator] = [
            'code' => 'UNSUPPORTED_ARRAY_OPERATOR',
            'field' => $field,
            'operator' => $operator,
            'message' => sprintf('Operator %s does not support array-valued context field "%s".', $operator, $field),
        ];
    }

    /** @param array<string, array> $errors */
    private static function invalidComparison(array &$errors, string $field, string $operator): bool
    {
        // Never embed context or comparison values; they may be sensitive.
        $errors['comparison:' . $field . ':' . $operator] = [
            'code' => 'INVALID_COMPARISON',
            'field' => $field,
            'operator' => $operator,
            'message' => sprintf('Operator %s requires valid comparison values for context field "%s".', $operator, $field),
        ];

        return false;
    }

    /** @param array<string, array> $errors */
    private static function invalidDefinition(array &$errors, string $message): void
    {
        $errors[self::INVALID] = ['code' => 'INVALID_FLAG_DEFINITION', 'message' => $message];
    }

    private static function prepareFilter(array $filter): array
    {
        switch ($filter['type'] ?? null) {
            case 'group':
                $filter['filters'] = array_map(self::prepareFilter(...), $filter['filters']);
                break;
            case 'negation':
                $filter['filter'] = self::prepareFilter($filter['filter']);
                break;
            case 'context':
                $filter['values'] ??= [];
                if ($filter['operator'] === 'ANY_OF' || $filter['operator'] === 'NOT_ANY_OF') {
                    $filter['valueSet'] = array_fill_keys($filter['values'], true);
                }

                break;
        }

        return $filter;
    }

    private static function prepareDistribution(string $ruleId, array $result): array
    {
        $total = 0;
        $valid = $result['allocations'] !== [];
        foreach ($result['allocations'] as $index => $allocation) {
            $percentage = $allocation['percentage'];
            $units = (int) floor($percentage * 1000 + 0.5);
            $valid = $valid && $percentage >= 0 && $percentage <= 100 && abs($percentage * 1000 - $units) <= 1e-8;
            $total += $units;
            $result['allocations'][$index]['upperBound'] = $total;
        }

        if (!$valid || $total !== 100000) {
            $result['error'] = sprintf('Invalid percentage allocations in rule %s', $ruleId);
        }

        return $result;
    }

    /** @var array<string, int> Reference depth per node, during validation. */
    private array $depths = [];

    /** @var array<string, true> Nodes on the current validation path. */
    private array $visiting = [];

    /** Rejects incomplete, cyclic or excessively deep graphs, including unreachable branches. */
    private function validateReferences(): void
    {
        foreach (array_keys($this->flags) as $key) {
            $this->visit('flag', (string) $key);
        }

        foreach (array_keys($this->segments) as $key) {
            $this->visit('segment', (string) $key);
        }

        $this->depths = [];
        $this->visiting = [];
    }

    private function visit(string $type, string $key): int
    {
        $node = $type . ':' . $key;
        $exists = $type === 'flag' ? isset($this->flags[$key]) : isset($this->segments[$key]);
        if (!$exists) {
            throw new InvalidArgumentException(sprintf('Unknown %s reference', $type));
        }

        if (isset($this->visiting[$node])) {
            throw new InvalidArgumentException('Circular reference');
        }

        if (isset($this->depths[$node])) {
            return $this->depths[$node];
        }

        if (count($this->visiting) >= self::MAX_REFERENCE_DEPTH) {
            throw new InvalidArgumentException('Reference depth exceeds 64 levels');
        }

        $this->visiting[$node] = true;
        if ($type === 'flag') {
            $max = 0;
            foreach ($this->flags[$key]['rules'] as $rule) {
                $max = max($max, $this->visitFilter($rule['filter']));
            }

            $depth = 1 + $max;
        } else {
            $depth = 1 + $this->visitFilter($this->segments[$key]);
        }

        if ($depth > self::MAX_COMBINED_DEPTH) {
            throw new InvalidArgumentException('Combined filter/reference nesting exceeds 128 levels');
        }

        unset($this->visiting[$node]);

        return $this->depths[$node] = $depth;
    }

    private function visitFilter(array $filter): int
    {
        switch ($filter['type']) {
            case 'flag':
                $depth = $this->visit('flag', $filter['key']);
                if (!array_key_exists($filter['variantKey'], $this->flags[$filter['key']]['variants'])) {
                    throw new InvalidArgumentException('Unknown variant in flag reference');
                }

                return 1 + $depth;
            case 'segment':
                return 1 + $this->visit('segment', $filter['key']);
            case 'group':
                $max = 0;
                foreach ($filter['filters'] as $child) {
                    $max = max($max, $this->visitFilter($child));
                }

                return 1 + $max;
            case 'negation':
                return 1 + $this->visitFilter($filter['filter']);
            default:
                return 1;
        }
    }
}
