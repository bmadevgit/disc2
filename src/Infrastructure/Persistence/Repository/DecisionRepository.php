<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repository;

final class DecisionRepository extends Repository
{
    public function currentForCase(int $caseId): array
    {
        return $this->rows("SELECT s.*,d.*,s.id AS form_subject_id,t.track_type,t.id AS current_track_id FROM uat_subjects s
            JOIN uat_tracks t ON t.id=(SELECT t2.id FROM uat_tracks t2 JOIN uat_track_subjects ts ON ts.track_id=t2.id
                WHERE t2.case_id=s.case_id AND ts.subject_id=s.id AND ts.ended_at IS NULL AND t2.track_type<>'fact'
                ORDER BY t2.track_type='discipline_serious' DESC,t2.id DESC LIMIT 1)
            LEFT JOIN uat_decisions d ON d.subject_id=s.id AND d.track_id=t.id
            WHERE s.case_id=? AND s.active=1 ORDER BY s.sequence_no,s.id", [$caseId]);
    }

    public function forTrack(int $trackId, int $subjectId): array
    {
        return $this->rows('SELECT * FROM uat_decisions WHERE track_id=? AND subject_id=?', [$trackId, $subjectId]);
    }

    public function reports(int $decisionId): array
    {
        return $this->rows('SELECT * FROM uat_kk_reports WHERE decision_id=? ORDER BY sequence_no', [$decisionId]);
    }

    public function forSnapshot(int $caseId, int $trackId, string $route, ?int $subjectId = null): array
    {
        $sql = 'SELECT * FROM uat_decisions WHERE case_id=? AND (track_id=? OR (track_id IS NULL AND route_type=?))';
        $params = [$caseId, $trackId, $route];
        if ($subjectId !== null) {
            $sql .= ' AND subject_id=?';
            $params[] = $subjectId;
        }
        $decisions = $this->rows($sql, $params);
        $bySubject = [];
        foreach ($decisions as $decision) {
            $decision['reports'] = $this->reports($decision['id']);
            $bySubject[$decision['subject_id']][] = $decision;
        }
        return $bySubject;
    }

    public function save(int $caseId, int $trackId, int $subjectId, string $route, array $fields): void
    {
        $this->execute('INSERT INTO uat_decisions(track_id,case_id,subject_id,route_type,report_kk_date,kk_resolution_date,
            kk_resolution,commander_decision,order_number,order_date,finished_date) VALUES(?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(track_id,subject_id) DO UPDATE SET report_kk_date=excluded.report_kk_date,kk_resolution_date=excluded.kk_resolution_date,
            kk_resolution=excluded.kk_resolution,commander_decision=excluded.commander_decision,order_number=excluded.order_number,
            order_date=excluded.order_date,finished_date=excluded.finished_date',
            [$trackId, $caseId, $subjectId, $route, $fields['report_kk_date'], $fields['kk_resolution_date'], $fields['kk_resolution'],
            $fields['commander_decision'], $fields['order_number'], $fields['order_date'], $fields['finished_date']]);
    }

    /**
     * Upsert Agency -> CSC dispatch fields on uat_decisions while preserving existing
     * CSC resolution and penalty order fields, returning the decision row ID.
     */
    public function saveDispatchFields(
        int $caseId,
        int $trackId,
        int $subjectId,
        string $route,
        string $proposalLetterNumber,
        string $reportKkDate,
    ): int {
        $this->execute(
            'INSERT INTO uat_decisions(track_id,case_id,subject_id,route_type,proposal_letter_number,report_kk_date)
             VALUES(?,?,?,?,?,?)
             ON CONFLICT(track_id,subject_id) DO UPDATE SET
                proposal_letter_number=excluded.proposal_letter_number,
                report_kk_date=excluded.report_kk_date',
            [$trackId, $caseId, $subjectId, $route, $proposalLetterNumber, $reportKkDate]
        );
        $row = $this->row('SELECT id FROM uat_decisions WHERE track_id=? AND subject_id=?', [$trackId, $subjectId]);
        return (int)($row['id'] ?? 0);
    }

    public function findByTrackAndSubject(int $trackId, int $subjectId): ?array
    {
        return $this->row('SELECT * FROM uat_decisions WHERE track_id=? AND subject_id=?', [$trackId, $subjectId]);
    }

    private function hasHistoryColumns(): bool
    {
        $cols = $this->rows('PRAGMA table_info(uat_kk_reports)');
        $names = array_column($cols, 'name');
        return in_array('dispatch_letter_number', $names, true)
            && in_array('delivery_channel', $names, true)
            && in_array('recorded_by_name', $names, true);
    }

    /** Upsert the latest CSC receipt/report record in uat_kk_reports for a decision. */
    public function saveLatestReport(
        int $decisionId,
        string $letterNumber,
        string $reportDate,
        string $status,
        string $resolutionDate,
        string $resolutionText,
        string $note,
        string $dispatchLetterNumber = '',
        string $dispatchDate = '',
        string $deliveryChannel = '',
        string $recordedById = '',
        string $recordedByName = '',
    ): void {
        $existing = $this->row(
            'SELECT id, sequence_no FROM uat_kk_reports WHERE decision_id=? ORDER BY sequence_no DESC, id DESC LIMIT 1',
            [$decisionId]
        );
        $hasHistory = $this->hasHistoryColumns();
        if ($existing !== null) {
            if ($hasHistory) {
                $this->execute(
                    'UPDATE uat_kk_reports
                     SET letter_number=?, report_date=?, status=?, resolution_date=?, resolution_text=?, note=?,
                         dispatch_letter_number=?, dispatch_date=?, delivery_channel=?, recorded_by_id=?, recorded_by_name=?
                     WHERE id=?',
                    [
                        $letterNumber,
                        $reportDate,
                        $status,
                        $resolutionDate,
                        $resolutionText,
                        $note,
                        $dispatchLetterNumber,
                        $dispatchDate,
                        $deliveryChannel,
                        $recordedById,
                        $recordedByName,
                        (int)$existing['id'],
                    ]
                );
                return;
            }
            $this->execute(
                'UPDATE uat_kk_reports
                 SET letter_number=?, report_date=?, status=?, resolution_date=?, resolution_text=?, note=?
                 WHERE id=?',
                [$letterNumber, $reportDate, $status, $resolutionDate, $resolutionText, $note, (int)$existing['id']]
            );
            return;
        }
        if ($hasHistory) {
            $this->execute(
                'INSERT INTO uat_kk_reports(
                    decision_id, sequence_no, report_date, letter_number, status, resolution_date, resolution_text, note,
                    dispatch_letter_number, dispatch_date, delivery_channel, recorded_by_id, recorded_by_name
                 ) VALUES(?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $decisionId,
                    $reportDate,
                    $letterNumber,
                    $status,
                    $resolutionDate,
                    $resolutionText,
                    $note,
                    $dispatchLetterNumber,
                    $dispatchDate,
                    $deliveryChannel,
                    $recordedById,
                    $recordedByName,
                ]
            );
            return;
        }
        $this->execute(
            'INSERT INTO uat_kk_reports(decision_id, sequence_no, report_date, letter_number, status, resolution_date, resolution_text, note)
             VALUES(?, 1, ?, ?, ?, ?, ?, ?)',
            [$decisionId, $reportDate, $letterNumber, $status, $resolutionDate, $resolutionText, $note]
        );
    }

