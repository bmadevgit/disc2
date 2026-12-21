<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

use App\Domain\Access\AccessRole;
use App\Domain\Access\CaseScope;
use App\Domain\CaseFile\CaseAccess;

final class CaseRepository extends Repository
{
    /**
     * Additive View Scope WHERE filter (supports multi-role and 4-level BMA hierarchy):
     * - case_owner / admin:          created_by === citizen_id
     * - group_head:                  created_by === citizen_id OR unit_level_4 === session.unit_level_4 (legacy fallback: unit_level_3)
     * - division_head (Level 1 กอง): created_by === citizen_id OR unit_level_2 === session.unit_level_2
     * - division_head (Level 2 ส่วน):created_by === citizen_id OR unit_level_3 === session.unit_level_3
     * - agency_head:                 created_by === citizen_id OR unit_level_1 === session.unit_level_1
     * - executive:                   All records (no filter)
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function scopeWhere(CaseScope $scope): array
    {
        if ($scope->role === AccessRole::Anonymous || $scope->actorId === '') {
            return ['WHERE 0', []];
        }
        if ($scope->hasRole(AccessRole::Executive)) {
            return ['', []];
        }

        $clauses = ['c.submitted_by_id = ?'];
        $values = [$scope->actorId];

        if ($scope->hasRole(AccessRole::AgencyHead) && $scope->unit !== '') {
            $clauses[] = "COALESCE(NULLIF(m.unit_level1, ''), c.unit_level1, '') = ?";
            $values[] = $scope->unit;
        }

        if ($scope->hasRole(AccessRole::DivisionHead)) {
            if ($scope->unitLevel3 !== '') {
                $parts = ["COALESCE(m.unit_level3, '') = ?"];
                $vals = [$scope->unitLevel3];
                if ($scope->unit !== '') {
                    $parts[] = "COALESCE(NULLIF(m.unit_level1, ''), c.unit_level1, '') = ?";
                    $vals[] = $scope->unit;
                }
                if ($scope->unitLevel2 !== '') {
                    $parts[] = "COALESCE(m.unit_level2, '') = ?";
                    $vals[] = $scope->unitLevel2;
                }
                $clauses[] = '(' . implode(' AND ', $parts) . ')';
                array_push($values, ...$vals);
            } elseif ($scope->unitLevel2 !== '') {
                $parts = ["COALESCE(m.unit_level2, '') = ?"];
                $vals = [$scope->unitLevel2];
                if ($scope->unit !== '') {
                    $parts[] = "COALESCE(NULLIF(m.unit_level1, ''), c.unit_level1, '') = ?";
                    $vals[] = $scope->unit;
                }
                $clauses[] = '(' . implode(' AND ', $parts) . ')';
                array_push($values, ...$vals);
            }
        }

        if ($scope->hasRole(AccessRole::GroupHead)) {
            if ($scope->unitLevel4 !== '') {
                $parts = ["COALESCE(m.unit_level4, '') = ?"];
                $vals = [$scope->unitLevel4];
                if ($scope->unit !== '') {
                    $parts[] = "COALESCE(NULLIF(m.unit_level1, ''), c.unit_level1, '') = ?";
                    $vals[] = $scope->unit;
                }
                if ($scope->unitLevel2 !== '') {
                    $parts[] = "COALESCE(m.unit_level2, '') = ?";
                    $vals[] = $scope->unitLevel2;
                }
                if ($scope->unitLevel3 !== '') {
                    $parts[] = "COALESCE(m.unit_level3, '') = ?";
                    $vals[] = $scope->unitLevel3;
                }
                $clauses[] = '(' . implode(' AND ', $parts) . ')';
                array_push($values, ...$vals);
            } elseif ($scope->unitLevel3 !== '') {
                $parts = ["COALESCE(m.unit_level3, '') = ?"];
                $vals = [$scope->unitLevel3];
                if ($scope->unit !== '') {
                    $parts[] = "COALESCE(NULLIF(m.unit_level1, ''), c.unit_level1, '') = ?";
                    $vals[] = $scope->unit;
                }
                $clauses[] = '(' . implode(' AND ', $parts) . ')';
                array_push($values, ...$vals);
            }
        }

        return ['WHERE (' . implode(' OR ', $clauses) . ')', $values];
    }

    public function visibleTo(CaseScope $scope): array
    {
        [$where, $values] = self::scopeWhere($scope);
        return $this->rows("SELECT c.id,c.เลขที่สำนวน,c.created_at,
            COALESCE(c.submitted_by_id,'') AS submitted_by_id,
            COALESCE(NULLIF(m.responsible_unit,''),c.หน่วยงานต้นเรื่อง,'') AS unit,
            COALESCE(NULLIF(m.unit_level1,''),c.unit_level1,'') AS unit_level1,
            COALESCE(m.unit_level2,'') AS unit_level2,
            COALESCE(m.unit_level3,'') AS unit_level3,
            COALESCE(m.unit_level4,'') AS unit_level4,
            COALESCE(m.source_type,'') AS source_type,
            COALESCE(m.source_other,'') AS source_other,
            COALESCE(NULLIF(m.stage,''),'legacy') AS stage,COALESCE(m.case_type,'') AS case_type,
            COALESCE(m.received_date,'') AS received_date,
            COALESCE(m.preliminary_allegation,'') AS preliminary_allegation
            FROM cases c LEFT JOIN uat_case_meta m ON m.case_id=c.id $where ORDER BY c.id DESC", $values);
    }

    public function dashboardCounts(CaseScope $scope): array
    {
        [$where, $values] = self::scopeWhere($scope);
        $counts = $this->row("SELECT COUNT(*) total,SUM(CASE WHEN m.stage='closed' THEN 1 ELSE 0 END) closed,
            SUM(CASE WHEN m.stage='discipline' THEN 1 ELSE 0 END) discipline
            FROM cases c LEFT JOIN uat_case_meta m ON m.case_id=c.id $where", $values);
        $counts['subjects'] = (int)$this->execute("SELECT COUNT(DISTINCT s.id) FROM uat_subjects s
            JOIN cases c ON c.id=s.case_id LEFT JOIN uat_case_meta m ON m.case_id=c.id $where", $values)->fetchColumn();
        return $counts;
    }

    public function find(int $id): ?array
    {
        return $this->row('SELECT c.*,m.* FROM cases c LEFT JOIN uat_case_meta m ON m.case_id=c.id WHERE c.id=?', [$id]);
    }

    public function access(int $id): ?CaseAccess
    {
        $case = $this->row(
            "SELECT c.id,
                COALESCE(NULLIF(m.unit_level1, ''), c.unit_level1, '') AS unit_level1,
                COALESCE(m.unit_level2, '') AS unit_level2,
                COALESCE(m.unit_level3, '') AS unit_level3,
                COALESCE(m.unit_level4, '') AS unit_level4,
                COALESCE(c.submitted_by_id, '') AS created_by
             FROM cases c
             LEFT JOIN uat_case_meta m ON m.case_id = c.id
             WHERE c.id = ?",
            [$id]
        );
        if (!$case) {
            return null;
        }
        return new CaseAccess(
            $id,
            (string)$case['unit_level1'],
            (string)$case['unit_level2'],
            (string)$case['unit_level3'],
            (string)$case['created_by'],
            (string)$case['unit_level4'],
        );
    }

    public function nextSequence(): int
    {
        return (int)$this->execute('SELECT COALESCE(MAX(id), 0) + 1 FROM cases')->fetchColumn();
    }

    public function create(string $number, string $unit, string $actorId, string $actorName): int
    {
        $this->execute('INSERT INTO cases(เลขที่สำนวน,หน่วยงานต้นเรื่อง,unit_level1,เจ้าหน้าที่รับผิดชอบ,submitted_by_id,submitted_by_name)
            VALUES(?,?,?,?,?,?)', [$number, $unit, $unit, $actorName, $actorId, $actorName]);
        return (int)$this->db->lastInsertId();
    }

    public function updateHeader(int $id, string $number, string $unit): void
    {
        $this->execute('UPDATE cases SET เลขที่สำนวน=?,หน่วยงานต้นเรื่อง=?,unit_level1=? WHERE id=?', [$number, $unit, $unit, $id]);
    }

    public function saveMetadata(
        int $id,
        string $unit,
        string $unitLevel2,
        string $source,
        string $sourceOther,
        string $received,
        string $allegation,
        string $unitLevel3 = '',
        string $unitLevel4 = '',
    ): void {
        $this->execute(
            'INSERT INTO uat_case_meta(case_id,responsible_unit,unit_level1,unit_level2,unit_level3,unit_level4,source_type,source_other,received_date,preliminary_allegation)
             VALUES(?,?,?,?,?,?,?,?,?,?)
             ON CONFLICT(case_id) DO UPDATE SET
                responsible_unit=excluded.responsible_unit,
                unit_level1=excluded.unit_level1,
                unit_level2=excluded.unit_level2,
                unit_level3=excluded.unit_level3,
                unit_level4=excluded.unit_level4,
                source_type=excluded.source_type,
                source_other=excluded.source_other,
                received_date=excluded.received_date,
                preliminary_allegation=excluded.preliminary_allegation,
                updated_at=CURRENT_TIMESTAMP',
            [$id, $unit, $unit, $unitLevel2, $unitLevel3, $unitLevel4, $source, $sourceOther, $received, $allegation]
        );
    }

    public function setType(int $id, string $type, string $other): void
    {
        $this->execute('UPDATE uat_case_meta SET case_type=?,case_type_other=? WHERE case_id=?', [$type, $other, $id]);
    }

    public function setStage(int $id, string $stage, ?string $closedAt): void
    {
        $this->execute('UPDATE uat_case_meta SET stage=?,closed_at=? WHERE case_id=?', [$stage, $closedAt, $id]);
    }

    public function addOwner(int $id, string $actorId, string $name): void
    {
        $this->execute('INSERT INTO uat_case_owners(case_id,bma_personal_id,owner_name) VALUES(?,?,?)', [$id, $actorId, $name]);
    }
}
