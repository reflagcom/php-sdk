<?php

declare(strict_types=1);

namespace Reflag\Internal;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;

/**
 * Explicit JSON/ECMAScript compatibility helpers.
 *
 * Wire JSON is decoded with objects as {@see stdClass} so that `{}` and `[]` stay distinct
 * internally. Values handed back to callers are converted to native PHP arrays.
 *
 * @internal
 */
final class Json
{
    public const MAX_SAFE_INTEGER = 9007199254740991;

    private const MAX_DEPTH = 64;

    public const ENCODE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** Decodes wire JSON, keeping objects as stdClass. */
    public static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /**
     * Copies a map of JSON values (see {@see copy()}), rejecting lists.
     *
     * @throws InvalidArgumentException With $error, when the value is a non-empty list.
     */
    public static function copyMap(mixed $value, string $error): array
    {
        $copied = self::copy($value);
        if (!is_array($copied) || ($copied !== [] && array_is_list($copied))) {
            throw new InvalidArgumentException($error);
        }

        return $copied;
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::ENCODE_FLAGS);
    }

    /** Encodes JSON for embedding in HTML (script tags and attributes). */
    public static function encodeForHtml(mixed $value): string
    {
        return json_encode($value, self::ENCODE_FLAGS | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** Converts decoded wire JSON (stdClass objects) to native PHP arrays. */
    public static function toNative(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::toNative($item);
            }
        }

        return $value;
    }

    /**
     * Validates and copies a caller-supplied JSON-compatible value.
     *
     * Accepts null, booleans, integers, finite floats, valid UTF-8 strings, arrays, stdClass and
     * JsonSerializable. Lists stay lists; maps get string keys. Throws for anything else.
     */
    public static function copy(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('JSON nesting exceeds 64 levels');
        }

        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException('JSON numbers must be finite');
            }

            return $value;
        }

        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException('JSON strings must be valid UTF-8');
            }

            return $value;
        }

        if ($value instanceof JsonSerializable) {
            return self::copy($value->jsonSerialize(), $depth + 1);
        }

        if ($value instanceof stdClass) {
            $object = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $object->{(string) $key} = self::copy($item, $depth + 1);
            }

            return $object;
        }

        if (is_array($value)) {
            $result = [];
            if (array_is_list($value)) {
                foreach ($value as $item) {
                    $result[] = self::copy($item, $depth + 1);
                }

                return $result;
            }

            foreach ($value as $key => $item) {
                $result[(string) $key] = self::copy($item, $depth + 1);
            }

            return $result;
        }

        throw new InvalidArgumentException(sprintf('Expected a JSON-compatible value, got %s', get_debug_type($value)));
    }

    /**
     * The JSON category of a value: boolean, number, string, list, object, null — or "empty"
     * for an empty PHP array, which can stand for either a list or an object.
     */
    public static function category(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            $value instanceof stdClass => 'object',
            is_array($value) && $value === [] => 'empty',
            is_array($value) && array_is_list($value) => 'list',
            is_array($value) => 'object',
            default => 'unknown',
        };
    }

    /** Whether a value of category $actual satisfies a default of category $expected. */
    public static function categoryMatches(string $expected, string $actual): bool
    {
        if ($expected === $actual) {
            return true;
        }

        if ($expected === 'empty') {
            return $actual === 'list' || $actual === 'object';
        }

        if ($actual === 'empty') {
            return $expected === 'list' || $expected === 'object';
        }

        return false;
    }

    /** ECMAScript String(number), including notation boundaries and negative zero. */
    public static function numberString(int|float $value): string
    {
        if ($value == 0) {
            return '0';
        }

        if (is_int($value)) {
            if (abs($value) <= self::MAX_SAFE_INTEGER) {
                return (string) $value;
            }

            $value = (float) $value;
        }

        if (is_nan($value)) {
            return 'NaN';
        }

        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }

        // Shortest round-trip digits, as ECMAScript uses.
        $repr = strtolower(var_export($value, true));
        $negative = str_starts_with($repr, '-');
        $repr = ltrim($repr, '-');
        $exponent = 0;
        if (str_contains($repr, 'e')) {
            [$repr, $exp] = explode('e', $repr);
            $exponent = (int) $exp;
        }

        [$integer, $fraction] = str_contains($repr, '.') ? explode('.', $repr) : [$repr, ''];
        $digits = ltrim($integer . $fraction, '0');
        // Position of the decimal point relative to the start of $digits.
        $leadingZeros = strlen($integer . $fraction) - strlen(ltrim($integer . $fraction, '0'));
        $point = strlen($integer) - $leadingZeros + $exponent;
        $digits = rtrim($digits, '0');
        if ($digits === '') {
            return '0';
        }

        $k = strlen($digits);
        $n = $point;
        if ($k <= $n && $n <= 21) {
            $result = $digits . str_repeat('0', $n - $k);
        } elseif (0 < $n && $n <= 21) {
            $result = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif (-6 < $n && $n <= 0) {
            $result = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $mantissa = $k === 1 ? $digits : $digits[0] . '.' . substr($digits, 1);
            $result = $mantissa . 'e' . ($e >= 0 ? '+' : '-') . abs($e);
        }

        return ($negative ? '-' : '') . $result;
    }

    /** ECMAScript String(value) for flattened scalar context values. */
    public static function scalarString(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            $value === true => 'true',
            $value === false => 'false',
            is_int($value), is_float($value) => self::numberString($value),
            default => (string) $value,
        };
    }

    /**
     * JSON.stringify-compatible serialization. With $canonical, object keys are sorted, giving a
     * stable identity that ignores key order but keeps list order and JSON types.
     */
    public static function stringify(mixed $value, bool $canonical = false): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return is_float($value) && !is_finite($value) ? 'null' : self::numberString($value);
        }

        if (is_string($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        if ($value instanceof JsonSerializable) {
            return self::stringify($value->jsonSerialize(), $canonical);
        }

        $isObject = $value instanceof stdClass || (is_array($value) && $value !== [] && !array_is_list($value));
        if (is_array($value) && !$isObject) {
            return '[' . implode(',', array_map(static fn ($item) => self::stringify($item, $canonical), $value)) . ']';
        }

        $entries = $value instanceof stdClass ? get_object_vars($value) : (array) $value;
        $keys = array_map('strval', array_keys($entries));
        if ($canonical) {
            sort($keys, SORT_STRING);
        } else {
            // ECMAScript enumerates array-index keys first, in ascending order.
            $numeric = array_values(array_filter($keys, static fn ($key) => preg_match('/^(0|[1-9][0-9]*)$/', $key) === 1 && (float) $key < 4294967295));
            usort($numeric, static fn ($a, $b) => (int) $a <=> (int) $b);
            $keys = [...$numeric, ...array_values(array_diff($keys, $numeric))];
        }

        $parts = [];
        foreach ($keys as $key) {
            $parts[] = self::stringify($key) . ':' . self::stringify($entries[$key], $canonical);
        }

        return '{' . implode(',', $parts) . '}';
    }

    /** SHA-256 of the canonical serialization. */
    public static function canonicalHash(mixed $value): string
    {
        return hash('sha256', self::stringify($value, true));
    }
}
