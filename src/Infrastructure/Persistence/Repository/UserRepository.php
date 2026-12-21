<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

final class UserRepository extends Repository
{
    public function byUsername(string $username, bool $adminOnly = false): ?array
    {
        return $this->row("SELECT id,username,name,role,password_hash,COALESCE(citizen_id,'') AS citizen_id FROM users WHERE username=?"
            .($adminOnly ? " AND role='admin'" : ''), [$username]);
    }

    public function byId(string $id, bool $adminOnly): ?array
    {
        return $this->row("SELECT id,username,name,role,password_hash,COALESCE(citizen_id,'') AS citizen_id FROM users WHERE (CAST(id AS TEXT)=? OR (citizen_id<>'' AND citizen_id=?))"
            .($adminOnly ? " AND role='admin'" : ''), [$id, $id]);
    }

    public function bmaAccount(string $id): ?array
    {
        return $this->row("SELECT a.bma_email, a.unit_level1, COALESCE(a.unit_level2, '') AS unit_level2, COALESCE(a.unit_level3, '') AS unit_level3, COALESCE(a.unit_level4, '') AS unit_level4,
            (SELECT l.user_name FROM login_log l WHERE l.username=a.bma_email AND l.user_role='user' AND l.status='success'
                ORDER BY l.id DESC LIMIT 1) AS name
            FROM user_unit_assignments a WHERE a.bma_personal_id=? AND a.unit_level1<>''", [$id]);
    }

    public function unitFor(string $personalId): ?string
    {
        return $this->row('SELECT unit_level1 FROM user_unit_assignments WHERE bma_personal_id=?', [$personalId])['unit_level1'] ?? null;
    }

    /** @return ?array{unit_level1: string, unit_level2: string, unit_level3: string, unit_level4: string} */
    public function unitsFor(string $personalId): ?array
    {
        $row = $this->row(
            "SELECT unit_level1, COALESCE(unit_level2, '') AS unit_level2, COALESCE(unit_level3, '') AS unit_level3, COALESCE(unit_level4, '') AS unit_level4
             FROM user_unit_assignments WHERE bma_personal_id=?",
            [$personalId]
        );
        if ($row === null) {
            return null;
        }
        return [
            'unit_level1' => (string)$row['unit_level1'],
            'unit_level2' => (string)$row['unit_level2'],
            'unit_level3' => (string)$row['unit_level3'],
            'unit_level4' => (string)$row['unit_level4'],
        ];
    }

    public function assignInitialUnit(
        string $personalId,
        string $email,
        string $unit,
        string $unitLevel2 = '',
        string $unitLevel3 = '',
        string $unitLevel4 = '',
    ): void {
        $this->execute(
            'INSERT OR IGNORE INTO user_unit_assignments(bma_personal_id,bma_email,unit_level1,unit_level2,unit_level3,unit_level4) VALUES(?,?,?,?,?,?)',
            [$personalId, $email, $unit, $unitLevel2, $unitLevel3, $unitLevel4]
        );
    }

    public function updateSessionUnits(string $personalId, string $unitLevel2, string $unitLevel3, string $unitLevel4 = ''): void
    {
        $this->execute(
            'UPDATE user_unit_assignments SET unit_level2=?, unit_level3=?, unit_level4=? WHERE bma_personal_id=?',
            [$unitLevel2, $unitLevel3, $unitLevel4, $personalId]
        );
    }

    public function failuresSince(string $ip, string $cutoff): int
    {
        return (int)$this->execute("SELECT COUNT(*) FROM login_log WHERE ip=? AND status='fail' AND created_at>=?",
            [$ip, $cutoff])->fetchColumn();
    }

    public function logLogin(string $username, string $name, string $role, string $ip, string $agent, string $status): void
    {
        $this->execute('INSERT INTO login_log(username,user_name,user_role,ip,user_agent,status) VALUES(?,?,?,?,?,?)',
            [$username, $name, $role, $ip, substr($agent, 0, 500), $status]);
    }
}
