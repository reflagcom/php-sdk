<?php

declare(strict_types=1);

namespace Reflag\Contracts;

use Reflag\ReflagContext;

/** Supplies the context used when a read does not pass one, and converts domain objects. */
interface ContextResolver
{
    /** The context for the current request or job, for example from the authenticated user. */
    public function current(): ReflagContext;

    /**
     * Converts a domain object (a user, team or company model) into a context.
     *
     * @param 'user'|'company' $role The part of the context the object fills, when it does not
     *                               implement {@see ProvidesReflagContext}.
     */
    public function resolve(object $subject, string $role): ReflagContext;
}
