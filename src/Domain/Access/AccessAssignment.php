<?php

declare(strict_types=1);

namespace App\Domain\Access;

use InvalidArgumentException;

final readonly class AccessAssignment
{
    /** @var list<AccessRole> */
    public array $roles;

    /** @param list<AccessRole> $roles */
    public function __construct(
        public string $actorId,
        public AccessRole $role,
        public string $unit = '',
        public string $unitLevel2 = '',
        public bool $active = true,
        public string $unitLevel3 = '',
        public string $unitLevel4 = '',
        array $roles = [],
    ) {
        $supported = [
            AccessRole::Admin,
            AccessRole::Executive,
            AccessRole::AgencyHead,
            AccessRole::DivisionHead,
            AccessRole::GroupHead,
            AccessRole::CaseOwner,
        ];
        if (!in_array($role, $supported, true)) {
            throw new InvalidArgumentException('Unsupported assignment role.');
        }

        $unique = [];
        foreach ([$role, ...$roles] as $candidate) {
            if (!$candidate instanceof AccessRole || !in_array($candidate, $supported, true)) {
                throw new InvalidArgumentException('Unsupported assignment role.');
            }
            if (!in_array($candidate, $unique, true)) {
                $unique[] = $candidate;
            }
        }
        $this->roles = $unique;
    }
}
