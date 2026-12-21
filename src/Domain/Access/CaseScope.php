<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\CaseFile\CaseAccess;

final readonly class CaseScope
{
    private function __construct(
        public AccessRole $role,
        public string $actorId = '',
        public string $unit = '',
        public string $unitLevel2 = '',
        public string $unitLevel3 = '',
    ) {
    }

    /** Backwards-compatible session unserialization for pre-upgrade sessions with legacy $group property. */
    public function __unserialize(array $data): void
    {
        $role = $data['role'] ?? AccessRole::Anonymous;
        $this->role = $role instanceof AccessRole ? $role : AccessRole::Anonymous;
        $this->actorId = (string)($data['actorId'] ?? '');
        $this->unit = (string)($data['unit'] ?? '');
        $this->unitLevel2 = (string)($data['unitLevel2'] ?? ($data['group'] ?? ''));
        $this->unitLevel3 = (string)($data['unitLevel3'] ?? '');
    }

    public static function forActor(
        ?string $actorId,
        bool $adminSession = false,
        bool $configuredSuperAdmin = false,
        ?AccessAssignment $assignment = null,
        string $sessionUnit = '',
        string $sessionUnitLevel2 = '',
        string $sessionUnitLevel3 = '',
    ): self {
        if ($actorId === null || $actorId === '') {
            return new self(AccessRole::Anonymous);
        }

        $hasMatchingAssignment = $assignment !== null && $assignment->actorId === $actorId;
        $activeAssignment = $hasMatchingAssignment && $assignment->active ? $assignment : null;

        // UnitLevel1-3 are fetched from the auth session, falling back to stored assignment values for local fixtures.
        $u1 = $sessionUnit !== '' ? $sessionUnit : ($activeAssignment?->unit ?? '');
        $u2 = $sessionUnitLevel2 !== '' ? $sessionUnitLevel2 : ($activeAssignment?->unitLevel2 ?? '');
        $u3 = $sessionUnitLevel3 !== '' ? $sessionUnitLevel3 : ($activeAssignment?->unitLevel3 ?? '');

        if ($configuredSuperAdmin) {
            return new self(AccessRole::Admin, $actorId, $u1, $u2, $u3);
        }
        if ($hasMatchingAssignment) {
            $role = $assignment->active ? $assignment->role : AccessRole::CaseOwner;
            return new self($role, $actorId, $u1, $u2, $u3);
        }
        if ($adminSession) {
            return new self(AccessRole::Admin, $actorId, $u1, $u2, $u3);
        }

        // Additive baseline: every authenticated user has case_owner permissions.
        return new self(AccessRole::CaseOwner, $actorId, $u1, $u2, $u3);
    }

    /** Additive View Scope matching the SQL WHERE filter in CaseRepository. */
    public function canRead(CaseAccess $case): bool
    {
        if ($this->role === AccessRole::Anonymous || $this->actorId === '') {
            return false;
        }
        if ($this->role === AccessRole::Executive) {
            return true;
        }
        if ($case->isCreatedBy($this->actorId)) {
            return true;
        }

        return match ($this->role) {
            AccessRole::GroupHead => $this->unitLevel3 !== '' && $case->unitLevel3 === $this->unitLevel3,
            AccessRole::DivisionHead => $this->unitLevel2 !== '' && $case->unitLevel2 === $this->unitLevel2,
            AccessRole::AgencyHead => $this->unit !== '' && $case->unitLevel1 === $this->unit,
            default => false,
        };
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
        return $this->role === AccessRole::Admin;
    }

    public function canViewDashboard(): bool
    {
        return in_array($this->role, [
            AccessRole::Admin,
            AccessRole::Executive,
            AccessRole::AgencyHead,
            AccessRole::DivisionHead,
            AccessRole::GroupHead,
        ], true);
    }

    public function canViewDashboardUnit(string $unit): bool
    {
        return match ($this->role) {
            AccessRole::Admin, AccessRole::Executive => true,
            AccessRole::AgencyHead => $this->unit !== '' && $this->unit === $unit,
            AccessRole::DivisionHead => $this->unitLevel2 !== '',
            AccessRole::GroupHead => $this->unitLevel3 !== '',
            default => false,
        };
    }
}
