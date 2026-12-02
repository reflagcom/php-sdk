<?php

declare(strict_types=1);

namespace Reflag;

use JsonSerializable;
use Reflag\Internal\Json;

/**
 * Protocol-v2 bootstrap data for browser and mobile SDKs (v2 Browser, React, Vue, React Native).
 *
 * Serializes as `{protocolVersion: 2, context, flags, flagStateVersion?}`. Only flags marked as
 * client-visible are included. The context is included in full, so bootstrap with a context
 * that contains only what the browser may see.
 */
final class BootstrappedFlags implements JsonSerializable
{
    public const PROTOCOL_VERSION = 2;

    /**
     * @param array<string, array<string, mixed>> $flags Raw evaluation results keyed by flag.
     */
    public function __construct(
        public readonly ReflagContext $context,
        public readonly array $flags,
        public readonly ?int $flagStateVersion,
    ) {
    }

    /** Native PHP arrays (JSON objects become associative arrays). */
    public function toArray(): array
    {
        return Json::toNative($this->jsonSerialize());
    }

    public function toJson(int $flags = 0): string
    {
        return json_encode($this, $flags | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** JSON safe to place inside an HTML `<script>` element or attribute. */
    public function toHtmlSafeJson(): string
    {
        return Json::encodeForHtml($this);
    }

    public function jsonSerialize(): array
    {
        $payload = [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'context' => (object) $this->context->jsonSerialize(),
            'flags' => (object) $this->flags,
        ];
        if ($this->flagStateVersion !== null) {
            $payload['flagStateVersion'] = $this->flagStateVersion;
        }

        return $payload;
    }
}
