<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

use App\Domain\Access\AccessRole;
use App\Domain\Access\CaseScope;
use App\Domain\CaseFile\CaseAccess;

final class CaseRepository extends Repository
{
    /** Menu 3/4 decision outcomes that terminally close a subject even without an explicit finished_date. */
    public const TERMINAL_DECISION_OUTCOMES = [
        'ยุติเรื่อง',
        'งดโทษ',
        'ไม่อาจดำเนินการทางวินัย',
    ];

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
            COALESCE(NULLIF(m.stage,''),'legacy') AS stage,COALESCE(m.closed_at,'') AS closed_at,COALESCE(m.case_type,'') AS case_type,
            COALESCE(m.received_date,'') AS received_date,
            COALESCE(m.preliminary_allegation,'') AS preliminary_allegation,
            (SELECT COUNT(*) FROM uat_investigation_dossier_cases dc WHERE dc.case_id=c.id) AS dossier_count,
            (SELECT COUNT(*) FROM uat_tracks t WHERE t.case_id=c.id) AS track_count
            FROM cases c LEFT JOIN uat_case_meta m ON m.case_id=c.id $where ORDER BY c.id DESC", $values);
    }

    public function isLinkedToDossier(int $id): bool
    {
        return (bool)$this->execute(
            'SELECT EXISTS(
                SELECT 1 FROM uat_investigation_dossier_cases WHERE case_id=?
                UNION ALL
                SELECT 1 FROM uat_tracks WHERE case_id=?
            )',
            [$id, $id]
        )->fetchColumn();
    }

    /**
     * Canonical case closure check:
     * (A) uat_case_meta.stage = 'closed'
     * (B) >= 1 discipline track (track_type <> 'fact') AND all active discipline subjects finalized
     * (C) 0 discipline tracks, >= 1 linked Menu 2 dossier (action_type <> 'skip'), and ALL teams terminally closed
     */
    public function isCaseClosed(int $caseId): bool
    {
        $case = $this->find($caseId);
        if ($case === null) {
            return false;
        }
        if ((string)($case['stage'] ?? '') === 'closed') {
            return true;
        }
        $disc = $this->evaluateDisciplineClosure($caseId);
        if ($disc['has_discipline']) {
            return $disc['is_closed'];
        }
        return $this->evaluateInvestigationClosure($caseId)['is_closed'];
    }

    /**
     * Evaluate canonical closure status for a batch of case rows returned by visibleTo().
     *
     * @param list<array<string,mixed>> $caseRows
     * @return array<int, array{is_closed:bool,closed_date:string}>
     */
    public function closureStatusForCases(array $caseRows): array
    {
        $result = [];
        foreach ($caseRows as $case) {
            $caseId = (int)$case['id'];
            if ((string)($case['stage'] ?? '') === 'closed') {
                $result[$caseId] = [
                    'is_closed' => true,
                    'closed_date' => self::validIsoDate(substr((string)($case['closed_at'] ?? ''), 0, 10)),
                ];
                continue;
            }
            if ((int)($case['dossier_count'] ?? 0) === 0 && (int)($case['track_count'] ?? 0) === 0) {
                $result[$caseId] = ['is_closed' => false, 'closed_date' => ''];
                continue;
            }
            $disc = $this->evaluateDisciplineClosure($caseId);
            if ($disc['has_discipline']) {
                $result[$caseId] = ['is_closed' => $disc['is_closed'], 'closed_date' => $disc['closed_date']];
                continue;
            }
            $inv = $this->evaluateInvestigationClosure($caseId);
            $result[$caseId] = ['is_closed' => $inv['is_closed'], 'closed_date' => $inv['closed_date']];
        }
        return $result;
    }

    /**
     * Rule (B): Discipline / CSC closure evaluation independent of uat_case_meta.stage.
     * Note: report_kk_date alone (without finished_date or terminal decision) does NOT close the case.
     *
     * @return array{has_discipline:bool,is_closed:bool,closed_date:string}
     */
    public function evaluateDisciplineClosure(int $caseId): array
    {
        $tracks = $this->rows(
            "SELECT id FROM uat_tracks WHERE case_id=? AND track_type<>'fact'",
            [$caseId]
        );
        if ($tracks === []) {
            return ['has_discipline' => false, 'is_closed' => false, 'closed_date' => ''];
        }
        $trackIds = array_map(static fn (array $r): int => (int)$r['id'], $tracks);
        $placeholders = implode(',', array_fill(0, count($trackIds), '?'));

        $activeMembers = $this->rows(
            "SELECT ts.track_id, ts.subject_id
             FROM uat_track_subjects ts
             JOIN uat_subjects s ON s.id = ts.subject_id AND s.case_id = ?
             WHERE ts.track_id IN ($placeholders) AND ts.ended_at IS NULL AND s.active = 1",
            [$caseId, ...$trackIds]
        );
        $decisions = $this->rows(
            "SELECT * FROM uat_decisions WHERE track_id IN ($placeholders)",
            $trackIds
        );

        $decisionsByKey = [];
        foreach ($decisions as $dec) {
            $decisionsByKey[(int)$dec['track_id'] . ':' . (int)$dec['subject_id']] = $dec;
        }

        $dates = [];
        if ($activeMembers !== []) {
            foreach ($activeMembers as $member) {
                $key = (int)$member['track_id'] . ':' . (int)$member['subject_id'];
                $dec = $decisionsByKey[$key] ?? null;
                if ($dec === null || !self::isDecisionRowFinalized($dec)) {
                    return ['has_discipline' => true, 'is_closed' => false, 'closed_date' => ''];
                }
                $d = self::extractDecisionClosedDate($dec);
                if ($d !== '') {
                    $dates[] = $d;
                }
            }
            return [
                'has_discipline' => true,
                'is_closed' => true,
                'closed_date' => $dates !== [] ? max($dates) : '',
            ];
        }

        if ($decisions === []) {
            return ['has_discipline' => true, 'is_closed' => false, 'closed_date' => ''];
        }
        foreach ($decisions as $dec) {
            if (!self::isDecisionRowFinalized($dec)) {
                return ['has_discipline' => true, 'is_closed' => false, 'closed_date' => ''];
            }
            $d = self::extractDecisionClosedDate($dec);
            if ($d !== '') {
                $dates[] = $d;
            }
        }
        return [
            'has_discipline' => true,
            'is_closed' => true,
            'closed_date' => $dates !== [] ? max($dates) : '',
        ];
    }

    /**
     * Rule (C): Investigation (Menu 2) closure evaluation independent of uat_case_meta.stage.
     * Requires >= 1 linked non-skip investigation dossier, zero skip dossiers, and ALL teams across
     * every linked dossier terminally closed ('ยุติเรื่อง' or 'ไม่อาจดำเนินการทางวินัยต่อไปได้').
     *
     * @return array{has_non_skip_dossier:bool,is_closed:bool,closed_date:string}
     */
    public function evaluateInvestigationClosure(int $caseId): array
    {
        $dossiers = $this->rows(
            'SELECT d.id, d.action_type
             FROM uat_investigation_dossier_cases dc
             JOIN uat_investigation_dossiers d ON d.id = dc.dossier_id
             WHERE dc.case_id = ?',
            [$caseId]
        );
        if ($dossiers === []) {
            return ['has_non_skip_dossier' => false, 'is_closed' => false, 'closed_date' => ''];
        }

        $hasNonSkip = false;
        $dates = [];
        foreach ($dossiers as $dossier) {
            if ((string)($dossier['action_type'] ?? 'conduct') === 'skip') {
                return ['has_non_skip_dossier' => $hasNonSkip, 'is_closed' => false, 'closed_date' => ''];
            }
            $hasNonSkip = true;
            $dossierId = (int)$dossier['id'];
            $teams = $this->rows('SELECT id FROM uat_investigation_teams WHERE dossier_id=?', [$dossierId]);
            if ($teams === []) {
                return ['has_non_skip_dossier' => true, 'is_closed' => false, 'closed_date' => ''];
            }
            foreach ($teams as $team) {
                $teamId = (int)$team['id'];
                $row = $this->row('SELECT * FROM uat_investigation_team_results WHERE team_id=?', [$teamId]);
                $items = $this->rows('SELECT commander_decision FROM uat_investigation_team_result_items WHERE team_id=?', [$teamId]);
                $resultPayload = [
                    'has_result' => $row !== null || $items !== [],
                    'commander_decision' => (string)($row['commander_decision'] ?? ''),
                    'items' => $items,
                ];
                if (!InvestigationDossierRepository::isTeamResultTerminallyClosed($resultPayload)) {
                    return ['has_non_skip_dossier' => true, 'is_closed' => false, 'closed_date' => ''];
                }
                foreach (['directive_date', 'submission_doc_date', 'report_doc_date'] as $field) {
                    $d = self::validIsoDate((string)($row[$field] ?? ''));
                    if ($d !== '') {
                        $dates[] = $d;
                        break;
                    }
                }
            }
        }

        return [
            'has_non_skip_dossier' => $hasNonSkip,
            'is_closed' => $hasNonSkip,
            'closed_date' => $dates !== [] ? max($dates) : '',
        ];
    }

    /** @param array<string,mixed> $dec */
    public static function isDecisionRowFinalized(array $dec): bool
    {
        if (self::validIsoDate((string)($dec['finished_date'] ?? '')) !== '') {
            return true;
        }
        $cmd = trim((string)($dec['commander_decision'] ?? ''));
        if ($cmd !== '' && in_array($cmd, self::TERMINAL_DECISION_OUTCOMES, true)) {
            return true;
        }
        return trim((string)($dec['termination_reason'] ?? '')) !== '';
    }

    /** @param array<string,mixed> $dec */
    private static function extractDecisionClosedDate(array $dec): string
    {
        foreach (['finished_date', 'order_date', 'kk_resolution_date'] as $field) {
            $d = self::validIsoDate((string)($dec[$field] ?? ''));
            if ($d !== '') {
                return $d;
            }
        }
        return '';
    }

    private static function validIsoDate(string $value): string
    {
        $value = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM cases WHERE id=?', [$id]);
    }

    /**
     * Fetch linked investigation dossiers and disciplinary inquiry tracks for the given case IDs.
     *
     * @param list<int> $caseIds
     * @return array<int, list<array{id:int,code:string,type:string,track_type?:string,definition:string}>>
     */
    public function linkedDossiersForCases(array $caseIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $caseIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $grouped = [];

        $invRows = $this->rows(
            "SELECT dc.case_id, d.id AS dossier_id, d.dossier_code, COALESCE(d.dossier_definition, '') AS dossier_definition
             FROM uat_investigation_dossier_cases dc
             JOIN uat_investigation_dossiers d ON d.id = dc.dossier_id
             WHERE dc.case_id IN ($placeholders)
             ORDER BY d.id ASC",
            $ids
        );
        foreach ($invRows as $row) {
            $cid = (int)$row['case_id'];
            $did = (int)$row['dossier_id'];
            $code = trim((string)($row['dossier_code'] ?? ''));
            $grouped[$cid][] = [
                'id' => $did,
                'code' => $code !== '' ? $code : sprintf('INV-%05d', $did),
                'type' => 'investigation',
                'definition' => trim((string)($row['dossier_definition'] ?? '')),
            ];
        }

        $trackRows = $this->rows(
            "SELECT id AS track_id, case_id, track_type, set_no, COALESCE(team_definition, '') AS team_definition
             FROM uat_tracks
             WHERE case_id IN ($placeholders)
             ORDER BY CASE WHEN track_type = 'fact' THEN 0 ELSE 1 END, id ASC",
            $ids
        );
        $factTracksByCase = [];
        foreach ($trackRows as $row) {
            $cid = (int)$row['case_id'];
            $tid = (int)$row['track_id'];
            $trackType = (string)$row['track_type'];
            $def = trim((string)($row['team_definition'] ?? ''));
            if ($trackType === 'fact') {
                $factTracksByCase[$cid][] = ['id' => $tid, 'definition' => $def];
                continue;
            }
            $grouped[$cid][] = [
                'id' => $tid,
                'code' => self::extractInquiryCode($def, $tid),
                'type' => 'inquiry',
                'track_type' => $trackType,
                'definition' => $def,
            ];
        }

        // Fallback for legacy cases that only have a fact track in uat_tracks without a dossier record.
        foreach ($factTracksByCase as $cid => $tracks) {
            if (!isset($grouped[$cid])) {
                foreach ($tracks as $track) {
                    $grouped[$cid][] = [
                        'id' => $track['id'],
                        'code' => sprintf('INV-%05d', $track['id']),
                        'type' => 'fact_track',
                        'definition' => $track['definition'],
                    ];
                }
            }
        }

        return $grouped;
    }

    private static function extractInquiryCode(string $definition, int $trackId): string
    {
        if ($definition !== '') {
            if (preg_match('/^([A-Za-z0-9_-]+)\s*[·|:\-–—]/u', $definition, $matches) === 1) {
                return $matches[1];
            }
            if (preg_match('/^INQ-[A-Za-z0-9_-]+$/u', $definition) === 1) {
                return $definition;
            }
            return $definition;
        }
        return sprintf('INQ-%05d', $trackId);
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
