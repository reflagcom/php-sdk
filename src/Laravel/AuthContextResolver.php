<?php

declare(strict_types=1);

namespace Reflag\Laravel;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Reflag\Contracts\ContextResolver;
use Reflag\Contracts\ProvidesReflagContext;
use Reflag\ReflagContext;

/**
 * Resolves the context from the authenticated user.
 *
 * Models implementing {@see ProvidesReflagContext} decide their own context. Other users map
 * to `id`, `name` and `email`; other companies to `id` and `name`. Configure `company` (an
 * attribute or relation name such as `currentTeam`, or a closure receiving the user) to add
 * the user's company automatically.
 */
class AuthContextResolver implements ContextResolver
{
    /** @param string|Closure(object): (object|array|null)|null $company */
    public function __construct(
        private readonly ?string $guard = null,
        private readonly string|Closure|null $company = null,
    ) {
    }

    public function current(): ReflagContext
    {
        $container = Container::getInstance();
        if (!$container->bound('auth')) {
            return new ReflagContext();
        }

        $user = $container->make('auth')->guard($this->guard)->user();

        return $user === null ? new ReflagContext() : $this->resolve($user, 'user');
    }

    public function resolve(object $subject, string $role): ReflagContext
    {
        if ($subject instanceof ProvidesReflagContext) {
            return ReflagContext::from($subject);
        }

        if ($role === 'company') {
            return new ReflagContext(company: $this->entity($subject, ['name']));
        }

        $context = new ReflagContext(user: $this->entity($subject, ['name', 'email']));
        $company = $this->companyOf($subject);
        if ($company === null) {
            return $context;
        }

        if (is_array($company)) {
            return $context->withCompany($company);
        }

        $resolved = $this->resolve($company, 'company');

        return $context->withCompany($resolved->company);
    }

    /** @return array<string, mixed> */
    protected function entity(object $subject, array $fields): array
    {
        $id = match (true) {
            $subject instanceof Authenticatable => $subject->getAuthIdentifier(),
            $subject instanceof Model => $subject->getKey(),
            default => $subject->id ?? null,
        };

        $entity = ['id' => $id];
        foreach ($fields as $field) {
            $value = $subject instanceof Model ? $subject->getAttribute($field) : ($subject->{$field} ?? null);
            if (is_string($value) && $value !== '') {
                $entity[$field] = $value;
            }
        }

        return $entity;
    }

    protected function companyOf(object $user): object|array|null
    {
        if ($this->company === null) {
            return null;
        }

        if ($this->company instanceof Closure) {
            return ($this->company)($user);
        }

        $company = $user instanceof Model ? $user->getAttribute($this->company) : ($user->{$this->company} ?? null);

        return is_object($company) || is_array($company) ? $company : null;
    }
}
