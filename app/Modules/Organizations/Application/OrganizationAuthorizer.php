<?php

namespace App\Modules\Organizations\Application;

use App\Models\User;
use App\Modules\Organizations\Domain\Enums\OrganizationPermission;
use App\Modules\Organizations\Domain\Models\Organization;
use App\Modules\Organizations\Domain\Models\OrganizationMembership;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

class OrganizationAuthorizer
{
    /** @var array<string, OrganizationMembership|null> */
    private array $membershipCache = [];

    public function __construct(private readonly OrganizationContext $context) {}

    public function authorize(
        User $user,
        Organization $organization,
        OrganizationPermission $permission,
    ): OrganizationMembership {
        if (! $this->isCurrent($organization)) {
            throw new AuthorizationException('The user is not authorized for this organization action.');
        }

        $membership = $this->membershipFor($user, $organization);

        if (! $membership instanceof OrganizationMembership
            || ! $membership->role->allows($permission)) {
            throw new AuthorizationException('The user is not authorized for this organization action.');
        }

        return $membership;
    }

    public function allows(
        User $user,
        Organization $organization,
        OrganizationPermission $permission,
    ): bool {
        if (! $this->isCurrent($organization)) {
            return false;
        }

        $membership = $this->membershipFor($user, $organization);

        return $membership instanceof OrganizationMembership
            && $membership->role->allows($permission);
    }

    private function membershipFor(User $user, Organization $organization): ?OrganizationMembership
    {
        $key = $user->getKey().':'.$organization->getKey();
        if (! array_key_exists($key, $this->membershipCache)) {
            $this->membershipCache[$key] = $user->membershipFor($organization);
        }

        return $this->membershipCache[$key];
    }

    private function isCurrent(Organization $organization): bool
    {
        try {
            return $this->context->id() === $organization->getKey();
        } catch (LogicException) {
            return false;
        }
    }
}
