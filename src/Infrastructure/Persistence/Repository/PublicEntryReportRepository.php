<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

use App\Domain\CaseFile\BmaAgency;

final class PublicEntryReportRepository extends Repository
{
    private const PUBLIC_ACTIONS = [
        'create_case' => 'ลงทะเบียนรับเรื่อง',
        'save_case_info' => 'ปรับปรุงข้อมูลทะเบียน',
        'create_investigation_dossier' => 'บันทึกงานสืบสวน',
        'update_investigation_dossier' => 'บันทึกงานสืบสวน',
        'save_fact_finding' => 'บันทึกงานสืบสวน',
        'save_fact_deadline' => 'ปรับปรุงกำหนดเวลาสืบสวน',
        'assign_discipline' => 'บันทึกงานสอบสวน',
        'save_track' => 'บันทึกงานสอบสวน',
        'save_track_definition' => 'บันทึกงานสอบสวน',
        'save_discipline_findings' => 'บันทึกงานสอบสวน',
        'escalate_discipline' => 'บันทึกงานสอบสวน',
        'add_order' => 'บันทึกคำสั่งคณะกรรมการ',
        'add_committee' => 'บันทึกข้อมูลคณะกรรมการ',
        'add_extension' => 'บันทึกการขยายเวลา',
        'save_decision' => 'บันทึกผลการพิจารณา',
        'save_referral' => 'บันทึกการส่งต่อ',
    ];

    public function totalsByAgencyAndHour(string $sinceUtc): array
    {
        $names = self::agencyNames();
        $placeholders = implode(', ', array_fill(0, count($names), '(?)'));

        // Only canonical labels are selected. Unrecognized stored text never leaves the query.
        return $this->rows(<<<SQL
            WITH agency(name) AS (VALUES $placeholders),
            entries AS (
                SELECT COALESCE(a.name, b.name, d.name) AS agency,
                    CASE WHEN datetime(c.created_at) >= ? THEN
                        strftime('%Y-%m-%d %H:00', c.created_at, '+7 hours')
                    END AS hour
                FROM cases c
                LEFT JOIN uat_case_meta m ON m.case_id = c.id
                LEFT JOIN agency a ON a.name = trim(m.unit_level1)
                LEFT JOIN agency b ON b.name = trim(c.unit_level1)
                LEFT JOIN agency d ON d.name = trim(c.หน่วยงานต้นเรื่อง)
                WHERE COALESCE(m.is_test, 0) = 0
            )
            SELECT agency, hour, COUNT(*) AS entries
            FROM entries
            GROUP BY agency, hour
            ORDER BY hour DESC, agency
            SQL, [...$names, $sinceUtc]);
    }

    public function latestActivityByAgency(string $sinceUtc): array
    {
        $names = self::agencyNames();
        $agencyValues = implode(', ', array_fill(0, count($names), '(?)'));
        $actionValues = implode(', ', array_fill(0, count(self::PUBLIC_ACTIONS), '(?, ?)'));
        $actionParameters = [];
        foreach (self::PUBLIC_ACTIONS as $action => $label) {
            $actionParameters[] = $action;
            $actionParameters[] = $label;
        }

        // Resolve identities only inside the database. Return public labels and hour buckets.
        return $this->rows(<<<SQL
            WITH agency(name) AS (VALUES $agencyValues),
            public_action(action, label) AS (VALUES $actionValues),
            known_account AS (
                SELECT u.bma_personal_id AS actor_id, a.name AS agency, datetime(u.assigned_at) AS assigned_at
                FROM user_unit_assignments u JOIN agency a ON a.name = trim(u.unit_level1)
            ),
            unique_mail AS (
                SELECT lower(trim(bma_email)) AS email, MIN(bma_personal_id) AS actor_id
                FROM user_unit_assignments
                WHERE lower(trim(bma_email)) LIKE '%@bangkok.go.th'
                GROUP BY lower(trim(bma_email))
                HAVING COUNT(*) = 1
            ),
            activity AS (
                SELECT k.agency, 'login' AS kind, datetime(l.created_at) AS occurred_at, l.id, NULL AS label
                FROM login_log l
                JOIN unique_mail e ON e.email = lower(trim(l.username))
                JOIN known_account k ON k.actor_id = e.actor_id
                WHERE l.status = 'success' AND l.user_role = 'user'
                    AND datetime(l.created_at) >= ? AND datetime(l.created_at) >= k.assigned_at
                UNION ALL
                SELECT k.agency, 'action', datetime(h.created_at), h.id, p.label
                FROM uat_audit_log h
                JOIN known_account k ON k.actor_id = h.actor_id
                JOIN public_action p ON p.action = h.action
                JOIN cases c ON c.id = h.case_id
                LEFT JOIN uat_case_meta m ON m.case_id = c.id
                WHERE COALESCE(m.is_test, 0) = 0
                    AND datetime(h.created_at) >= ? AND datetime(h.created_at) >= k.assigned_at
                    AND NOT EXISTS (SELECT 1 FROM users u WHERE h.actor_id = CAST(u.id AS TEXT))
            ),
            ranked AS (
                SELECT agency, kind, label, strftime('%Y-%m-%d %H:00', occurred_at, '+7 hours') AS hour,
                    ROW_NUMBER() OVER (PARTITION BY agency, kind ORDER BY occurred_at DESC, id DESC) AS rank
                FROM activity
            )
            SELECT agency,
                MAX(CASE WHEN kind = 'login' THEN hour END) AS login_hour,
                MAX(CASE WHEN kind = 'action' THEN hour END) AS action_hour,
                MAX(CASE WHEN kind = 'action' THEN label END) AS action_label
            FROM ranked
            WHERE rank = 1
            GROUP BY agency
            ORDER BY MAX(hour) DESC, agency
            SQL, [...$names, ...$actionParameters, $sinceUtc, $sinceUtc]);
    }

    private static function agencyNames(): array
    {
        return array_column(array_merge(...array_values(BmaAgency::GROUPS)), 'name');
    }
}
