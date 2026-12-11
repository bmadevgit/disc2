<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

use App\Domain\CaseFile\BmaAgency;

final class PublicEntryReportRepository extends Repository
{
    public function totalsByAgencyAndHour(string $sinceUtc): array
    {
        $agencies = array_merge(...array_values(BmaAgency::GROUPS));
        $names = array_column($agencies, 'name');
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
}
