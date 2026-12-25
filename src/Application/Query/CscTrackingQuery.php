<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Domain\Access\CaseScope;
use App\Domain\Workflow\TrackType;
use App\Infrastructure\Persistence\Repository\{CaseRepository, DecisionRepository, TrackRepository};

/**
 * Scoped read models for the two distinct Stage 4 CSC pages:
 * 1) /csc/tracking  (Agency -> CSC Dispatch & Receipt): waiting_dispatch | dispatched | received
 * 2) /csc/penalties (CSC Review -> Resolution -> Final Order): agenda | pending_vote | resolved | finalized
 */
final readonly class CscTrackingQuery
{
    public const DISPATCH_STATUS_LABELS = [
        'waiting_dispatch' => 'รอส่งสำนักงาน ก.ก.',
        'dispatched' => 'ส่งสำนักงาน ก.ก. แล้ว',
        'received' => 'สำนักงาน ก.ก. รับหนังสือแล้ว',
    ];

    public const DELIVERY_CHANNEL_LABELS = [
        'physical' => 'หนังสือและเอกสารตัวจริง',
        'esaraban' => 'ทางระบบอิเล็กทรอนิกส์ e-saraban bma',
        'both' => 'ทั้งสองช่องทาง',
    ];

    public const PENALTY_STAGE_LABELS = [
        'agenda' => 'รอบรรจุเข้า อ.ก.ก. วิสามัญฯ หรือ คกก.',
        'pending_vote' => 'รอมติ อ.ก.ก. วิสามัญฯ หรือ คกก.',
        'resolved' => 'มีมติ',
        'finalized' => 'รายงานผลเรียบร้อย',
    ];

    public function __construct(
        private CaseRepository $cases,
        private DecisionRepository $decisions,
        private TrackRepository $tracks,
    ) {
    }

    /**
     * List all disciplinary CSC records visible to the user's RBAC scope, with both
     * Stage 4A (dispatch_status) and Stage 4B (penalty_stage) computed consistently.
     *
     * @return list<array<string,mixed>>
     */
    public function listVisible(CaseScope $scope): array
    {
        $identity = $scope->canAdminister();
        $visibleCases = $this->cases->visibleTo($scope);
        $caseIds = array_map(static fn (array $c): int => (int)$c['id'], $visibleCases);
        $linkedByCase = $this->cases->linkedDossiersForCases($caseIds);
        $records = [];

        foreach ($visibleCases as $case) {
            $caseId = (int)$case['id'];
            $caseNumber = trim((string)($case['เลขที่สำนวน'] ?? '')) ?: ('#' . $caseId);
            $unit = trim((string)($case['unit'] ?? '')) ?: 'ยังไม่ระบุ';
            $isOwner = $scope->actorId !== '' && ($case['submitted_by_id'] ?? '') !== '' && (string)$case['submitted_by_id'] === $scope->actorId;
            $investigationDossiers = array_values(array_filter(
                $linkedByCase[$caseId] ?? [],
                static fn (array $d): bool => ($d['type'] ?? '') === 'investigation'
            ));
            $investigationCodes = array_values(array_map(
                static fn (array $d): string => (string)$d['code'],
                $investigationDossiers
            ));

            $tracksById = [];
            $disciplineTracks = $this->tracks->disciplineForCase($caseId);
            $trackCountForCase = count($disciplineTracks);
            foreach ($disciplineTracks as $tr) {
                $tracksById[(int)$tr['id']] = $tr;
            }

            foreach ($this->decisions->currentForCase($caseId) as $row) {
                $person = SubjectPresentation::forReader($row, $identity);
                $subjectId = (int)$row['form_subject_id'];
                $trackId = (int)($row['current_track_id'] ?? 0);
                $track = $tracksById[$trackId] ?? null;
                $trackType = (string)($row['track_type'] ?? ($track['track_type'] ?? ''));
                $isSerious = $trackType === TrackType::Serious->value;
                $setNo = (int)($track['set_no'] ?? 1) ?: 1;
                $teamDef = trim((string)($track['team_definition'] ?? ''));
                $inquiryCode = self::resolveInquiryCode($teamDef, $caseNumber, $trackId, $setNo, $trackCountForCase);

                $decisionId = isset($row['id']) && $row['id'] !== null ? (int)$row['id'] : null;
                $reports = $decisionId ? $this->decisions->reports($decisionId) : [];
                $latestReport = $reports !== [] ? $reports[count($reports) - 1] : null;

                $agencyDispatchNumber = trim((string)($latestReport['dispatch_letter_number'] ?? ''))
                    ?: trim((string)($row['proposal_letter_number'] ?? ''));
                $agencyDispatchDate = self::validIsoDate((string)($latestReport['dispatch_date'] ?? ''))
                    ?: self::validIsoDate((string)($row['report_kk_date'] ?? ''));
                $cscReceiptNumber = trim((string)($latestReport['letter_number'] ?? ''));
                $cscReceiptDate = self::validIsoDate((string)($latestReport['report_date'] ?? ''));
                $latestDeliveryChannel = self::normalizeDeliveryChannel((string)($latestReport['delivery_channel'] ?? ''));
                $latestDeliveryChannelLabel = self::deliveryChannelLabel((string)($latestReport['delivery_channel'] ?? ''));
                $reportStatus = trim((string)($latestReport['status'] ?? ''));
                $resolutionDate = self::validIsoDate((string)($row['kk_resolution_date'] ?? ''))
                    ?: self::validIsoDate((string)($latestReport['resolution_date'] ?? ''));
                $resolutionText = trim((string)($row['kk_resolution'] ?? ''))
                    ?: trim((string)($latestReport['resolution_text'] ?? ''));
                $latestNote = trim((string)($latestReport['note'] ?? ''));
                $commanderDecision = trim((string)($row['commander_decision'] ?? ''));
                $orderNumber = trim((string)($row['order_number'] ?? ''));
                $orderDate = self::validIsoDate((string)($row['order_date'] ?? ''));
                $finishedDate = self::validIsoDate((string)($row['finished_date'] ?? ''));

                // Stage 4A (/csc/tracking): Agency -> CSC Dispatch (mutually exclusive)
                $dispatchStatus = self::resolveDispatchStatus(
                    $agencyDispatchNumber,
                    $agencyDispatchDate,
                    $cscReceiptNumber,
                    $cscReceiptDate,
                    $resolutionDate,
                    $resolutionText
                );
                $dispatchPillClass = match ($dispatchStatus) {
                    'received' => 'pill-tone-green',
                    'dispatched' => 'pill-tone-blue',
                    default => 'pill-tone-amber',
                };
                $dispatchStatusSubline = self::buildDispatchStatusSubline(
                    $dispatchStatus,
                    $agencyDispatchNumber,
                    $agencyDispatchDate,
                    $cscReceiptNumber,
                    $cscReceiptDate,
                    $resolutionDate
                );
                $dispatchHistory = self::buildDispatchHistory(
                    $reports,
                    trim((string)($row['proposal_letter_number'] ?? '')),
                    self::validIsoDate((string)($row['report_kk_date'] ?? '')),
                    $resolutionDate,
                    $resolutionText
                );

                // Stage 4B (/csc/penalties): CSC Review -> Resolution -> Final Order (mutually exclusive or null if not yet received/finalized)
                $penaltyStage = self::resolvePenaltyStage(
                    $cscReceiptNumber,
                    $cscReceiptDate,
                    $reportStatus,
                    $resolutionDate,
                    $resolutionText,
                    $commanderDecision,
                    $orderNumber,
                    $finishedDate
                );
                $penaltyPillClass = match ($penaltyStage) {
                    'finalized' => 'pill-tone-green',
                    'resolved' => 'pill-tone-blue',
                    'pending_vote' => 'pill-tone-amber',
                    'agenda' => 'workflow-neutral',
                    default => 'workflow-neutral',
                };
                $commanderDecisionPillClass = match (true) {
                    in_array($commanderDecision, ['ไล่ออก', 'ปลดออก'], true) => 'pill-tone-red',
                    in_array($commanderDecision, ['ยุติเรื่อง', 'ไม่อาจดำเนินการทางวินัย', 'งดโทษ'], true) => 'workflow-neutral',
                    $commanderDecision !== '' => 'pill-tone-amber',
                    default => 'workflow-neutral',
                };

                $severityLabel = $isSerious ? 'วินัยอย่างร้ายแรง' : 'วินัยอย่างไม่ร้ายแรง';
                $dispatchStatusLabel = self::DISPATCH_STATUS_LABELS[$dispatchStatus] ?? $dispatchStatus;
                $searchText = trim(implode(' ', array_filter([
                    $inquiryCode,
                    $caseNumber,
                    implode(' ', $investigationCodes),
                    $severityLabel,
                    $dispatchStatusLabel,
                    $dispatchStatusSubline,
                ], static fn (string $part): bool => $part !== '')));

                $records[] = [
                    'record_key' => $trackId . '_' . $subjectId,
                    'case_id' => $caseId,
                    'case_number' => $caseNumber,
                    'preliminary_allegation' => trim((string)($case['preliminary_allegation'] ?? '')),
                    'unit' => $unit,
                    'track_id' => $trackId,
                    'track_type' => $trackType,
                    'set_no' => $setNo,
                    'inquiry_code' => $inquiryCode,
                    'investigation_dossiers' => $investigationDossiers,
                    'investigation_codes' => $investigationCodes,
                    'search_text' => $searchText,
                    'subject_id' => $subjectId,
                    'subject_label' => $person['label'],
                    'is_serious' => $isSerious,
                    'severity_label' => $severityLabel,
                    'decision_id' => $decisionId,
                    'agency_dispatch_number' => $agencyDispatchNumber,
                    'agency_dispatch_date' => $agencyDispatchDate,
                    'csc_receipt_number' => $cscReceiptNumber,
                    'csc_receipt_date' => $cscReceiptDate,
                    'report_status' => $reportStatus,
                    'report_kk_date' => $agencyDispatchDate,
                    'kk_resolution_date' => $resolutionDate,
                    'kk_resolution' => $resolutionText,
                    'commander_decision' => $commanderDecision,
                    'commander_decision_pill_class' => $commanderDecisionPillClass,
                    'order_number' => $orderNumber,
                    'order_date' => $orderDate,
                    'finished_date' => $finishedDate,
                    'latest_note' => $latestNote,
                    'latest_delivery_channel' => $latestDeliveryChannel,
                    'latest_delivery_channel_label' => $latestDeliveryChannelLabel,
                    'reports' => $reports,
                    'dispatch_history' => $dispatchHistory,
                    'dispatch_status' => $dispatchStatus,
                    'dispatch_status_label' => $dispatchStatusLabel,
                    'dispatch_status_subline' => $dispatchStatusSubline,
                    'dispatch_pill_class' => $dispatchPillClass,
                    'penalty_stage' => $penaltyStage,
                    'penalty_stage_label' => $penaltyStage !== null ? (self::PENALTY_STAGE_LABELS[$penaltyStage] ?? $penaltyStage) : '',
                    'penalty_pill_class' => $penaltyPillClass,
                    'can_edit' => $isOwner,
                ];
            }
        }

        return $records;
    }

    /**
     * Scoped index view model for /csc/tracking (4 mutually exclusive cards: total + 3 dispatch states).
     *
     * @param array<string,mixed> $parameters
     * @return array{
     *   records:list<array<string,mixed>>,
     *   stats:array{total:int,waiting_dispatch:int,dispatched:int,received:int},
     *   filters:array{q:string,status:string,date:string,date_from:string,date_to:string},
     *   options:array{status:array<string,string>,date:array<string,string>}
     * }
     */
    public function fetchIndex(CaseScope $scope, array $parameters): array
    {
        $filters = [];
        foreach (['q', 'status', 'date', 'date_from', 'date_to'] as $key) {
            $filters[$key] = is_string($parameters[$key] ?? null) ? trim($parameters[$key]) : '';
        }
        if (!in_array($filters['status'], ['', 'waiting_dispatch', 'dispatched', 'received'], true)) {
            $filters['status'] = '';
        }
        if (!in_array($filters['date'], ['', 'dispatch', 'receipt'], true)) {
            $filters['date'] = '';
        }

        $options = [
            'status' => self::DISPATCH_STATUS_LABELS,
            'delivery_channels' => self::DELIVERY_CHANNEL_LABELS,
            'date' => [
                'dispatch' => 'วันที่ส่งออกจากหน่วยงาน',
                'receipt' => 'วันที่รับหนังสือ สำนักงาน ก.ก.',
            ],
        ];

        $dateFrom = self::validIsoDate($filters['date_from']);
        $dateTo = self::validIsoDate($filters['date_to']);
        $hasDateRange = $dateFrom !== '' || $dateTo !== '';

        $all = $this->listVisible($scope);
        $stats = [
            'total' => 0,
            'waiting_dispatch' => 0,
            'dispatched' => 0,
            'received' => 0,
        ];

        $records = [];
        foreach ($all as $item) {
            ++$stats['total'];
            $dispatchKey = (string)$item['dispatch_status'];
            if (isset($stats[$dispatchKey])) {
                ++$stats[$dispatchKey];
            }

            if ($filters['status'] !== '' && $dispatchKey !== $filters['status']) {
                continue;
            }

            if ($hasDateRange && !self::matchesDateRange(
                $filters['date'],
                [
                    'dispatch' => (string)$item['agency_dispatch_date'],
                    'receipt' => (string)$item['csc_receipt_date'],
                ],
                $dateFrom,
                $dateTo
            )) {
                continue;
            }

            if ($filters['q'] !== '' && !self::matchesTrackingSearch($item, $filters['q'])) {
                continue;
            }

            $records[] = $item;
        }

        return compact('records', 'stats', 'filters', 'options');
    }

    /**
     * Scoped index view model for /csc/penalties (4 mutually exclusive CSC review/order cards).
     * Includes only dossiers that have entered CSC consideration (received/agenda/pending_vote/resolved)
     * or have final commander decisions/penalty orders.
     *
     * @param array<string,mixed> $parameters
     * @return array{
     *   records:list<array<string,mixed>>,
     *   stats:array{total:int,agenda:int,pending_vote:int,resolved:int,finalized:int},
     *   filters:array{q:string,stage:string,date:string,date_from:string,date_to:string},
     *   options:array{stage:array<string,string>,date:array<string,string>}
     * }
     */
    public function fetchPenaltiesIndex(CaseScope $scope, array $parameters): array
    {
        $filters = [];
        foreach (['q', 'stage', 'date', 'date_from', 'date_to'] as $key) {
            $filters[$key] = is_string($parameters[$key] ?? null) ? trim($parameters[$key]) : '';
        }
        if (!in_array($filters['stage'], ['', 'agenda', 'pending_vote', 'resolved', 'finalized'], true)) {
            $filters['stage'] = '';
        }
        if (!in_array($filters['date'], ['', 'receipt', 'resolution', 'order', 'finished'], true)) {
            $filters['date'] = '';
        }

        $options = [
            'stage' => self::PENALTY_STAGE_LABELS,
            'date' => [
                'receipt' => 'วันที่รับหนังสือ ก.ก.',
                'resolution' => 'วันที่มีมติ ก.ก.',
                'order' => 'วันที่คำสั่งลงโทษ',
                'finished' => 'วันที่เรื่องเสร็จ',
            ],
        ];

        $dateFrom = self::validIsoDate($filters['date_from']);
        $dateTo = self::validIsoDate($filters['date_to']);
        $hasDateRange = $dateFrom !== '' || $dateTo !== '';

        $all = $this->listVisible($scope);
        $stats = [
            'total' => 0,
            'agenda' => 0,
            'pending_vote' => 0,
            'resolved' => 0,
            'finalized' => 0,
        ];

        $records = [];
        foreach ($all as $item) {
            $stageKey = $item['penalty_stage'];
            if (!is_string($stageKey) || !isset($stats[$stageKey])) {
                continue;
            }
            ++$stats['total'];
            ++$stats[$stageKey];

            if ($filters['stage'] !== '' && $stageKey !== $filters['stage']) {
                continue;
            }

            if ($hasDateRange && !self::matchesDateRange(
                $filters['date'],
                [
                    'receipt' => (string)$item['csc_receipt_date'],
                    'resolution' => (string)$item['kk_resolution_date'],
                    'order' => (string)$item['order_date'],
                    'finished' => (string)$item['finished_date'],
                ],
                $dateFrom,
                $dateTo
            )) {
                continue;
            }

            if ($filters['q'] !== '' && !self::matchesTrackingSearch($item, $filters['q'])) {
                continue;
            }

            $records[] = $item;
        }

        return compact('records', 'stats', 'filters', 'options');
    }

    /** Stage 4A (/csc/tracking) mutually exclusive dispatch status. */
    public static function resolveDispatchStatus(
        string $agencyDispatchNumber,
        string $agencyDispatchDate,
        string $cscReceiptNumber,
        string $cscReceiptDate,
        string $resolutionDate,
        string $resolutionText,
    ): string {
        if ($cscReceiptNumber !== '' || $cscReceiptDate !== '' || $resolutionDate !== '' || $resolutionText !== '') {
            return 'received';
        }
        if ($agencyDispatchNumber !== '' || $agencyDispatchDate !== '') {
            return 'dispatched';
        }
        return 'waiting_dispatch';
    }

    /**
     * Stage 4B (/csc/penalties) mutually exclusive CSC review/resolution/order stage.
     * Returns null for records still awaiting agency dispatch or CSC receipt with no resolution/order yet.
     */
    public static function resolvePenaltyStage(
        string $cscReceiptNumber,
        string $cscReceiptDate,
        string $reportStatus,
        string $resolutionDate,
        string $resolutionText,
        string $commanderDecision,
        string $orderNumber,
        string $finishedDate,
    ): ?string {
        if ($commanderDecision !== '' || $orderNumber !== '' || $finishedDate !== '') {
            return 'finalized';
        }
        if ($resolutionText !== '' || $resolutionDate !== '') {
            return 'resolved';
        }
        if (in_array($reportStatus, ['pending_vote', 'waiting_resolution', 'under_review', 'scheduled'], true)) {
            return 'pending_vote';
        }
        if ($cscReceiptNumber !== '' || $cscReceiptDate !== '' || $reportStatus === 'waiting_agenda') {
            return 'agenda';
        }
        return null;
    }

    public static function normalizeDeliveryChannel(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        $lower = mb_strtolower($trimmed);
        if (array_key_exists($lower, self::DELIVERY_CHANNEL_LABELS)) {
            return $lower;
        }
        foreach (self::DELIVERY_CHANNEL_LABELS as $key => $label) {
            if ($trimmed === $label || mb_strtolower($label) === $lower) {
                return $key;
            }
        }
        return '';
    }

    public static function deliveryChannelLabel(string $value): string
    {
        $key = self::normalizeDeliveryChannel($value);
        if ($key !== '') {
            return self::DELIVERY_CHANNEL_LABELS[$key];
        }
        return trim($value);
    }

    private static function buildDispatchStatusSubline(
        string $dispatchStatus,
        string $agencyDispatchNumber,
        string $agencyDispatchDate,
        string $cscReceiptNumber,
        string $cscReceiptDate,
        string $resolutionDate,
    ): string {
        if ($dispatchStatus === 'received') {
            $receiptParts = [];
            if ($cscReceiptNumber !== '') {
                $receiptParts[] = 'เลขรับ ' . $cscReceiptNumber;
            }
            if ($cscReceiptDate !== '') {
                $receiptParts[] = $cscReceiptDate;
            }
            if ($receiptParts !== []) {
                return implode(' · ', $receiptParts);
            }
            $dispatchParts = [];
            if ($agencyDispatchNumber !== '') {
                $dispatchParts[] = 'เลขส่ง ' . $agencyDispatchNumber;
            }
            if ($agencyDispatchDate !== '') {
                $dispatchParts[] = 'ส่ง ' . $agencyDispatchDate;
            }
            if ($dispatchParts !== []) {
                return implode(' · ', $dispatchParts);
            }
            return $resolutionDate !== '' ? 'บันทึกมติ ' . $resolutionDate : '';
        }

        if ($dispatchStatus === 'dispatched') {
            $parts = [];
            if ($agencyDispatchNumber !== '') {
                $parts[] = 'เลขส่ง ' . $agencyDispatchNumber;
            }
            if ($agencyDispatchDate !== '') {
                $parts[] = 'ลงวันที่ ' . $agencyDispatchDate;
            }
            return implode(' · ', $parts);
        }

        return '';
    }

    /**
     * Build chronological dispatch/receipt history entries for the /csc/tracking View modal.
     *
     * @param list<array<string,mixed>> $reports
     * @return list<array<string,mixed>>
     */
    private static function buildDispatchHistory(
        array $reports,
        string $decisionDispatchNumber,
        string $decisionDispatchDate,
        string $resolutionDate,
        string $resolutionText,
    ): array {
        $entries = [];
        $hasExplicitDispatch = false;
        foreach ($reports as $rep) {
            if (
                trim((string)($rep['dispatch_letter_number'] ?? '')) !== ''
                || self::validIsoDate((string)($rep['dispatch_date'] ?? '')) !== ''
            ) {
                $hasExplicitDispatch = true;
                break;
            }
        }

        $reportCount = count($reports);
        foreach ($reports as $idx => $rep) {
            $isLast = ($idx === $reportCount - 1);
            $dispatchNumber = trim((string)($rep['dispatch_letter_number'] ?? ''));
            $dispatchDate = self::validIsoDate((string)($rep['dispatch_date'] ?? ''));
            if (!$hasExplicitDispatch && $isLast) {
                if ($dispatchNumber === '') {
                    $dispatchNumber = $decisionDispatchNumber;
                }
                if ($dispatchDate === '') {
                    $dispatchDate = $decisionDispatchDate;
                }
            }
            $receiptNumber = trim((string)($rep['letter_number'] ?? ''));
            $receiptDate = self::validIsoDate((string)($rep['report_date'] ?? ''));
            $channelRaw = trim((string)($rep['delivery_channel'] ?? ''));
            $channelKey = self::normalizeDeliveryChannel($channelRaw);
            $channelLabel = self::deliveryChannelLabel($channelRaw);
            $note = trim((string)($rep['note'] ?? ''));
            $recordedByName = trim((string)($rep['recorded_by_name'] ?? ''));
            $createdAt = trim((string)($rep['created_at'] ?? ''));

            $entryStatus = ($receiptNumber !== '' || $receiptDate !== '')
                ? 'received'
                : (($dispatchNumber !== '' || $dispatchDate !== '') ? 'dispatched' : 'waiting_dispatch');

            $entries[] = [
                'sequence_no' => (int)($rep['sequence_no'] ?? ($idx + 1)),
                'dispatch_letter_number' => $dispatchNumber,
                'dispatch_date' => $dispatchDate,
                'receipt_letter_number' => $receiptNumber,
                'receipt_date' => $receiptDate,
                'delivery_channel' => $channelKey,
                'delivery_channel_label' => $channelLabel,
                'note' => $note,
                'recorded_by_name' => $recordedByName,
                'created_at' => $createdAt,
                'status' => $entryStatus,
                'status_label' => self::DISPATCH_STATUS_LABELS[$entryStatus] ?? $entryStatus,
                'pill_class' => match ($entryStatus) {
                    'received' => 'pill-tone-green',
                    'dispatched' => 'pill-tone-blue',
                    default => 'pill-tone-amber',
                },
                'timeline_tone' => match ($entryStatus) {
                    'received' => 'created',
                    'dispatched' => 'suspect',
                    default => 'action',
                },
            ];
        }

        if ($entries === [] && ($decisionDispatchNumber !== '' || $decisionDispatchDate !== '' || $resolutionDate !== '' || $resolutionText !== '')) {
            $entryStatus = ($resolutionDate !== '' || $resolutionText !== '') ? 'received' : 'dispatched';
            $fallbackNote = '';
            if ($resolutionDate !== '' || $resolutionText !== '') {
                $fallbackNote = 'บันทึกมติ ก.ก.' . ($resolutionDate !== '' ? ' (' . $resolutionDate . ')' : '');
            }
            $entries[] = [
                'sequence_no' => 1,
                'dispatch_letter_number' => $decisionDispatchNumber,
                'dispatch_date' => $decisionDispatchDate,
                'receipt_letter_number' => '',
                'receipt_date' => '',
                'delivery_channel' => '',
                'delivery_channel_label' => '',
                'note' => $fallbackNote,
                'recorded_by_name' => '',
                'created_at' => '',
                'status' => $entryStatus,
                'status_label' => self::DISPATCH_STATUS_LABELS[$entryStatus] ?? $entryStatus,
                'pill_class' => $entryStatus === 'received' ? 'pill-tone-green' : 'pill-tone-blue',
                'timeline_tone' => $entryStatus === 'received' ? 'created' : 'suspect',
            ];
        }

        return $entries;
    }

    /**
     * Match search query against visible /csc/tracking columns:
     * inquiry code, case code, linked investigation code(s), severity type, and status.
     *
     * @param array<string,mixed> $item
     */
    private static function matchesTrackingSearch(array $item, string $query): bool
    {
        $tokens = [
            (string)$item['inquiry_code'],
            (string)$item['case_number'],
            ...($item['investigation_codes'] ?? []),
            (string)$item['severity_label'],
            (string)$item['dispatch_status_label'],
            (string)($item['dispatch_status_subline'] ?? ''),
        ];
        return mb_stripos(implode(' ', $tokens), $query) !== false;
    }

    /** @param array<string,mixed> $item */
    private static function matchesSearch(array $item, string $query): bool
    {
        $tokens = [
            (string)$item['inquiry_code'],
            (string)$item['case_number'],
            ...($item['investigation_codes'] ?? []),
            (string)$item['unit'],
            (string)$item['subject_label'],
            (string)$item['severity_label'],
            (string)$item['agency_dispatch_number'],
            (string)$item['csc_receipt_number'],
            (string)($item['latest_delivery_channel_label'] ?? ''),
            (string)($item['penalty_stage_label'] ?? ''),
            (string)$item['kk_resolution'],
            (string)$item['order_number'],
            (string)$item['commander_decision'],
        ];
        foreach (($item['dispatch_history'] ?? []) as $entry) {
            $tokens[] = (string)($entry['dispatch_letter_number'] ?? '');
            $tokens[] = (string)($entry['receipt_letter_number'] ?? '');
            $tokens[] = (string)($entry['delivery_channel_label'] ?? '');
            $tokens[] = (string)($entry['note'] ?? '');
            $tokens[] = (string)($entry['recorded_by_name'] ?? '');
        }
        return mb_stripos(implode(' ', $tokens), $query) !== false;
    }

    private static function resolveInquiryCode(
        string $definition,
        string $caseNumber,
        int $trackId,
        int $setNo,
        int $trackCountForCase,
    ): string {
        if ($definition !== '') {
            if (preg_match('/^([A-Za-z0-9_-]+)\s*[·|:\-–—]/u', $definition, $matches) === 1) {
                return $matches[1];
            }
            if (preg_match('/^INQ-[A-Za-z0-9_-]+$/u', $definition) === 1) {
                return $definition;
            }
        }
        $cleanCase = trim($caseNumber);
        if ($cleanCase !== '' && !str_starts_with($cleanCase, '#')) {
            return ($trackCountForCase > 1 || $setNo > 1)
                ? sprintf('INQ-%s-%d', $cleanCase, $setNo)
                : sprintf('INQ-%s', $cleanCase);
        }
        return sprintf('INQ-%05d', $trackId);
    }

    private static function validIsoDate(string $value): string
    {
        $value = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    /** @param array<string,string> $datesByMode */
    private static function matchesDateRange(string $mode, array $datesByMode, string $from, string $to): bool
    {
        $candidates = ($mode !== '' && array_key_exists($mode, $datesByMode))
            ? [$datesByMode[$mode]]
            : array_values($datesByMode);
        foreach ($candidates as $candidate) {
            if ($candidate === '') {
                continue;
            }
            if (($from === '' || $candidate >= $from) && ($to === '' || $candidate <= $to)) {
                return true;
            }
        }
        return false;
    }
}
