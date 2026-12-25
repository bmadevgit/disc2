<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Query\DashboardQuery;
use App\Domain\Access\AccessRole;
use App\Infrastructure\Persistence\Repository\{AccessAssignmentRepository, RoleAuditLogRepository};
use App\Security\CaseVoter;
use App\Security\User;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};

final class AdminDashboardController extends AbstractController
{
    public function __invoke(Request $request, #[CurrentUser] User $user, DashboardQuery $query): Response
    {
        if (!$this->isGranted(CaseVoter::DASHBOARD)) {
            return $this->redirectToRoute('case_index');
        }
        return $this->render('admin/dashboard.html.twig', $query->fetch($user->scope, $request->query->all()));
    }

    public function roles(Request $request, AccessAssignmentRepository $assignments, RoleAuditLogRepository $auditLogs): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::ADMIN);
        $roleLabels = AccessRole::assignableLabels();
        $latestLogs = [];
        foreach ($auditLogs->latestByTarget() as $targetId => $log) {
            $latestLogs[$targetId] = [
                'created_display' => RoleAuditLogRepository::formatTimestamp((string)$log['created_at']),
                'actor_name' => (string)$log['actor_name'],
                'actor_citizen_id' => (string)$log['actor_citizen_id'],
                'action' => (string)$log['action'],
            ];
        }

        $formattedLogs = array_map(
            static fn (array $log): array => self::formatRoleAuditLog($log, $roleLabels),
            $auditLogs->recent(100),
        );

        $rolesByActor = $assignments->rolesByActor();
        $rows = array_map(
            static function (array $row) use ($latestLogs, $rolesByActor): array {
                $targetId = (string)$row['bma_personal_id'];
                $latest = $latestLogs[$targetId] ?? null;
                $row['last_modified_display'] = $latest !== null
                    ? $latest['created_display']
                    : RoleAuditLogRepository::formatTimestamp((string)($row['updated_at'] ?? ''));
                $row['last_modified_actor'] = $latest['actor_name'] ?? '';
                $assignedRoles = $rolesByActor[$targetId] ?? [(string)$row['access_role']];
                if (!in_array((string)$row['access_role'], $assignedRoles, true)) {
                    array_unshift($assignedRoles, (string)$row['access_role']);
                }
                $row['roles'] = $assignedRoles;
                return $row;
            },
            $assignments->all(),
        );

        return $this->render('admin/roles.html.twig', [
            'rows' => $rows,
            'roleLabels' => $roleLabels,
            'roleDescriptions' => AccessRole::assignableDescriptions(),
            'activeAdminCount' => $assignments->countActiveAdmins(),
            'editingId' => trim((string)$request->query->get('edit', '')),
            'auditLogs' => $formattedLogs,
        ]);
    }

    /** @param array<string, string> $roleLabels */
    private static function formatRoleAuditLog(array $log, array $roleLabels): array
    {
        $action = (string)$log['action'];
        [$actionLabel, $actionTone] = match ($action) {
            RoleAuditLogRepository::ACTION_CREATE => ['เพิ่มสิทธิ์', 'workflow-clear'],
            RoleAuditLogRepository::ACTION_UPDATE => ['แก้ไขสิทธิ์', 'workflow-stage'],
            RoleAuditLogRepository::ACTION_TOGGLE_ACTIVE => ['เปลี่ยนสถานะ', 'workflow-warn'],
            RoleAuditLogRepository::ACTION_DELETE => ['ลบสิทธิ์', 'workflow-alert'],
            default => [$action, 'workflow-neutral'],
        };

        $oldRole = $log['old_role'] !== null ? (string)$log['old_role'] : null;
        $newRole = $log['new_role'] !== null ? (string)$log['new_role'] : null;
        $oldActive = $log['old_is_active'] !== null ? (bool)$log['old_is_active'] : null;
        $newActive = $log['new_is_active'] !== null ? (bool)$log['new_is_active'] : null;

        $roleText = static fn (string $code): string => isset($roleLabels[$code]) ? "{$code} ({$roleLabels[$code]})" : $code;
        $statusText = static fn (bool $active): string => $active ? 'ใช้งาน' : 'ปิด';

        $changes = [];
        if ($action === RoleAuditLogRepository::ACTION_CREATE) {
            if ($newRole !== null) {
                $changes[] = 'Role: '.$roleText($newRole);
            }
            if ($newActive !== null) {
                $changes[] = 'สถานะ: '.$statusText($newActive);
            }
        } elseif ($action === RoleAuditLogRepository::ACTION_DELETE) {
            if ($oldRole !== null) {
                $changes[] = 'Role เดิม: '.$roleText($oldRole);
            }
            if ($oldActive !== null) {
                $changes[] = 'สถานะเดิม: '.$statusText($oldActive);
            }
        } else {
            if ($oldRole !== null && $newRole !== null && $oldRole !== $newRole) {
                $changes[] = "{$oldRole} → {$newRole} (".($roleLabels[$oldRole] ?? $oldRole).' → '.($roleLabels[$newRole] ?? $newRole).')';
            }
            if ($oldActive !== null && $newActive !== null && $oldActive !== $newActive) {
                $changes[] = $statusText($oldActive).' → '.$statusText($newActive);
            }
            if ($changes === [] && $newRole !== null) {
                $changes[] = 'อัปเดตข้อมูลผู้ใช้งาน ('.$newRole.')';
            }
        }

        return [
            'id' => (int)$log['id'],
            'created_display' => RoleAuditLogRepository::formatTimestamp((string)$log['created_at']),
            'actor_citizen_id' => (string)$log['actor_citizen_id'],
            'actor_name' => (string)$log['actor_name'],
            'target_citizen_id' => (string)$log['target_citizen_id'],
            'target_display_name' => (string)($log['target_display_name'] ?? ''),
            'action' => $action,
            'action_label' => $actionLabel,
            'action_tone' => $actionTone,
            'changes' => $changes,
        ];
    }
}
