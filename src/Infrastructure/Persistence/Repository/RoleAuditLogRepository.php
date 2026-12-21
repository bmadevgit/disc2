<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Symfony\Component\Clock\ClockInterface;

final class RoleAuditLogRepository extends Repository
{
    public const ACTION_CREATE = 'CREATE';
    public const ACTION_UPDATE = 'UPDATE';
    public const ACTION_TOGGLE_ACTIVE = 'TOGGLE_ACTIVE';
    public const ACTION_DELETE = 'DELETE';

    public function __construct(PDO $db, private readonly ClockInterface $clock)
    {
        parent::__construct($db);
    }

    public function record(
        string $targetCitizenId,
        ?string $targetDisplayName,
        string $action,
        ?string $oldRole,
        ?string $newRole,
        ?bool $oldIsActive,
        ?bool $newIsActive,
        string $actorCitizenId,
        string $actorName,
    ): void {
        $now = $this->clock->withTimeZone('Asia/Bangkok')->now()->format('Y-m-d H:i:s');
        $this->execute(
            'INSERT INTO role_audit_logs(
                target_citizen_id, target_display_name, action,
                old_role, new_role, old_is_active, new_is_active,
                actor_citizen_id, actor_name, created_at
            ) VALUES(?,?,?,?,?,?,?,?,?,?)',
            [
                $targetCitizenId,
                $targetDisplayName,
                $action,
                $oldRole,
                $newRole,
                $oldIsActive === null ? null : (int)$oldIsActive,
                $newIsActive === null ? null : (int)$newIsActive,
                $actorCitizenId,
                $actorName,
                $now,
            ]
        );
    }

    /** @return array<string, array<string, mixed>> Keyed by target_citizen_id */
    public function latestByTarget(): array
    {
        $rows = $this->rows(
            'SELECT l.*
             FROM role_audit_logs l
             INNER JOIN (
                 SELECT target_citizen_id, MAX(id) AS max_id
                 FROM role_audit_logs
                 GROUP BY target_citizen_id
             ) latest ON latest.max_id = l.id'
        );
        $byTarget = [];
        foreach ($rows as $row) {
            $byTarget[(string)$row['target_citizen_id']] = $row;
        }
        return $byTarget;
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 100): array
    {
        $statement = $this->db->prepare(
            'SELECT * FROM role_audit_logs ORDER BY created_at DESC, id DESC LIMIT ?'
        );
        $statement->bindValue(1, max(1, $limit), PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }

    public static function formatTimestamp(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, new DateTimeZone('Asia/Bangkok'));
        return $dt !== false ? $dt->format('d/m/Y H:i') : $raw;
    }
}
