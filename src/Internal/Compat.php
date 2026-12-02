<?php

declare(strict_types=1);

namespace Reflag\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use stdClass;

/**
 * Protocol conversions that must match the reference evaluator rather than incidental PHP
 * behavior: context flattening, cohort hashing, Number() parsing and ISO date parsing.
 *
 * @internal
 */
final class Compat
{
    private const JS_SPACE = '[\\x{0009}-\\x{000D}\\x{0020}\\x{00A0}\\x{1680}\\x{2000}-\\x{200A}\\x{2028}\\x{2029}\\x{202F}\\x{205F}\\x{3000}\\x{FEFF}]';

    /**
     * Flattens a normalized context into dotted paths. Lists become lists of strings; composite
     * list elements are JSON-encoded; empty objects become "".
     *
     * @return array<string, string|list<string>>
     */
    public static function flattenContext(array $context): array
    {
        $result = [];
        foreach ($context as $key => $value) {
            self::visit($value, (string) $key, $result);
        }

        return $result;
    }

    /** @param array<string, string|list<string>> $result */
    private static function visit(mixed $value, string $path, array &$result): void
    {
        if (is_array($value) && array_is_list($value)) {
            $result[$path] = array_map(
                static fn (mixed $item): string => is_array($item) || $item instanceof stdClass
                    ? Json::stringify($item)
                    : Json::scalarString($item),
                $value,
            );

            return;
        }

        $entries = $value instanceof stdClass ? get_object_vars($value) : $value;
        if (is_array($entries)) {
            if ($entries === []) {
                $result[$path] = '';

                return;
            }

            foreach ($entries as $key => $item) {
                self::visit($item, $path === '' ? (string) $key : $path . '.' . $key, $result);
            }

            return;
        }

        $result[$path] = Json::scalarString($value);
    }

    /**
     * String.prototype.toLowerCase(). PHP 8.3+ applies the Unicode Final_Sigma rule itself;
     * on 8.2 a capital sigma that ends a word becomes ς first, so "ΣΑΣ" lowercases to "σας".
     */
    public static function lower(string $value): string
    {
        if (PHP_VERSION_ID < 80300 && str_contains($value, 'Σ')) {
            $value = preg_replace('/(?<=\p{L})Σ(?!\p{L})/u', 'ς', $value) ?? $value;
        }

        return mb_strtolower($value, 'UTF-8');
    }

    /** The SHA-256 cohort hash, with an inclusive range of 0..100000. */
    public static function hashInt(string $input): int
    {
        $bytes = substr(hash('sha256', $input, true), 0, 4);
        $value = unpack('V', $bytes)[1] & 0xFFFFF;

        return (int) floor(($value / 0xFFFFF) * 100000);
    }

    /** ECMAScript Number(string): whitespace-trimmed, empty is zero, NaN when invalid. */
    public static function parseNumber(?string $value): float
    {
        if ($value === null) {
            return NAN;
        }

        // ECMAScript StrWhiteSpaceChar: WhiteSpace (including every Zs space) and LineTerminator.
        $text = preg_replace('/^' . self::JS_SPACE . '+|' . self::JS_SPACE . '+$/u', '', $value);
        if ($text === null) {
            return NAN; // Not valid UTF-8, so not a string JavaScript could hold.
        }
        if ($text === '') {
            return 0.0;
        }

        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $text)) {
            return (float) hexdec(substr($text, 2));
        }

        if (preg_match('/^0[bB][01]+$/', $text)) {
            return (float) bindec(substr($text, 2));
        }

        if (preg_match('/^0[oO][0-7]+$/', $text)) {
            return (float) octdec(substr($text, 2));
        }

        if (!preg_match('/^[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?$/', $text)) {
            return NAN;
        }

        return (float) $text;
    }

    /**
     * Deterministic ISO-8601 subset in UTC. Locale-dependent and bare-numeric date forms are
     * deliberately unsupported.
     */
    public static function parseDate(?string $value): ?DateTimeImmutable
    {
        if ($value === null || !preg_match('/^[0-9]{4}(?:-|$)/', $value)) {
            return null;
        }

        if (strlen($value) === 4) {
            $value .= '-01-01';
        } elseif (strlen($value) === 7) {
            $value .= '-01';
        }

        $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,](\d{1,9}))?)?)?(Z|[+-]\d{2}:?\d{2})?$/i';
        if (!preg_match($pattern, $value, $m)) {
            return null;
        }

        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $hour = (int) ($m[4] ?? 0);
        $minute = (int) ($m[5] ?? 0);
        $second = (int) ($m[6] ?? 0);
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $fraction = substr(str_pad($m[7] ?? '', 6, '0'), 0, 6);
        $zone = $m[8] ?? '';
        if ($zone === '' || strtoupper($zone) === 'Z') {
            $zone = '+00:00';
        } elseif (strlen($zone) === 5) {
            $zone = substr($zone, 0, 3) . ':' . substr($zone, 3);
        }

        try {
            $date = new DateTimeImmutable(
                sprintf('%04d-%02d-%02dT%02d:%02d:%02d.%s%s', $year, $month, $day, $hour, $minute, $second, $fraction, $zone),
            );
        } catch (Exception) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * JavaScript Date.setDate(getDate() - days): the day offset is truncated toward zero and the
     * time of day is kept.
     */
    public static function daysAgo(DateTimeImmutable $now, float $days): ?DateTimeImmutable
    {
        if (!is_finite($days)) {
            return null;
        }

        $day = (int) $now->format('j') - $days;
        $day = $day < 0 ? ceil($day) : floor($day);
        if (abs($day) > 100000000) {
            return null;
        }

        $offset = (int) $day - 1;
        $first = $now->setDate((int) $now->format('Y'), (int) $now->format('n'), 1);

        return $first->modify(sprintf('%+d days', $offset));
    }
}
