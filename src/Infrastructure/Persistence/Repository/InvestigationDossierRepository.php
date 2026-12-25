<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

final class InvestigationDossierRepository extends Repository
{
    /** Menu 2 commander decisions that terminally close an investigation team/item without forwarding to inquiry. */
    public const TERMINAL_COMMANDER_DECISIONS = [
        'ยุติเรื่อง',
        'ไม่อาจดำเนินการทางวินัยต่อไปได้',
    ];

    public function find(int $id): ?array
    {
        return $this->row('SELECT * FROM uat_investigation_dossiers WHERE id=?', [$id]);
    }

    public function findByCode(string $code): ?array
    {
        return $this->row('SELECT * FROM uat_investigation_dossiers WHERE dossier_code=?', [$code]);
    }

    public function all(): array
    {
        return $this->rows('SELECT * FROM uat_investigation_dossiers ORDER BY id DESC');
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM uat_investigation_dossiers WHERE id=?', [$id]);
    }

    public function hasOtherDossierForCase(int $caseId, int $excludeDossierId): bool
    {
        return (bool)$this->execute(
            'SELECT EXISTS(SELECT 1 FROM uat_investigation_dossier_cases WHERE case_id=? AND dossier_id<>?)',
            [$caseId, $excludeDossierId]
        )->fetchColumn();
    }

    /**
     * Returns true when the dossier has already been terminated ("ยุติเรื่อง" / closed)
     * or forwarded to Menu 3 (disciplinary inquiry / discipline stage).
     */
    public function isLockedFromModification(int $dossierId): bool
    {
        $status = $this->lifecycleStatus($dossierId);
        return $status['is_forwarded'] || $status['is_closed'];
    }

    /**
     * Determine whether a dossier has been forwarded to inquiry (Menu 3) or closed/terminated,
     * along with relevant linked case & inquiry dates for duration calculation.
     *
     * @return array{
     *   is_forwarded:bool,
     *   is_closed:bool,
     *   earliest_case_received:string,
     *   latest_case_closed:string,
     *   earliest_inquiry_date:string
     * }
     */
    public function lifecycleStatus(int $dossierId): array
    {
        $caseSummary = $this->row(
            "SELECT
                MAX(CASE WHEN m.stage = 'discipline' OR EXISTS (
                    SELECT 1 FROM uat_tracks t WHERE t.case_id = dc.case_id AND t.track_type <> 'fact'
                ) THEN 1 ELSE 0 END) AS is_forwarded,
                MAX(CASE WHEN m.stage = 'closed' THEN 1 ELSE 0 END) AS is_case_closed,
                MIN(NULLIF(m.received_date, '')) AS earliest_received,
                MAX(NULLIF(m.closed_at, '')) AS latest_closed
             FROM uat_investigation_dossier_cases dc
             LEFT JOIN uat_case_meta m ON m.case_id = dc.case_id
             WHERE dc.dossier_id = ?",
            [$dossierId]
        ) ?: [];

        $dossierRow = $this->find($dossierId);
        $actionType = (string)($dossierRow['action_type'] ?? 'conduct');

        $inquiryDateRow = $this->row(
            "SELECT
                MIN(NULLIF(o.order_date, '')) AS earliest_order_date,
                MIN(NULLIF(t.start_date, '')) AS earliest_start_date,
                MIN(NULLIF(SUBSTR(t.created_at, 1, 10), '')) AS earliest_created_date
             FROM uat_investigation_dossier_cases dc
             JOIN uat_tracks t ON t.case_id = dc.case_id AND t.track_type <> 'fact'
             LEFT JOIN uat_committee_orders o ON o.track_id = t.id AND o.event_type = 'appoint'
             WHERE dc.dossier_id = ?",
            [$dossierId]
        ) ?: [];

        $isForwarded = (bool)($caseSummary['is_forwarded'] ?? false);
        $allTeamsClosed = $actionType !== 'skip' && $this->areAllTeamsTerminallyClosed($dossierId);
        $isClosed = !$isForwarded && ((bool)($caseSummary['is_case_closed'] ?? false) || $allTeamsClosed);

        $inquiryDate = trim((string)(
            ($inquiryDateRow['earliest_order_date'] ?? '')
            ?: ($inquiryDateRow['earliest_start_date'] ?? '')
            ?: ($inquiryDateRow['earliest_created_date'] ?? '')
        ));

        return [
            'is_forwarded' => $isForwarded,
            'is_closed' => $isClosed,
            'earliest_case_received' => trim((string)($caseSummary['earliest_received'] ?? '')),
            'latest_case_closed' => trim((string)($caseSummary['latest_closed'] ?? '')),
            'earliest_inquiry_date' => $inquiryDate,
        ];
    }

