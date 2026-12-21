<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

use App\Domain\Access\AccessAssignment;
use App\Domain\Access\AccessRole;

final class AccessAssignmentRepository extends Repository
{
    public function activeFor(string $actorId): ?AccessAssignment
    {
        $row = $this->row(
            "SELECT access_role, unit_level1, unit_level2, COALESCE(unit_level3, '') AS unit_level3, COALESCE(unit_level4, '') AS unit_level4
             FROM uat_access_assignments WHERE bma_personal_id=? AND active=1",
            [$actorId]
        );
        if (!$row) {
            return null;
        }
        $primary = AccessRole::from($row['access_role']);
        return new AccessAssignment(
            $actorId,
            $primary,
            $row['unit_level1'],
            $row['unit_level2'],
            true,
            $row['unit_level3'],
            $row['unit_level4'],
            $this->syncedRolesFor($actorId, $primary),
        );
    }

    public function findAsDomain(string $actorId): ?AccessAssignment
    {
        $row = $this->row(
            "SELECT access_role, unit_level1, unit_level2, COALESCE(unit_level3, '') AS unit_level3, COALESCE(unit_level4, '') AS unit_level4, active
             FROM uat_access_assignments WHERE bma_personal_id=?",
            [$actorId]
        );
        if (!$row) {
            return null;
        }
        $primary = AccessRole::from($row['access_role']);
        return new AccessAssignment(
            $actorId,
            $primary,
            $row['unit_level1'],
            $row['unit_level2'],
            (bool)$row['active'],
            $row['unit_level3'],
            $row['unit_level4'],
            $this->syncedRolesFor($actorId, $primary),
        );
    }

    /** @return list<AccessRole> */
    private function syncedRolesFor(string $actorId, AccessRole $primary): array
    {
        $stored = $this->rolesFor($actorId);
        // Only merge uat_user_roles when it includes the assignment's primary role (guards against raw SQL role updates).
        return in_array($primary, $stored, true) ? $stored : [$primary];
    }

    /** @return list<AccessRole> */
    public function rolesFor(string $actorId): array
    {
        $rows = $this->rows('SELECT access_role FROM uat_user_roles WHERE bma_personal_id=? ORDER BY access_role', [$actorId]);
        $roles = [];
        foreach ($rows as $row) {
            $roles[] = AccessRole::from((string)$row['access_role']);
        }
        return $roles;
    }

    /** @return array<string, list<string>> */
    public function rolesByActor(): array
    {
        $map = [];
        foreach ($this->rows('SELECT bma_personal_id, access_role FROM uat_user_roles ORDER BY bma_personal_id, access_role') as $row) {
            $map[(string)$row['bma_personal_id']][] = (string)$row['access_role'];
        }
        return $map;
    }

    public function all(): array
    {
        return $this->rows('SELECT * FROM uat_access_assignments ORDER BY updated_at DESC');
    }

    public function find(string $actorId): ?array
    {
        return $this->row('SELECT * FROM uat_access_assignments WHERE bma_personal_id=?', [$actorId]);
    }

    public function countActiveAdmins(): int
    {
        return (int)$this->execute(
            "SELECT COUNT(DISTINCT a.bma_personal_id)
             FROM uat_access_assignments a
             WHERE a.active=1 AND (
                 a.access_role='admin'
                 OR EXISTS (
                     SELECT 1 FROM uat_user_roles r
                     WHERE r.bma_personal_id=a.bma_personal_id AND r.access_role='admin'
                 )
             )"
        )->fetchColumn();
    }

    public function save(AccessAssignment $assignment, string $displayName): void
    {
        $this->execute(
            'INSERT INTO uat_access_assignments(bma_personal_id,display_name,access_role,unit_level1,unit_level2,unit_level3,unit_level4,active,updated_at)
             VALUES(?,?,?,?,?,?,?,?,CURRENT_TIMESTAMP)
             ON CONFLICT(bma_personal_id) DO UPDATE SET
                display_name=excluded.display_name,
                access_role=excluded.access_role,
                unit_level1=excluded.unit_level1,
                unit_level2=excluded.unit_level2,
                unit_level3=excluded.unit_level3,
                unit_level4=excluded.unit_level4,
                active=excluded.active,
                updated_at=CURRENT_TIMESTAMP',
            [
                $assignment->actorId,
                $displayName,
                $assignment->role->value,
                $assignment->unit,
                $assignment->unitLevel2,
                $assignment->unitLevel3,
                $assignment->unitLevel4,
                (int)$assignment->active,
            ]
        );
        $this->execute('DELETE FROM uat_user_roles WHERE bma_personal_id=?', [$assignment->actorId]);
        foreach ($assignment->roles as $role) {
            $this->execute(
                'INSERT OR IGNORE INTO uat_user_roles(bma_personal_id,access_role) VALUES(?,?)',
                [$assignment->actorId, $role->value]
            );
        }
    }

    public function delete(string $actorId): bool
    {
        return $this->execute('DELETE FROM uat_access_assignments WHERE bma_personal_id=?', [$actorId])->rowCount() > 0;
    }
}
