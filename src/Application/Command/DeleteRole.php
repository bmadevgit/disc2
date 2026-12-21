<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Domain\Access\AccessRole;
use App\Infrastructure\Persistence\Repository\{AccessAssignmentRepository, RoleAuditLogRepository};
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;

final readonly class DeleteRole
{
    public function __construct(
        private WriteAccess $access,
        private TransactionManager $transaction,
        private AccessAssignmentRepository $assignments,
        private CaseAudit $audit,
        private RoleAuditLogRepository $roleAuditLogs,
    ) {
    }

    public function run(User $user, string $personalId): bool
    {
        return (bool)$this->transaction->run(function () use ($user, $personalId): bool {
            $actor = $this->access->administrator($user);
            $existing = $this->assignments->find($personalId);
            if ($existing === null) {
                return false;
            }

            // Safety Guard: block deleting the last active admin account.
            if ((string)$existing['access_role'] === AccessRole::Admin->value
                && (bool)$existing['active']
                && $this->assignments->countActiveAdmins() <= 1
            ) {
                throw new WriteFailure('ไม่สามารถลบผู้ดูแลระบบ (admin) ที่ใช้งานอยู่คนสุดท้ายได้', 422);
            }

            $this->assignments->delete($personalId);
            $this->audit->record(null, 'delete_role', json_encode([
                'personal_id' => $personalId,
                'role' => (string)$existing['access_role'],
                'active' => (bool)$existing['active'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            $displayName = (string)$existing['display_name'];
            $this->roleAuditLogs->record(
                targetCitizenId: $personalId,
                targetDisplayName: $displayName !== '' ? $displayName : null,
                action: RoleAuditLogRepository::ACTION_DELETE,
                oldRole: (string)$existing['access_role'],
                newRole: null,
                oldIsActive: (bool)$existing['active'],
                newIsActive: null,
                actorCitizenId: $actor->scope->actorId,
                actorName: $actor->name,
            );
            return true;
        });
    }
}