    /**
     * Returns true iff the dossier has >= 1 team and EVERY team is terminally closed
     * ('ยุติเรื่อง' or 'ไม่อาจดำเนินการทางวินัยต่อไปได้'). Prevents prematurely closing
     * a multi-team dossier when only 1 of N teams is closed while another remains active.
     */
    public function areAllTeamsTerminallyClosed(int $dossierId): bool
    {
        $teams = $this->rows('SELECT id FROM uat_investigation_teams WHERE dossier_id=?', [$dossierId]);
        if ($teams === []) {
            return false;
        }
        foreach ($teams as $team) {
            if (!self::isTeamResultTerminallyClosed($this->loadTeamResult((int)$team['id']))) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string,mixed> $result */
    public static function isTeamResultTerminallyClosed(array $result): bool
    {
        if (empty($result['has_result'])) {
            return false;
        }
        $cmd = trim((string)($result['commander_decision'] ?? ''));
        $items = is_array($result['items'] ?? null) ? $result['items'] : [];

        if ($items !== []) {
            if ($cmd !== '' && !in_array($cmd, self::TERMINAL_COMMANDER_DECISIONS, true)) {
                return false;
            }
            foreach ($items as $item) {
                $itemCmd = trim((string)($item['commander_decision'] ?? ''));
                if (!in_array($itemCmd, self::TERMINAL_COMMANDER_DECISIONS, true)) {
                    return false;
                }
            }
            return true;
        }

        return in_array($cmd, self::TERMINAL_COMMANDER_DECISIONS, true);
    }

    public function nextSequence(): int
    {
        return (int)$this->execute('SELECT COALESCE(MAX(id), 0) + 1 FROM uat_investigation_dossiers')->fetchColumn();
    }

    /** @return list<int> */
    public function linkedCaseIds(int $dossierId): array
    {
        $rows = $this->rows('SELECT case_id FROM uat_investigation_dossier_cases WHERE dossier_id=? ORDER BY case_id', [$dossierId]);
        return array_map(static fn (array $r): int => (int)$r['case_id'], $rows);
    }

    public function linkedCases(int $dossierId): array
    {
        return $this->rows(
            "SELECT c.id, c.เลขที่สำนวน, c.created_at,
                COALESCE(NULLIF(m.responsible_unit,''), c.หน่วยงานต้นเรื่อง, '') AS unit,
                COALESCE(NULLIF(m.stage,''), 'case_info') AS stage,
                COALESCE(m.case_type,'') AS case_type,
                COALESCE(m.preliminary_allegation,'') AS preliminary_allegation
             FROM uat_investigation_dossier_cases dc
             JOIN cases c ON c.id = dc.case_id
             LEFT JOIN uat_case_meta m ON m.case_id = c.id
             WHERE dc.dossier_id=?
             ORDER BY c.id",
            [$dossierId]
        );
    }

    public function suspects(int $dossierId): array
    {
        return $this->rows(
            'SELECT * FROM uat_investigation_suspects WHERE dossier_id=? ORDER BY sequence_no, id',
            [$dossierId]
        );
    }

    public function activityLogs(int $dossierId): array
    {
        return $this->rows(
            'SELECT * FROM uat_investigation_activity_logs WHERE dossier_id=? ORDER BY id ASC',
            [$dossierId]
        );
    }

    public function actionRounds(int $dossierId): array
    {
        return $this->rows(
            'SELECT * FROM uat_investigation_action_rounds WHERE dossier_id=? ORDER BY round_no ASC, id ASC',
            [$dossierId]
        );
    }

    public function latestActionRound(int $dossierId): ?array
    {
        return $this->row(
            'SELECT * FROM uat_investigation_action_rounds WHERE dossier_id=? ORDER BY round_no DESC, id DESC LIMIT 1',
            [$dossierId]
        );
    }

    public function findActionRound(int $dossierId, int $roundNo): ?array
    {
        return $this->row(
            'SELECT * FROM uat_investigation_action_rounds WHERE dossier_id=? AND round_no=?',
            [$dossierId, $roundNo]
        );
    }

    public function updateBasicAndSuspectInfo(int $id, array $data, string $now): void
    {
        $this->execute(
            'UPDATE uat_investigation_dossiers SET
                dossier_code=?, dossier_type=?, dossier_type_other=?, suspect_mode=?, updated_at=?
             WHERE id=?',
            [
                $data['dossier_code'],
                $data['dossier_type'],
                $data['dossier_type_other'],
                $data['suspect_mode'],
                $now,
                $id,
            ]
        );
    }

    public function createActionRound(int $dossierId, int $roundNo, array $data, string $actorId, string $actorName, string $now): int
    {
        $this->execute(
            'INSERT INTO uat_investigation_action_rounds(
                dossier_id, round_no, action_type, investigation_method,
                action_start_date, action_remarks, order_number, order_date,
                chair_acknowledged_date, first_meeting_date, duration_days,
                count_start_date, due_date, skip_reason_category, skip_reason_detail,
                skip_reference_doc, report_status, actor_id, actor_name, created_at, updated_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $dossierId,
                $roundNo,
                $data['action_type'],
                $data['investigation_method'],
                $data['action_start_date'],
                $data['action_remarks'],
                $data['order_number'],
                $data['order_date'],
                $data['chair_acknowledged_date'],
                $data['first_meeting_date'],
                $data['duration_days'],
                $data['count_start_date'],
                $data['due_date'],
                $data['skip_reason_category'],
                $data['skip_reason_detail'],
                $data['skip_reference_doc'],
                'in_progress',
                $actorId,
                $actorName,
                $now,
                $now,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function updateActionRoundDetails(int $roundId, array $data, string $now): void
    {
        $this->execute(
            'UPDATE uat_investigation_action_rounds SET
                action_start_date=?, action_remarks=?, order_number=?, order_date=?,
                chair_acknowledged_date=?, first_meeting_date=?, duration_days=?,
                count_start_date=?, due_date=?, skip_reason_category=?, skip_reason_detail=?,
                skip_reference_doc=?, updated_at=?
             WHERE id=?',
            [
                $data['action_start_date'],
                $data['action_remarks'],
                $data['order_number'],
                $data['order_date'],
                $data['chair_acknowledged_date'],
                $data['first_meeting_date'],
                $data['duration_days'],
                $data['count_start_date'],
                $data['due_date'],
                $data['skip_reason_category'],
                $data['skip_reason_detail'],
                $data['skip_reference_doc'],
                $now,
                $roundId,
            ]
        );
    }

    public function recordRoundReport(
        int $roundId,
        string $reportDate,
        string $reportOutcome,
        string $reportDocNumber,
        string $reportSummary,
        string $actorId,
        string $actorName,
        string $now,
    ): void {
        $this->execute(
            'UPDATE uat_investigation_action_rounds SET
                report_status=?, report_date=?, report_outcome=?, report_doc_number=?, report_summary=?,
                reported_at=?, reported_by_id=?, reported_by_name=?, updated_at=?
             WHERE id=?',
            [
                'reported',
                $reportDate,
                $reportOutcome,
                $reportDocNumber,
                $reportSummary,
                $now,
                $actorId,
                $actorName,
                $now,
                $roundId,
            ]
        );
    }

    public function create(array $data, string $actorId, string $actorName, string $now): int
    {
        $this->execute(
            'INSERT INTO uat_investigation_dossiers(
                dossier_code, dossier_definition, dossier_type, dossier_type_other, suspect_mode,
                action_type, investigation_method, action_start_date, action_remarks,
                order_number, order_date, chair_acknowledged_date, first_meeting_date,
                duration_days, count_start_date, due_date,
                skip_reason_category, skip_reason_detail, skip_reference_doc,
                created_by_id, created_by_name, created_at, updated_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $data['dossier_code'],
                $data['dossier_definition'] ?? '',
                $data['dossier_type'],
                $data['dossier_type_other'],
                $data['suspect_mode'],
                $data['action_type'],
                $data['investigation_method'],
                $data['action_start_date'],
                $data['action_remarks'],
                $data['order_number'],
                $data['order_date'],
                $data['chair_acknowledged_date'],
                $data['first_meeting_date'],
                $data['duration_days'],
                $data['count_start_date'],
                $data['due_date'],
                $data['skip_reason_category'],
                $data['skip_reason_detail'],
                $data['skip_reference_doc'],
                $actorId,
                $actorName,
                $now,
                $now,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, array $data, string $now): void
    {
        $this->execute(
            'UPDATE uat_investigation_dossiers SET
                dossier_code=?, dossier_definition=?, dossier_type=?, dossier_type_other=?, suspect_mode=?,
                action_type=?, investigation_method=?, action_start_date=?, action_remarks=?,
                order_number=?, order_date=?, chair_acknowledged_date=?, first_meeting_date=?,
                duration_days=?, count_start_date=?, due_date=?,
                skip_reason_category=?, skip_reason_detail=?, skip_reference_doc=?,
                updated_at=?
             WHERE id=?',
            [
                $data['dossier_code'],
                $data['dossier_definition'] ?? '',
                $data['dossier_type'],
                $data['dossier_type_other'],
                $data['suspect_mode'],
                $data['action_type'],
                $data['investigation_method'],
                $data['action_start_date'],
                $data['action_remarks'],
                $data['order_number'],
                $data['order_date'],
                $data['chair_acknowledged_date'],
                $data['first_meeting_date'],
                $data['duration_days'],
                $data['count_start_date'],
                $data['due_date'],
                $data['skip_reason_category'],
                $data['skip_reason_detail'],
                $data['skip_reference_doc'],
                $now,
                $id,
            ]
        );
    }

    /** @param list<int> $caseIds */
    public function syncCases(int $dossierId, array $caseIds): void
    {
        $this->execute('DELETE FROM uat_investigation_dossier_cases WHERE dossier_id=?', [$dossierId]);
        foreach ($caseIds as $caseId) {
            $this->execute(
                'INSERT OR IGNORE INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES(?,?)',
                [$dossierId, $caseId]
            );
        }
    }

    /**
     * Synchronize the dossier's suspect list while preserving IDs for existing suspects.
     *
     * @param list<array{id:?int,alias_name:string,personnel_type:string,other_personnel_type:string,other_agency_name:string,current_status:string,remarks:string,in_investigation_scope:bool}> $suspects
     * @return list<array<string,mixed>>
     */
    public function syncSuspects(int $dossierId, array $suspects, string $now): array
    {
        $existing = [];
        foreach ($this->suspects($dossierId) as $row) {
            $existing[(int)$row['id']] = $row;
        }

        $keepIds = [];
        foreach ($suspects as $item) {
            if ($item['id'] !== null && isset($existing[$item['id']])) {
                $keepIds[] = $item['id'];
            }
        }

        // Remove suspects no longer present, and temporarily offset sequence_no on kept rows to avoid UNIQUE collisions.
        foreach (array_keys($existing) as $existingId) {
            if (!in_array($existingId, $keepIds, true)) {
                $this->execute('DELETE FROM uat_investigation_suspects WHERE id=? AND dossier_id=?', [$existingId, $dossierId]);
            }
        }
        if ($keepIds !== []) {
            $this->execute(
                'UPDATE uat_investigation_suspects SET sequence_no = sequence_no + 100000 WHERE dossier_id=?',
                [$dossierId]
            );
        }

        $sequence = 0;
        foreach ($suspects as $item) {
            ++$sequence;
            $scope = $item['in_investigation_scope'] ? 1 : 0;
            if ($item['id'] !== null && isset($existing[$item['id']])) {
                $this->execute(
                    'UPDATE uat_investigation_suspects
                     SET sequence_no=?, alias_name=?, personnel_type=?, other_personnel_type=?, other_agency_name=?, current_status=?, remarks=?, in_investigation_scope=?, updated_at=?
                     WHERE id=? AND dossier_id=?',
                    [
                        $sequence,
                        $item['alias_name'],
                        $item['personnel_type'],
                        $item['other_personnel_type'],
                        $item['other_agency_name'],
                        $item['current_status'],
                        $item['remarks'],
                        $scope,
                        $now,
                        $item['id'],
                        $dossierId,
                    ]
                );
            } else {
                $this->execute(
                    'INSERT INTO uat_investigation_suspects(dossier_id, sequence_no, alias_name, personnel_type, other_personnel_type, other_agency_name, current_status, remarks, in_investigation_scope, created_at, updated_at)
                     VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $dossierId,
                        $sequence,
                        $item['alias_name'],
                        $item['personnel_type'],
                        $item['other_personnel_type'],
                        $item['other_agency_name'],
                        $item['current_status'],
                        $item['remarks'],
                        $scope,
                        $now,
                        $now,
                    ]
                );
            }
        }

        return $this->suspects($dossierId);
    }

    /** Append-only immutable audit timeline event. */
    public function appendActivityLog(
        int $dossierId,
        string $eventType,
        string $eventLabel,
        string $description,
        array $metadata,
        string $actorId,
        string $actorName,
        string $occurredAt,
    ): int {
        $this->execute(
            'INSERT INTO uat_investigation_activity_logs(dossier_id, event_type, event_label, description, metadata_json, actor_id, actor_name, occurred_at)
             VALUES(?,?,?,?,?,?,?,?)',
            [
                $dossierId,
                $eventType,
                $eventLabel,
                $description,
                json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $actorId,
                $actorName,
                $occurredAt,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    /**
     * Load all investigation teams for a dossier, including nested extensions, assigned suspect IDs,
     * team result reporting (Part 1 & Part 2), and cumulative summary fields.
     *
     * @return list<array<string,mixed>>
     */
    public function teamsWithDetails(int $dossierId): array
    {
        $teams = $this->rows(
            'SELECT * FROM uat_investigation_teams WHERE dossier_id=? ORDER BY team_no ASC, id ASC',
            [$dossierId]
        );

        foreach ($teams as $i => $team) {
            $teamId = (int)$team['id'];
            $extensions = $this->rows(
                'SELECT * FROM uat_investigation_team_extensions WHERE team_id=? ORDER BY extension_no ASC, id ASC',
                [$teamId]
            );
            $assignedRows = $this->rows(
                'SELECT suspect_id FROM uat_investigation_team_suspects WHERE team_id=? ORDER BY suspect_id ASC',
                [$teamId]
            );
            $assignedIds = array_map(static fn (array $r): int => (int)$r['suspect_id'], $assignedRows);
            $result = $this->loadTeamResult($teamId);

            $extDays = 0;
            $effectiveDue = (string)($team['due_date'] ?? '');
            foreach ($extensions as $ext) {
                $extDays += (int)($ext['additional_days'] ?? 0);
                if (($ext['new_due_date'] ?? '') !== '') {
                    $effectiveDue = (string)$ext['new_due_date'];
                }
            }
            $baseDays = (int)($team['duration_days'] ?? 0);
            $def = trim((string)($team['team_definition'] ?? ''));

            $teams[$i]['extensions'] = $extensions;
            $teams[$i]['assigned_suspect_ids'] = $assignedIds;
            $teams[$i]['result'] = $result;
            $teams[$i]['has_result'] = (bool)$result['has_result'];
            $teams[$i]['extension_days_total'] = $extDays;
            $teams[$i]['total_cumulative_days'] = $baseDays + $extDays;
            $teams[$i]['effective_due_date'] = $effectiveDue;
            $teams[$i]['display_title'] = $def !== ''
                ? sprintf('ชุดสืบสวนที่ %d : %s', (int)$team['team_no'], $def)
                : sprintf('ชุดสืบสวนที่ %d', (int)$team['team_no']);
        }

        return $teams;
    }

    /** Load Part 1 & Part 2 result reporting data for a single investigation team. */
    public function loadTeamResult(int $teamId): array
    {
        $row = $this->row('SELECT * FROM uat_investigation_team_results WHERE team_id=?', [$teamId]);
        $itemRows = $this->rows(
            'SELECT * FROM uat_investigation_team_result_items WHERE team_id=? ORDER BY item_no ASC, id ASC',
            [$teamId]
        );

        $items = [];
        foreach ($itemRows as $itemRow) {
            $itemId = (int)$itemRow['id'];
            $suspectRows = $this->rows(
                'SELECT suspect_id FROM uat_investigation_team_result_item_suspects WHERE result_item_id=? ORDER BY suspect_id ASC',
                [$itemId]
            );
            $suspectIds = array_map(static fn (array $r): int => (int)$r['suspect_id'], $suspectRows);
            $items[] = [
                'id' => $itemId,
                'item_no' => (int)$itemRow['item_no'],
                'report_outcome' => (string)$itemRow['report_outcome'],
                'report_outcome_other' => (string)$itemRow['report_outcome_other'],
                'commander_decision' => (string)$itemRow['commander_decision'],
                'commander_decision_other' => (string)$itemRow['commander_decision_other'],
                'suspect_ids' => $suspectIds,
                'suspect_keys' => array_map(static fn (int $sid): string => 'id_' . $sid, $suspectIds),
            ];
        }

        if ($row === null && $items === []) {
            return self::emptyTeamResult();
        }

        return [
            'has_result' => true,
            'report_doc_number' => (string)($row['report_doc_number'] ?? ''),
            'report_doc_date' => (string)($row['report_doc_date'] ?? ''),
            'report_outcome' => (string)($row['report_outcome'] ?? ''),
            'report_outcome_other' => (string)($row['report_outcome_other'] ?? ''),
            'report_severity' => (string)($row['report_severity'] ?? ''),
            'submission_doc_number' => (string)($row['submission_doc_number'] ?? ''),
            'submission_doc_date' => (string)($row['submission_doc_date'] ?? ''),
            'directive_doc_number' => (string)($row['directive_doc_number'] ?? ''),
            'directive_date' => (string)($row['directive_date'] ?? ''),
            'commander_decision' => (string)($row['commander_decision'] ?? ''),
            'commander_decision_other' => (string)($row['commander_decision_other'] ?? ''),
            'items' => $items,
            'updated_at' => (string)($row['updated_at'] ?? ''),
        ];
    }

    public static function emptyTeamResult(): array
    {
        return [
            'has_result' => false,
            'report_doc_number' => '',
            'report_doc_date' => '',
            'report_outcome' => '',
            'report_outcome_other' => '',
            'report_severity' => '',
            'submission_doc_number' => '',
            'submission_doc_date' => '',
            'directive_doc_number' => '',
            'directive_date' => '',
            'commander_decision' => '',
            'commander_decision_other' => '',
            'items' => [],
            'updated_at' => '',
        ];
    }

    /**
     * Synchronize Level 1 teams, per-team types, assigned suspects, team result reporting, and Level 2 time extensions.
     *
     * @param list<array<string,mixed>> $teams
     * @param array<string,int> $clientKeyToSuspectId
     * @return list<array<string,mixed>>
     */
    public function syncTeams(
        int $dossierId,
        array $teams,
        array $clientKeyToSuspectId,
        string $actorId,
        string $actorName,
        string $now,
    ): array {
        $existingTeams = [];
        foreach ($this->rows('SELECT * FROM uat_investigation_teams WHERE dossier_id=?', [$dossierId]) as $row) {
            $existingTeams[(int)$row['id']] = $row;
        }

        $keepTeamIds = [];
        foreach ($teams as $team) {
            if (($team['id'] ?? null) !== null && isset($existingTeams[(int)$team['id']])) {
                $keepTeamIds[] = (int)$team['id'];
            }
        }

        foreach (array_keys($existingTeams) as $oldId) {
            if (!in_array($oldId, $keepTeamIds, true)) {
                $this->execute('DELETE FROM uat_investigation_teams WHERE id=? AND dossier_id=?', [$oldId, $dossierId]);
            }
        }
        if ($keepTeamIds !== []) {
            $this->execute('UPDATE uat_investigation_teams SET team_no = team_no + 100000 WHERE dossier_id=?', [$dossierId]);
        }

        $teamNo = 0;
        foreach ($teams as $team) {
            ++$teamNo;
            $existingId = ($team['id'] ?? null) !== null && isset($existingTeams[(int)$team['id']]) ? (int)$team['id'] : null;

            if ($existingId !== null) {
                $this->execute(
                    'UPDATE uat_investigation_teams SET
                        team_no=?, team_definition=?, dossier_type=?, dossier_type_other=?, investigation_method=?,
                        action_start_date=?, action_remarks=?, order_number=?, order_date=?,
                        chair_acknowledged_date=?, first_meeting_date=?, duration_days=?,
                        count_start_date=?, due_date=?, updated_at=?
                     WHERE id=? AND dossier_id=?',
                    [
                        $teamNo,
                        $team['team_definition'],
                        $team['dossier_type'] ?? '',
                        $team['dossier_type_other'] ?? '',
                        $team['investigation_method'],
                        $team['action_start_date'],
                        $team['action_remarks'],
                        $team['order_number'],
                        $team['order_date'],
                        $team['chair_acknowledged_date'],
                        $team['first_meeting_date'],
                        $team['duration_days'],
                        $team['count_start_date'],
                        $team['due_date'],
                        $now,
                        $existingId,
                        $dossierId,
                    ]
                );
                $teamId = $existingId;
            } else {
                $this->execute(
                    'INSERT INTO uat_investigation_teams(
                        dossier_id, team_no, team_definition, dossier_type, dossier_type_other, investigation_method,
                        action_start_date, action_remarks, order_number, order_date,
                        chair_acknowledged_date, first_meeting_date, duration_days,
                        count_start_date, due_date, actor_id, actor_name, created_at, updated_at
                     ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $dossierId,
                        $teamNo,
                        $team['team_definition'],
                        $team['dossier_type'] ?? '',
                        $team['dossier_type_other'] ?? '',
                        $team['investigation_method'],
                        $team['action_start_date'],
                        $team['action_remarks'],
                        $team['order_number'],
                        $team['order_date'],
                        $team['chair_acknowledged_date'],
                        $team['first_meeting_date'],
                        $team['duration_days'],
                        $team['count_start_date'],
                        $team['due_date'],
                        $actorId,
                        $actorName,
                        $now,
                        $now,
                    ]
                );
                $teamId = (int)$this->db->lastInsertId();
            }

            // Sync assigned suspects for this team
            $this->execute('DELETE FROM uat_investigation_team_suspects WHERE team_id=?', [$teamId]);
            $assignedIds = [];
            if ($clientKeyToSuspectId !== []) {
                if (!empty($team['target_suspect_keys_submitted'])) {
                    foreach ($team['target_suspect_keys'] as $key) {
                        if (isset($clientKeyToSuspectId[$key])) {
                            $assignedIds[$clientKeyToSuspectId[$key]] = $clientKeyToSuspectId[$key];
                        } elseif (ctype_digit($key) && in_array((int)$key, $clientKeyToSuspectId, true)) {
                            $assignedIds[(int)$key] = (int)$key;
                        }
                    }
                } else {
                    foreach ($clientKeyToSuspectId as $sid) {
                        $assignedIds[$sid] = $sid;
                    }
                }
            }
            foreach ($assignedIds as $sid) {
                $this->execute(
                    'INSERT OR IGNORE INTO uat_investigation_team_suspects(team_id, suspect_id) VALUES(?,?)',
                    [$teamId, $sid]
                );
            }

            // Sync Result Reporting (Part 1 & Part 2) for this team
            $this->syncTeamResult($teamId, $team['result'] ?? self::emptyTeamResult(), $clientKeyToSuspectId, $actorId, $actorName, $now);

            // Sync Level 2 extensions for this team
            $this->syncTeamExtensions($teamId, $team['extensions'] ?? [], $actorId, $actorName, $now);
        }

        return $this->teamsWithDetails($dossierId);
    }

    /** @param array<string,int> $clientKeyToSuspectId */
    private function syncTeamResult(
        int $teamId,
        array $result,
        array $clientKeyToSuspectId,
        string $actorId,
        string $actorName,
        string $now,
    ): void {
        if (empty($result['has_result'])) {
            $this->execute('DELETE FROM uat_investigation_team_results WHERE team_id=?', [$teamId]);
            $this->execute('DELETE FROM uat_investigation_team_result_items WHERE team_id=?', [$teamId]);
            return;
        }

        $existing = $this->row('SELECT id FROM uat_investigation_team_results WHERE team_id=?', [$teamId]);
        if ($existing !== null) {
            $this->execute(
                'UPDATE uat_investigation_team_results SET
                    report_doc_number=?, report_doc_date=?, report_outcome=?, report_outcome_other=?, report_severity=?,
                    submission_doc_number=?, submission_doc_date=?, directive_doc_number=?, directive_date=?,
                    commander_decision=?, commander_decision_other=?, actor_id=?, actor_name=?, updated_at=?
                 WHERE team_id=?',
                [
                    $result['report_doc_number'] ?? '',
                    $result['report_doc_date'] ?? '',
                    $result['report_outcome'] ?? '',
                    $result['report_outcome_other'] ?? '',
                    $result['report_severity'] ?? '',
                    $result['submission_doc_number'] ?? '',
                    $result['submission_doc_date'] ?? '',
                    $result['directive_doc_number'] ?? '',
                    $result['directive_date'] ?? '',
                    $result['commander_decision'] ?? '',
                    $result['commander_decision_other'] ?? '',
                    $actorId,
                    $actorName,
                    $now,
                    $teamId,
                ]
            );
        } else {
            $this->execute(
                'INSERT INTO uat_investigation_team_results(
                    team_id, report_doc_number, report_doc_date, report_outcome, report_outcome_other, report_severity,
                    submission_doc_number, submission_doc_date, directive_doc_number, directive_date,
                    commander_decision, commander_decision_other, actor_id, actor_name, created_at, updated_at
                 ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $teamId,
                    $result['report_doc_number'] ?? '',
                    $result['report_doc_date'] ?? '',
                    $result['report_outcome'] ?? '',
                    $result['report_outcome_other'] ?? '',
                    $result['report_severity'] ?? '',
                    $result['submission_doc_number'] ?? '',
                    $result['submission_doc_date'] ?? '',
                    $result['directive_doc_number'] ?? '',
                    $result['directive_date'] ?? '',
                    $result['commander_decision'] ?? '',
                    $result['commander_decision_other'] ?? '',
                    $actorId,
                    $actorName,
                    $now,
                    $now,
                ]
            );
        }

        // Replace Part 2 items cleanly (CASCADE deletes child suspect links)
        $this->execute('DELETE FROM uat_investigation_team_result_items WHERE team_id=?', [$teamId]);
        $itemNo = 0;
        foreach ($result['items'] ?? [] as $item) {
            ++$itemNo;
            $this->execute(
                'INSERT INTO uat_investigation_team_result_items(
                    team_id, item_no, report_outcome, report_outcome_other, commander_decision, commander_decision_other, created_at, updated_at
                 ) VALUES (?,?,?,?,?,?,?,?)',
                [
                    $teamId,
                    $itemNo,
                    $item['report_outcome'] ?? '',
                    $item['report_outcome_other'] ?? '',
                    $item['commander_decision'] ?? '',
                    $item['commander_decision_other'] ?? '',
                    $now,
                    $now,
                ]
            );
            $itemId = (int)$this->db->lastInsertId();

            $boundIds = [];
            foreach ($item['suspect_keys'] ?? [] as $key) {
                $k = trim((string)$key);
                if ($k === '') {
                    continue;
                }
                if (isset($clientKeyToSuspectId[$k])) {
                    $boundIds[$clientKeyToSuspectId[$k]] = $clientKeyToSuspectId[$k];
                } elseif (ctype_digit($k) && in_array((int)$k, $clientKeyToSuspectId, true)) {
                    $boundIds[(int)$k] = (int)$k;
                }
            }
            foreach ($boundIds as $sid) {
                $this->execute(
                    'INSERT OR IGNORE INTO uat_investigation_team_result_item_suspects(result_item_id, suspect_id) VALUES(?,?)',
                    [$itemId, $sid]
                );
            }
        }
    }

    /** @param list<array<string,mixed>> $extensions */
    private function syncTeamExtensions(int $teamId, array $extensions, string $actorId, string $actorName, string $now): void
    {
        $existingExt = [];
        foreach ($this->rows('SELECT * FROM uat_investigation_team_extensions WHERE team_id=?', [$teamId]) as $row) {
            $existingExt[(int)$row['id']] = $row;
        }

        $keepExtIds = [];
        foreach ($extensions as $ext) {
            if (($ext['id'] ?? null) !== null && isset($existingExt[(int)$ext['id']])) {
                $keepExtIds[] = (int)$ext['id'];
            }
        }

        foreach (array_keys($existingExt) as $oldExtId) {
            if (!in_array($oldExtId, $keepExtIds, true)) {
                $this->execute('DELETE FROM uat_investigation_team_extensions WHERE id=? AND team_id=?', [$oldExtId, $teamId]);
            }
        }
        if ($keepExtIds !== []) {
            $this->execute('UPDATE uat_investigation_team_extensions SET extension_no = extension_no + 100000 WHERE team_id=?', [$teamId]);
        }

        $extNo = 0;
        foreach ($extensions as $ext) {
            ++$extNo;
            $existingId = ($ext['id'] ?? null) !== null && isset($existingExt[(int)$ext['id']]) ? (int)$ext['id'] : null;
            if ($existingId !== null) {
                $this->execute(
                    'UPDATE uat_investigation_team_extensions SET
                        extension_no=?, approval_doc_number=?, approval_date=?, additional_days=?, new_due_date=?, reason=?, updated_at=?
                     WHERE id=? AND team_id=?',
                    [
                        $extNo,
                        $ext['approval_doc_number'],
                        $ext['approval_date'],
                        $ext['additional_days'],
                        $ext['new_due_date'],
                        $ext['reason'],
                        $now,
                        $existingId,
                        $teamId,
                    ]
                );
            } else {
                $this->execute(
                    'INSERT INTO uat_investigation_team_extensions(
                        team_id, extension_no, approval_doc_number, approval_date, additional_days, new_due_date, reason,
                        actor_id, actor_name, created_at, updated_at
                     ) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $teamId,
                        $extNo,
                        $ext['approval_doc_number'],
                        $ext['approval_date'],
                        $ext['additional_days'],
                        $ext['new_due_date'],
                        $ext['reason'],
                        $actorId,
                        $actorName,
                        $now,
                        $now,
                    ]
                );
            }
        }
    }
}