    /** Append a new chronological CSC dispatch/receipt entry in uat_kk_reports for a decision. */
    public function appendReport(
        int $decisionId,
        string $letterNumber,
        string $reportDate,
        string $status,
        string $resolutionDate,
        string $resolutionText,
        string $note,
        string $dispatchLetterNumber = '',
        string $dispatchDate = '',
        string $deliveryChannel = '',
        string $recordedById = '',
        string $recordedByName = '',
    ): void {
        $nextSeq = (int)($this->row(
            'SELECT COALESCE(MAX(sequence_no), 0) + 1 AS next_seq FROM uat_kk_reports WHERE decision_id=?',
            [$decisionId]
        )['next_seq'] ?? 1);
        if ($this->hasHistoryColumns()) {
            $this->execute(
                'INSERT INTO uat_kk_reports(
                    decision_id, sequence_no, report_date, letter_number, status, resolution_date, resolution_text, note,
                    dispatch_letter_number, dispatch_date, delivery_channel, recorded_by_id, recorded_by_name
                 ) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $decisionId,
                    $nextSeq,
                    $reportDate,
                    $letterNumber,
                    $status,
                    $resolutionDate,
                    $resolutionText,
                    $note,
                    $dispatchLetterNumber,
                    $dispatchDate,
                    $deliveryChannel,
                    $recordedById,
                    $recordedByName,
                ]
            );
            return;
        }
        $this->execute(
            'INSERT INTO uat_kk_reports(decision_id, sequence_no, report_date, letter_number, status, resolution_date, resolution_text, note)
             VALUES(?, ?, ?, ?, ?, ?, ?, ?)',
            [$decisionId, $nextSeq, $reportDate, $letterNumber, $status, $resolutionDate, $resolutionText, $note]
        );
    }

    /** Update the CSC review stage (waiting_agenda / pending_vote / resolved) on the latest uat_kk_reports row. */
    public function saveReviewStatus(int $decisionId, string $status, string $resolutionDate = '', string $resolutionText = ''): void
    {
        $existing = $this->row(
            'SELECT * FROM uat_kk_reports WHERE decision_id=? ORDER BY sequence_no DESC LIMIT 1',
            [$decisionId]
        );
        if ($existing !== null) {
            $this->execute(
                'UPDATE uat_kk_reports SET status=?, resolution_date=?, resolution_text=? WHERE id=?',
                [
                    $status,
                    $resolutionDate !== '' ? $resolutionDate : (string)($existing['resolution_date'] ?? ''),
                    $resolutionText !== '' ? $resolutionText : (string)($existing['resolution_text'] ?? ''),
                    (int)$existing['id'],
                ]
            );
            return;
        }
        $this->execute(
            'INSERT INTO uat_kk_reports(decision_id, sequence_no, report_date, letter_number, status, resolution_date, resolution_text, note)
             VALUES(?, 1, "", "", ?, ?, ?, "")',
            [$decisionId, $status, $resolutionDate, $resolutionText]
        );
    }
}
