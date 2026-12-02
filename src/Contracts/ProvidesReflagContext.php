<?php

declare(strict_types=1);

namespace Reflag\Contracts;

use Reflag\ReflagContext;

/**
 * Implement on a user, team or company model to control what Reflag sees.
 *
 * Return either a full context (`['user' => [...], 'company' => [...]]`) or a ReflagContext.
 * Only include attributes you want to target on; bootstrap payloads expose them to the browser.
 */
interface ProvidesReflagContext
{
    /** @return array<string, mixed>|ReflagContext */
    public function toReflagContext(): array|ReflagContext;
}
