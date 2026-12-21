<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Domain\Access\AccessAssignment;
use App\Domain\Access\AccessRole;
use App\Infrastructure\Persistence\Repository\{AccessAssignmentRepository, RoleAuditLogRepository};
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;

final readonly class AssignRole
{
    public function __construct(
        private WriteAccess $access,
        private TransactionManager $transaction,
        private AccessAssignmentRepository $assignments,
        private CaseAudit $audit,
        private RoleAuditLogRepository $roleAuditLogs,
    ) {
    }

    public function run(User $user, array $fields, string $requestedAction = ''): void
    {
        $role = AccessRole::from($fields['access_role']);
        $active = (bool)$fields['active'];

        $this->transaction->run(function () use ($user, $fields, $role, $active, $requestedAction): void {
            $actor = $this->access->administrator($user);
            $existing = $this->assignments->find($fields['personal_id']);

            // Safety Guard: block disabling or demoting the last active admin account.
            if ($existing !== null
                && (string)$existing['access_role'] === AccessRole::Admin->value
                && (bool)$existing['active']
                && ($role !== AccessRole::Admin || !$active)
                && $this->assignments->countActiveAdmins() <= 1
            ) {
                throw new WriteFailure('ไม่สามารถปิดใช้งานหรือปรับลดบทบาทผู้ดูแลระบบ (admin) ที่ใช้งานอยู่คนสุดท้ายได้', 422);
            }

            $u1 = $fields['unit_level1'] !== '' ? $fields['unit_level1'] : (string)($existing['unit_level1'] ?? '');
            $u2 = $fields['unit_level2'] !== '' ? $fields['unit_level2'] : (string)($existing['unit_level2'] ?? '');
            $u3 = ($fields['unit_level3'] ?? '') !== '' ? $fields['unit_level3'] : (string)($existing['unit_level3'] ?? '');
            $u4 = ($fields['unit_level4'] ?? '') !== '' ? $fields['unit_level4'] : (string)($existing['unit_level4'] ?? '');
            $preservedRoles = ($existing !== null && $requestedAction === 'toggle_active' && (string)$existing['access_role'] === $role->value)
                ? $this->assignments->rolesFor($fields['personal_id'])
                : [];
            $assignment = new AccessAssignment($fields['personal_id'], $role, $u1, $u2, $active, $u3, $u4, $preservedRoles);

            if ($existing === null) {
                $auditAction = RoleAuditLogRepository::ACTION_CREATE;
                $oldRole = null;
                $oldIsActive = null;
            } else {
                $oldRole = (string)$existing['access_role'];
                $oldIsActive = (bool)$existing['active'];
                $onlyActiveToggled = $oldIsActive !== $assignment->active
                    && $oldRole === $assignment->role->value
                    && (string)$existing['display_name'] === $fields['display_name']
                    && (string)$existing['unit_level1'] === $assignment->unit
                    && (string)$existing['unit_level2'] === $assignment->unitLevel2
                    && (string)($existing['unit_level3'] ?? '') === $assignment->unitLevel3
                    && (string)($existing['unit_level4'] ?? '') === $assignment->unitLevel4;
                $auditAction = ($requestedAction === 'toggle_active' || $onlyActiveToggled)
                    ? RoleAuditLogRepository::ACTION_TOGGLE_ACTIVE
                    : RoleAuditLogRepository::ACTION_UPDATE;
            }

            $this->assignments->save($assignment, $fields['display_name']);
            $this->audit->record(null, 'assign_role', json_encode([
                'personal_id' => $assignment->actorId,
                'role' => $assignment->role->value,
                'active' => $assignment->active,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            $targetDisplayName = $fields['display_name'] !== ''
                ? $fields['display_name']
                : (($existing !== null && (string)$existing['display_name'] !== '') ? (string)$existing['display_name'] : null);

            $this->roleAuditLogs->record(
                targetCitizenId: $assignment->actorId,
                targetDisplayName: $targetDisplayName,
                action: $auditAction,
                oldRole: $oldRole,
                newRole: $assignment->role->value,
                oldIsActive: $oldIsActive,
                newIsActive: $assignment->active,
                actorCitizenId: $actor->scope->actorId,
                actorName: $actor->name,
            );
        });
    }
}
