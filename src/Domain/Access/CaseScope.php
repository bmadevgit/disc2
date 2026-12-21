<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\CaseFile\CaseAccess;

final readonly class CaseScope
{
    /** @var list<AccessRole> */
    public array $roles;

    /** @param list<AccessRole> $roles */
    private function __construct(
        public AccessRole $role,
        public string $actorId = '',
        public string $unit = '',
        public string $unitLevel2 = '',
        public string $unitLevel3 = '',
        public string $unitLevel4 = '',
        array $roles = [],
    ) {
        $this->roles = $roles !== [] ? array_values($roles) : [$role];
    }

    /** Backwards-compatible session unserialization for pre-upgrade sessions missing unitLevel3/4 or roles. */
    public function __unserialize(array $data): void
    {
        $role = $data['role'] ?? AccessRole::Anonymous;
        $this->role = $role instanceof AccessRole ? $role : AccessRole::Anonymous;
        $this->actorId = (string)($data['actorId'] ?? '');
        $this->unit = (string)($data['unit'] ?? '');
        $this->unitLevel2 = (string)($data['unitLevel2'] ?? ($data['group'] ?? ''));
        $this->unitLevel3 = (string)($data['unitLevel3'] ?? '');
        $this->unitLevel4 = (string)($data['unitLevel4'] ?? '');
        $rawRoles = $data['roles'] ?? [];
        $roles = [];
        if (is_array($rawRoles)) {
            foreach ($rawRoles as $candidate) {
                if ($candidate instanceof AccessRole && !in_array($candidate, $roles, true)) {
                    $roles[] = $candidate;
                }
            }
        }
        $this->roles = $roles !== [] ? $roles : [$this->role];
    }

    public static function forActor(
        ?string $actorId,
        bool $adminSession = false,
        bool $configuredSuperAdmin = false,
        ?AccessAssignment $assignment = null,
        string $sessionUnit = '',
        string $sessionUnitLevel2 = '',
        string $sessionUnitLevel3 = '',
        string $sessionUnitLevel4 = '',
    ): self {
        if ($actorId === null || $actorId === '') {
            return new self(AccessRole::Anonymous);
        }

        $hasMatchingAssignment = $assignment !== null && $assignment->actorId === $actorId;
        $activeAssignment = $hasMatchingAssignment && $assignment->active ? $assignment : null;

        // UnitLevel1-4 are fetched from the auth session, falling back to stored assignment values for local fixtures.
        $u1 = $sessionUnit !== '' ? $sessionUnit : ($activeAssignment?->unit ?? '');
        $u2 = $sessionUnitLevel2 !== '' ? $sessionUnitLevel2 : ($activeAssignment?->unitLevel2 ?? '');
        $u3 = $sessionUnitLevel3 !== '' ? $sessionUnitLevel3 : ($activeAssignment?->unitLevel3 ?? '');
        $u4 = $sessionUnitLevel4 !== '' ? $sessionUnitLevel4 : ($activeAssignment?->unitLevel4 ?? '');

        if ($configuredSuperAdmin) {
            return new self(AccessRole::Admin, $actorId, $u1, $u2, $u3, $u4, [AccessRole::Admin]);
        }
        if ($hasMatchingAssignment) {
            if ($assignment->active) {
                $roles = $assignment->roles;
                return new self(self::primaryRole($roles), $actorId, $u1, $u2, $u3, $u4, $roles);
            }
            return new self(AccessRole::CaseOwner, $actorId, $u1, $u2, $u3, $u4, [AccessRole::CaseOwner]);
        }
        if ($adminSession) {
            return new self(AccessRole::Admin, $actorId, $u1, $u2, $u3, $u4, [AccessRole::Admin]);
        }

        // Additive baseline: every authenticated user has case_owner permissions.
        return new self(AccessRole::CaseOwner, $actorId, $u1, $u2, $u3, $u4, [AccessRole::CaseOwner]);
    }

    public function hasRole(AccessRole $role): bool
    {
        return $this->role === $role || in_array($role, $this->roles, true);
    }

    /** Additive View Scope matching the SQL WHERE filter in CaseRepository. */
    public function canRead(CaseAccess $case): bool
    {
        if ($this->role === AccessRole::Anonymous || $this->actorId === '') {
            return false;
        }
        if ($this->hasRole(AccessRole::Executive)) {
            return true;
        }
        if ($case->isCreatedBy($this->actorId)) {
            return true;
        }

        if ($this->hasRole(AccessRole::AgencyHead) && $this->unit !== '' && $case->unitLevel1 === $this->unit) {
            return true;
        }

        if ($this->hasRole(AccessRole::DivisionHead)) {
            // Level 2 division_head (ส่วน) filters by unit_level3; Level 1 (สำนักงาน/กอง) filters by unit_level2.
            if ($this->unitLevel3 !== '') {
                $matchesSection = $case->unitLevel3 === $this->unitLevel3
                    && ($this->unit === '' || $case->unitLevel1 === $this->unit)
                    && ($this->unitLevel2 === '' || $case->unitLevel2 === $this->unitLevel2);
                if ($matchesSection) {
                    return true;
                }
            } elseif ($this->unitLevel2 !== '') {
                $matchesDivision = $case->unitLevel2 === $this->unitLevel2
                    && ($this->unit === '' || $case->unitLevel1 === $this->unit);
                if ($matchesDivision) {
                    return true;
                }
            }
        }

        if ($this->hasRole(AccessRole::GroupHead)) {
            // Level 4 group_head (ฝ่าย/กลุ่มงาน) filters by unit_level4; falls back to legacy unit_level3 when unit_level4 is empty.
            if ($this->unitLevel4 !== '') {
                $matchesGroup = $case->unitLevel4 === $this->unitLevel4
                    && ($this->unit === '' || $case->unitLevel1 === $this->unit)
                    && ($this->unitLevel2 === '' || $case->unitLevel2 === $this->unitLevel2)
                    && ($this->unitLevel3 === '' || $case->unitLevel3 === $this->unitLevel3);
                if ($matchesGroup) {
                    return true;
                }
            } elseif ($this->unitLevel3 !== '') {
                $matchesLegacyGroup = $case->unitLevel3 === $this->unitLevel3
                    && ($this->unit === '' || $case->unitLevel1 === $this->unit);
                if ($matchesLegacyGroup) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Edit / Update is allowed ONLY when record.created_by === session.citizen_id. */
    public function canWrite(CaseAccess $case): bool
    {
        if ($this->role === AccessRole::Anonymous || $this->actorId === '') {
            return false;
        }
        return $case->isCreatedBy($this->actorId);
    }

    /** Create is allowed for ALL authenticated users regardless of role. */
    public function canCreate(): bool
    {
        return $this->role !== AccessRole::Anonymous && $this->actorId !== '';
    }

    /** Administrative access for roles.php and system configuration. */
    public function canAdminister(): bool
    {
        return $this->hasRole(AccessRole::Admin);
    }

    public function canViewDashboard(): bool
    {
        foreach ([
            AccessRole::Admin,
            AccessRole::Executive,
            AccessRole::AgencyHead,
            AccessRole::DivisionHead,
            AccessRole::GroupHead,
        ] as $role) {
            if ($this->hasRole($role)) {
                return true;
            }
        }
        return false;
    }

    public function canViewDashboardUnit(string $unit): bool
    {
        if ($this->hasRole(AccessRole::Admin) || $this->hasRole(AccessRole::Executive)) {
            return true;
        }
        if ($this->hasRole(AccessRole::AgencyHead) && $this->unit !== '' && $this->unit === $unit) {
            return true;
        }
        if ($this->hasRole(AccessRole::DivisionHead) && ($this->unitLevel2 !== '' || $this->unitLevel3 !== '')) {
            return true;
        }
        if ($this->hasRole(AccessRole::GroupHead) && ($this->unitLevel4 !== '' || $this->unitLevel3 !== '')) {
            return true;
        }
        return false;
    }

    /** @param list<AccessRole> $roles */
    private static function primaryRole(array $roles): AccessRole
    {
        foreach ([
            AccessRole::Admin,
            AccessRole::Executive,
            AccessRole::AgencyHead,
            AccessRole::DivisionHead,
            AccessRole::GroupHead,
            AccessRole::CaseOwner,
        ] as $priority) {
            if (in_array($priority, $roles, true)) {
                return $priority;
            }
        }
        return AccessRole::CaseOwner;
    }
}
