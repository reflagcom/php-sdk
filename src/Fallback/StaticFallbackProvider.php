<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use InvalidArgumentException;
use Reflag\Contracts\FlagsFallbackProvider;
use Reflag\Internal\Json;

/**
 * Fixed values used when Reflag is unreachable on a cold start. Values may be Booleans or any
 * JSON value. They do not identify authored variants, so checks report them as unresolved.
 */
final class StaticFallbackProvider implements FlagsFallbackProvider
{
    /** @var array<string, mixed> */
    private readonly array $flags;

    /** @param array<string, mixed> $flags */
    public function __construct(array $flags)
    {
        $copied = Json::copy($flags);
        if ($copied !== [] && array_is_list($copied)) {
            throw new InvalidArgumentException('Static fallback flags must map flag keys to values');
        }

        foreach (array_keys($copied) as $key) {
            if ((string) $key === '') {
                throw new InvalidArgumentException('Static fallback flag keys must be non-empty');
            }
        }

        $this->flags = $copied;
    }

    public function load(string $namespace): array
    {
        $flags = [];
        foreach ($this->flags as $key => $value) {
            $flags[] = [
                'key' => (string) $key,
                'sourceVersionId' => 'static:' . $key,
                'variants' => ['default' => $value],
                'rules' => [[
                    'id' => 'default',
                    'filter' => ['type' => 'constant', 'value' => true],
                    'result' => ['type' => 'variant', 'variantKey' => 'default'],
                ]],
            ];
        }

        return [
            'schemaVersion' => 2,
            'savedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'source' => 'static',
            'flags' => $flags,
            'segments' => [],
        ];
    }

    public function save(string $namespace, array $snapshot): void
    {
    }
}
