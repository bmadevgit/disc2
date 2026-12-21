<?php

declare(strict_types=1);

namespace App\Domain\Access;

use InvalidArgumentException;

final readonly class AccessAssignment
{
    public function __construct(
        public string $actorId,
        public AccessRole $role,
        public string $unit = '',
        public string $unitLevel2 = '',
        public bool $active = true,
        public string $unitLevel3 = '',
    ) {
        if (!in_array($role, [
            AccessRole::Admin,
            AccessRole::Executive,
            AccessRole::AgencyHead,
            AccessRole::DivisionHead,
            AccessRole::GroupHead,
            AccessRole::CaseOwner,
        ], true)) {
            throw new InvalidArgumentException('Unsupported assignment role.');
        }
    }
}
