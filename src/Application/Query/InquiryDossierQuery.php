<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Domain\Access\{AccessRole, CaseScope};
use App\Domain\Workflow\TrackType;
use App\Infrastructure\Persistence\Repository\{
    CaseRepository,
    CommitteeRepository,
    ExtensionRepository,
    TrackRepository,
};
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

/**
 * Scoped index read model for /inquiries (สำนวนสอบสวนทั้งหมด) with 3 KPI cards,
 * active severity breakdown, search/severity/date/status filtering, duration pills,
 * committee/suspects/results modal details, and additive ownership flags.
 */
final readonly class InquiryDossierQuery
{
    public const ORDER_EVENT_LABELS = [
        'appoint' => 'แต่งตั้งคณะกรรมการ',
        'change_committee' => 'เปลี่ยนแปลงคณะกรรมการ',
        'amend_order' => 'แก้ไขคำสั่ง',
    ];

    public function __construct(
        private CaseRepository $cases,
        private TrackRepository $tracks,
        private CommitteeRepository $committees,
        private ExtensionRepository $extensions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Load a single inquiry track for the read-only /inquiries/{id}/view (or /inquiries/new?id=...&mode=view) page.
     * Enforces strict CaseScope::canRead() RBAC and returns 404 (Executive) or 403 (non-executive) when missing/denied.
     *
     * @return array<string,mixed>
     */
    public function loadForReader(int $trackId, CaseScope $scope): array
    {
        $track = $this->tracks->findDisciplineById($trackId);
        if ($track === null) {
            return ['status' => $scope->hasRole(AccessRole::Executive) ? 404 : 403];
        }

        $caseId = (int)$track['case_id'];
        $access = $this->cases->access($caseId);
        if ($access === null || !$scope->canRead($access)) {
            return ['status' => 403];
        }

        $case = $this->cases->find($caseId);
        if ($case === null) {
            return ['status' => $scope->hasRole(AccessRole::Executive) ? 404 : 403];
        }

        $caseNumber = trim((string)($case['เลขที่สำนวน'] ?? '')) ?: ('#' . $caseId);
        $unit = trim((string)($case['responsible_unit'] ?? ''))
            ?: trim((string)($case['หน่วยงานต้นเรื่อง'] ?? ''))
            ?: 'ยังไม่ระบุ';

        $trackType = (string)$track['track_type'];
        $isSerious = $trackType === TrackType::Serious->value;
        $setNo = (int)($track['set_no'] ?? 1) ?: 1;
        $baseDays = (int)($track['duration_days'] ?? 0) ?: ($isSerious ? 120 : 60);
        $rawDef = trim((string)($track['team_definition'] ?? ''));

        $disciplineTracks = $this->tracks->disciplineForCase($caseId);
        [$inquiryCode, $teamSummary] = self::resolveInquiryCodeAndSummary(
            $rawDef,
            $caseNumber,
            $trackId,
            $setNo,
            count($disciplineTracks)
        );

        $linkedByCase = $this->cases->linkedDossiersForCases([$caseId]);
        $sourceDossiers = array_values(array_filter(
            $linkedByCase[$caseId] ?? [],
            static fn (array $d): bool => ($d['type'] ?? '') === 'investigation'
        ));
        $sourceLabels = array_values(array_map(
            static fn (array $d): string => trim((string)$d['code'] . (($d['definition'] ?? '') !== '' ? ' : ' . $d['definition'] : '')),
            $sourceDossiers
        ));

        $orders = array_map(
            static fn (array $o): array => $o + [
                'event_label' => self::ORDER_EVENT_LABELS[(string)($o['event_type'] ?? '')] ?? (string)($o['event_type'] ?? ''),
            ],
            $this->committees->orders($trackId)
        );
        $latestAppoint = null;
        foreach ($orders as $ord) {
            if (($ord['event_type'] ?? '') === 'appoint') {
                $latestAppoint = $ord;
            }
        }

        $extensions = $this->extensions->forTrack($trackId);
        $extDaysTotal = 0;
        $effectiveDue = self::validIsoDate((string)($track['due_date'] ?? ''));
        foreach ($extensions as $ext) {
            $extDaysTotal += (int)($ext['requested_days'] ?? 0);
            $extDue = self::validIsoDate((string)($ext['new_due_date'] ?? ''));
            if ($extDue !== '') {
                $effectiveDue = $extDue;
            }
        }

        $identity = $scope->canAdminister();
        $rawMembers = $this->tracks->membersWithResults($trackId);
        $decisions = $this->tracks->decisionsForTrack($trackId);
        $decisionsBySubject = [];
        foreach ($decisions as $dec) {
            $decisionsBySubject[(int)$dec['subject_id']] = $dec;
        }
        $members = [];
        foreach ($rawMembers as $row) {
            $person = SubjectPresentation::forReader($row, $identity);
            $code = (string)($row['finding'] ?? 'pending');
            $key = isset(WorkflowLabels::FINDINGS[$code]) ? $code : 'pending';
            $sid = (int)$row['id'];
            $dec = $decisionsBySubject[$sid] ?? null;
            $members[] = [
                'id' => $sid,
                'label' => $person['label'],
                'finding' => $key,
                'finding_label' => WorkflowLabels::FINDINGS[$key][0] ?? 'รอบันทึกผล',
                'finding_tone' => WorkflowLabels::FINDINGS[$key][1] ?? 'neutral',
                'committee_opinion' => trim((string)($row['committee_opinion'] ?? '')),
                'appointing_authority_opinion' => trim((string)($row['appointing_authority_opinion'] ?? '')),
                'offense_basis' => trim((string)($row['offense_basis'] ?? '')),
                'allegation' => trim((string)($row['allegation'] ?? '')),
                'commander_decision' => trim((string)($dec['commander_decision'] ?? '')),
                'decision_order_number' => trim((string)($dec['order_number'] ?? '')),
                'decision_order_date' => trim((string)($dec['order_date'] ?? '')),
                'finished_date' => trim((string)($dec['finished_date'] ?? '')),
                'report_kk_date' => trim((string)($dec['report_kk_date'] ?? '')),
            ];
        }

        $hasKkReports = $this->tracks->hasKkReportsForTrack($trackId);
        $lifecycle = self::resolveLifecycle($case, $rawMembers, $decisions, $hasKkReports);
        $deadline = $this->summarizeDeadline($track, $orders, $effectiveDue, $lifecycle);

        $startDate = (string)$deadline['start_date'];
        $totalCumulativeDays = $baseDays + $extDaysTotal;
        $duePreview = $effectiveDue !== ''
            ? sprintf('%s (เริ่ม %s, %d วัน)', $effectiveDue, $startDate ?: '-', $totalCumulativeDays)
            : '';

        $sets = $this->committees->sets($trackId);
        $viewTeams = [];
        if ($sets !== []) {
            foreach ($sets as $idx => $set) {
                $setCode = trim((string)($set['set_code'] ?? ''));
                $def = $idx === 0 && $teamSummary !== ''
                    ? ($setCode !== '' && $setCode !== $inquiryCode ? sprintf('%s (%s)', $teamSummary, $setCode) : $teamSummary)
                    : $setCode;
                $viewTeams[] = [
                    'team_definition' => $def,
                    'inquiry_type' => $trackType,
                    'committee_order_number' => trim((string)($set['order_number'] ?? '')) ?: (string)($latestAppoint['order_number'] ?? ''),
                    'committee_order_date' => trim((string)($set['order_date'] ?? '')) ?: (string)($latestAppoint['order_date'] ?? ''),
                    'acknowledged_date' => (string)($track['acknowledged_date'] ?? ''),
                    'first_meeting_date' => (string)($track['first_meeting_date'] ?? ''),
                    'preview_due' => $duePreview,
                ];
            }
        } else {
            $viewTeams[] = [
                'team_definition' => $teamSummary,
                'inquiry_type' => $trackType,
                'committee_order_number' => (string)($latestAppoint['order_number'] ?? ''),
                'committee_order_date' => (string)($latestAppoint['order_date'] ?? ''),
                'acknowledged_date' => (string)($track['acknowledged_date'] ?? ''),
                'first_meeting_date' => (string)($track['first_meeting_date'] ?? ''),
                'preview_due' => $duePreview,
            ];
        }

        $agencyOrder = self::resolveAgencyOrderSummary($decisions);
        $factTrack = $this->tracks->find($caseId, TrackType::Fact);
        $actionMode = ($factTrack !== null && ($factTrack['process_mode'] ?? '') === 'skip') ? 'skip' : 'conduct';
        $severityLabel = $isSerious ? 'สอบสวนวินัยอย่างร้ายแรง' : 'สอบสวนวินัยอย่างไม่ร้ายแรง';

        return [
            'status' => 200,
            'mode' => 'view',
            'edit' => false,
            'isReadOnly' => true,
            'inquiry' => [
                'track_id' => $trackId,
                'case_id' => $caseId,
                'inquiry_code' => $inquiryCode,
                'case_number' => $caseNumber,
                'preliminary_allegation' => trim((string)($case['preliminary_allegation'] ?? '')),
                'unit' => $unit,
                'is_serious' => $isSerious,
                'severity_label' => $severityLabel,
                'subject_count' => count($members),
                'is_completed' => $lifecycle['is_completed'],
                'status_label' => $lifecycle['is_completed'] ? 'แล้วเสร็จ' : 'อยู่ระหว่างการพิจารณา',
                'status_pill_class' => $lifecycle['is_completed'] ? 'pill-tone-green' : 'pill-tone-blue',
                'duration' => $deadline + [
                    'latest_due_date' => $effectiveDue,
                    'total_cumulative_days' => $totalCumulativeDays,
                    'extension_days_total' => $extDaysTotal,
                ],
                'action_mode' => $actionMode,
                'source_dossiers' => $sourceDossiers,
                'team_labels' => $sourceLabels,
                'teams' => $viewTeams,
                'orders' => $orders,
                'extensions' => $extensions,
                'members' => $members,
                'milestones' => [
                    'sw2_date' => '',
                    'sw3_date' => '',
                    'sw6_date' => '',
                ],
                'agency_order' => $agencyOrder,
            ],
            'qualifiedDossiers' => [[
                'case_id' => $caseId,
                'case_number' => $caseNumber,
                'unit' => $unit,
                'subject_count' => count($members),
                'team_labels' => $sourceLabels,
                'source_dossiers' => $sourceDossiers,
                'action_mode' => $actionMode,
            ]],
            'allInvestigations' => [],
        ];
    }

    /**
     * @param list<array<string,mixed>> $decisions
     * @return array{order_type:string,order_number:string,order_date:string}
     */
    private static function resolveAgencyOrderSummary(array $decisions): array
    {
        foreach ($decisions as $dec) {
            $cmd = trim((string)($dec['commander_decision'] ?? ''));
            $orderNo = trim((string)($dec['order_number'] ?? ''));
            $orderDate = self::validIsoDate((string)($dec['order_date'] ?? ''));
            $reportKk = self::validIsoDate((string)($dec['report_kk_date'] ?? ''));
            $proposalNo = trim((string)($dec['proposal_letter_number'] ?? ''));
            $termReason = trim((string)($dec['termination_reason'] ?? ''));

            if ($cmd !== '') {
                $type = match (true) {
                    in_array($cmd, ['ปลดออก', 'ไล่ออก'], true) => 'คำสั่งลงโทษวินัยอย่างร้ายแรง',
                    in_array($cmd, ['ยุติเรื่อง', 'งดโทษ', 'ไม่อาจดำเนินการทางวินัย'], true) => 'คำสั่งยุติเรื่อง / งดโทษ',
                    default => 'คำสั่งลงโทษทางวินัย',
                };
                return [
                    'order_type' => $type,
                    'order_number' => $orderNo,
                    'order_date' => $orderDate ?: self::validIsoDate((string)($dec['finished_date'] ?? '')),
                ];
            }
            if ($termReason !== '') {
                return [
                    'order_type' => 'คำสั่งยุติเรื่อง / งดโทษ',
                    'order_number' => $orderNo,
                    'order_date' => $orderDate ?: self::validIsoDate((string)($dec['finished_date'] ?? '')),
                ];
            }
            if ($reportKk !== '' || $proposalNo !== '') {
                return [
                    'order_type' => 'หนังสือส่งเรื่องต่อ ก.ก. พิจารณา',
                    'order_number' => $proposalNo !== '' ? $proposalNo : $orderNo,
                    'order_date' => $reportKk !== '' ? $reportKk : $orderDate,
                ];
            }
        }
        return ['order_type' => '', 'order_number' => '', 'order_date' => ''];
    }

    /**
     * List all disciplinary inquiry dossiers visible to the user's RBAC scope.
     *
     * @return list<array<string,mixed>>
     */
    public function listVisible(CaseScope $scope): array
    {
        $identity = $scope->canAdminister();
        $visibleCases = $this->cases->visibleTo($scope);
        $caseIds = array_map(static fn (array $c): int => (int)$c['id'], $visibleCases);
        $linkedByCase = $this->cases->linkedDossiersForCases($caseIds);

        $results = [];
        foreach ($visibleCases as $case) {
            $caseId = (int)$case['id'];
            $caseNumber = trim((string)($case['เลขที่สำนวน'] ?? '')) ?: ('#' . $caseId);
            $unit = trim((string)($case['unit'] ?? '')) ?: 'ยังไม่ระบุ';
            $isCreator = ($case['submitted_by_id'] ?? '') !== '' && (string)$case['submitted_by_id'] === $scope->actorId;
            $sourceDossiers = array_values(array_filter(
                $linkedByCase[$caseId] ?? [],
                static fn (array $d): bool => ($d['type'] ?? '') === 'investigation'
            ));
            $sourceCodes = array_values(array_map(
                static fn (array $d): string => (string)$d['code'],
                $sourceDossiers
            ));

            $disciplineTracks = $this->tracks->disciplineForCase($caseId);
            $trackCountForCase = count($disciplineTracks);

            foreach ($disciplineTracks as $track) {
                $trackId = (int)$track['id'];
                $trackType = (string)$track['track_type'];
                $isSerious = $trackType === TrackType::Serious->value;
                $setNo = (int)($track['set_no'] ?? 1) ?: 1;
                $baseDays = (int)($track['duration_days'] ?? 0) ?: ($isSerious ? 120 : 60);
                $rawDef = trim((string)($track['team_definition'] ?? ''));

                [$inquiryCode, $teamSummary] = self::resolveInquiryCodeAndSummary(
                    $rawDef,
                    $caseNumber,
                    $trackId,
                    $setNo,
                    $trackCountForCase
                );

                $orders = array_map(
                    static fn (array $o): array => $o + [
                        'event_label' => self::ORDER_EVENT_LABELS[(string)($o['event_type'] ?? '')] ?? (string)($o['event_type'] ?? ''),
                    ],
                    $this->committees->orders($trackId)
                );
                $latestAppointOrder = null;
                foreach ($orders as $order) {
                    if (($order['event_type'] ?? '') === 'appoint') {
                        $latestAppointOrder = $order;
                    }
                }

                $extensions = $this->extensions->forTrack($trackId);
                $extDaysTotal = 0;
                $effectiveDue = self::validIsoDate((string)($track['due_date'] ?? ''));
                foreach ($extensions as $ext) {
                    $extDaysTotal += (int)($ext['requested_days'] ?? 0);
                    $extDue = self::validIsoDate((string)($ext['new_due_date'] ?? ''));
                    if ($extDue !== '') {
                        $effectiveDue = $extDue;
                    }
                }
                $totalCumulativeDays = $baseDays + $extDaysTotal;

                $decisions = $this->tracks->decisionsForTrack($trackId);
                $decisionsBySubject = [];
                foreach ($decisions as $dec) {
                    $decisionsBySubject[(int)$dec['subject_id']] = $dec;
                }

                $rawMembers = $this->tracks->membersWithResults($trackId);
                $counts = [];
                $members = [];
                foreach ($rawMembers as $row) {
                    $person = SubjectPresentation::forReader($row, $identity);
                    $code = (string)($row['finding'] ?? 'pending');
                    $key = isset(WorkflowLabels::FINDINGS[$code]) ? $code : 'pending';
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $sid = (int)$row['id'];
                    $dec = $decisionsBySubject[$sid] ?? null;
                    $members[] = [
                        'id' => $sid,
                        'label' => $person['label'],
                        'finding' => $key,
                        'finding_label' => WorkflowLabels::FINDINGS[$key][0] ?? 'รอบันทึกผล',
                        'finding_tone' => WorkflowLabels::FINDINGS[$key][1] ?? 'neutral',
                        'ended_at' => (string)($row['ended_at'] ?? ''),
                        'committee_opinion' => trim((string)($row['committee_opinion'] ?? '')),
                        'appointing_authority_opinion' => trim((string)($row['appointing_authority_opinion'] ?? '')),
                        'offense_basis' => trim((string)($row['offense_basis'] ?? '')),
                        'allegation' => trim((string)($row['allegation'] ?? '')),
                        'recommend_serious' => !empty($row['recommend_serious']),
                        'commander_decision' => trim((string)($dec['commander_decision'] ?? '')),
                        'decision_order_number' => trim((string)($dec['order_number'] ?? '')),
                        'decision_order_date' => trim((string)($dec['order_date'] ?? '')),
                        'finished_date' => trim((string)($dec['finished_date'] ?? '')),
                        'report_kk_date' => trim((string)($dec['report_kk_date'] ?? '')),
                    ];
                }

                $hasEscalation = $this->tracks->hasEscalationReference($trackId);
                $hasKkReports = $this->tracks->hasKkReportsForTrack($trackId);
                $lifecycle = self::resolveLifecycle($case, $rawMembers, $decisions, $hasKkReports);
                $isCompleted = $lifecycle['is_completed'];
                $isInProgress = !$isCompleted;
                $isLocked = $isCompleted || $hasEscalation;
                $deadline = $this->summarizeDeadline($track, $orders, $effectiveDue, $lifecycle);

                $severityLabel = $isSerious ? 'สอบสวนวินัยอย่างร้ายแรง' : 'สอบสวนวินัยอย่างไม่ร้ายแรง';
                $severityShort = $isSerious ? 'วินัยอย่างร้ายแรง' : 'วินัยอย่างไม่ร้ายแรง';

                $committeeBlocks = $this->buildCommitteeBlocks(
                    $trackId,
                    $setNo,
                    $teamSummary,
                    $severityLabel,
                    $orders,
                    $latestAppointOrder,
                    $extensions,
                    $members,
                    $unit,
                    $sourceCodes,
                    $totalCumulativeDays,
                    $extDaysTotal,
                    $effectiveDue,
                    $deadline,
                    $isCompleted,
                    $isSerious
                );

                $results[] = [
                    'track_id' => $trackId,
                    'case_id' => $caseId,
                    'inquiry_code' => $inquiryCode,
                    'case_number' => $caseNumber,
                    'preliminary_allegation' => trim((string)($case['preliminary_allegation'] ?? '')),
                    'unit' => $unit,
                    'track_type' => $trackType,
                    'track_title' => WorkflowLabels::trackTitle($track),
                    'severity_key' => $isSerious ? 'serious' : 'nonserious',
                    'severity_label' => $severityLabel,
                    'severity_short' => $severityShort,
                    'is_serious' => $isSerious,
                    'set_no' => $setNo,
                    'team_definition' => $rawDef,
                    'team_summary' => $teamSummary,
                    'source_dossiers' => $sourceDossiers,
                    'source_dossier_codes' => $sourceCodes,
                    'duration_days' => $baseDays,
                    'extension_days_total' => $extDaysTotal,
                    'total_cumulative_days' => $totalCumulativeDays,
                    'acknowledged_date' => (string)($track['acknowledged_date'] ?? ''),
                    'first_meeting_date' => (string)($track['first_meeting_date'] ?? ''),
                    'start_date' => $deadline['start_date'],
                    'due_date' => $effectiveDue,
                    'latest_due_date' => $effectiveDue,
                    'completed_date' => $deadline['completed_date'],
                    'completed_label' => $deadline['completed_label'],
                    'elapsed_days' => $deadline['elapsed_days'],
                    'elapsed_label' => $deadline['elapsed_label'],
                    'remaining_days' => $deadline['remaining_days'],
                    'remaining_label' => $deadline['remaining_label'],
                    'duration_pill_tone' => $deadline['duration_pill_tone'],
                    'is_completed' => $isCompleted,
                    'is_in_progress' => $isInProgress,
                    'is_locked' => $isLocked,
                    'can_edit' => $isCreator,
                    'can_modify' => $isCreator && !$isLocked,
                    'status_key' => $isCompleted ? 'completed' : 'in_progress',
                    'status_label' => $isCompleted ? 'แล้วเสร็จ' : 'อยู่ระหว่างการพิจารณา',
                    'status_pill_class' => $isCompleted ? 'pill-tone-green' : 'pill-tone-blue',
                    'orders' => $orders,
                    'order_count' => count($orders),
                    'latest_appoint_order' => $latestAppointOrder,
                    'extensions' => $extensions,
                    'extension_count' => count($extensions),
                    'members' => $members,
                    'subject_count' => count($members),
                    'counts' => $counts,
                    'committee_blocks' => $committeeBlocks,
                    'committee_block_count' => count($committeeBlocks),
                    'created_at' => (string)($track['created_at'] ?? ''),
                ];
            }
        }

        usort($results, static fn (array $a, array $b): int => $b['track_id'] <=> $a['track_id']);
        return $results;
    }

    /**
     * Scoped index view model for /inquiries with 3 KPI cards (+ severity breakdown)
     * and search/severity/date/status filtering.
     *
     * @param array<string,mixed> $parameters
     * @return array{
     *   dossiers:list<array<string,mixed>>,
     *   stats:array{
     *     total:int,
     *     in_progress:int,
     *     in_progress_nonserious:int,
     *     in_progress_serious:int,
     *     completed:int,
     *     completed_nonserious:int,
     *     completed_serious:int
     *   },
     *   filters:array{q:string,status:string,severity:string,date:string,date_from:string,date_to:string},
     *   options:array{date:array<string,string>,severity:array<string,string>}
     * }
     */
    public function fetchIndex(CaseScope $scope, array $parameters): array
    {
        $filters = [];
        foreach (['q', 'status', 'severity', 'date', 'date_from', 'date_to'] as $key) {
            $filters[$key] = is_string($parameters[$key] ?? null) ? trim($parameters[$key]) : '';
        }
        if (!in_array($filters['status'], ['', 'in_progress', 'completed'], true)) {
            $filters['status'] = '';
        }
        if (!in_array($filters['severity'], ['', 'nonserious', 'serious'], true)) {
            $filters['severity'] = '';
        }
        if (!in_array($filters['date'], ['', 'start', 'due', 'completed'], true)) {
            $filters['date'] = '';
        }

        $options = [
            'severity' => [
                'nonserious' => 'สอบสวนวินัยอย่างไม่ร้ายแรง',
                'serious' => 'สอบสวนวินัยอย่างร้ายแรง',
            ],
            'date' => [
                'start' => 'วันที่เริ่มนับ',
                'due' => 'วันที่ครบกำหนด',
                'completed' => 'วันที่แล้วเสร็จ',
            ],
        ];

        $dateFrom = self::validIsoDate($filters['date_from']);
        $dateTo = self::validIsoDate($filters['date_to']);
        $hasDateRange = $dateFrom !== '' || $dateTo !== '';

        $all = $this->listVisible($scope);
        $stats = [
            'total' => 0,
            'in_progress' => 0,
            'in_progress_nonserious' => 0,
            'in_progress_serious' => 0,
            'completed' => 0,
            'completed_nonserious' => 0,
            'completed_serious' => 0,
        ];

        $dossiers = [];
        foreach ($all as $item) {
            ++$stats['total'];
            if (!empty($item['is_completed'])) {
                ++$stats['completed'];
                if (!empty($item['is_serious'])) {
                    ++$stats['completed_serious'];
                } else {
                    ++$stats['completed_nonserious'];
                }
            } else {
                ++$stats['in_progress'];
                if (!empty($item['is_serious'])) {
                    ++$stats['in_progress_serious'];
                } else {
                    ++$stats['in_progress_nonserious'];
                }
            }

            if ($filters['status'] === 'in_progress' && empty($item['is_in_progress'])) {
                continue;
            }
            if ($filters['status'] === 'completed' && empty($item['is_completed'])) {
                continue;
            }
            if ($filters['severity'] !== '' && ($item['severity_key'] ?? '') !== $filters['severity']) {
                continue;
            }

            if ($hasDateRange && !self::matchesDateRange(
                $filters['date'],
                (string)($item['start_date'] ?? ''),
                (string)($item['latest_due_date'] ?? ''),
                (string)($item['completed_date'] ?? ''),
                $dateFrom,
                $dateTo
            )) {
                continue;
            }

            if ($filters['q'] !== '') {
                $tokens = [
                    (string)($item['inquiry_code'] ?? ''),
                    (string)($item['case_number'] ?? ''),
                    (string)($item['unit'] ?? ''),
                    (string)($item['severity_label'] ?? ''),
                    (string)($item['team_definition'] ?? ''),
                    (string)($item['preliminary_allegation'] ?? ''),
                    ...($item['source_dossier_codes'] ?? []),
                ];
                foreach ($item['orders'] ?? [] as $order) {
                    $tokens[] = (string)($order['order_number'] ?? '');
                }
                foreach ($item['members'] ?? [] as $member) {
                    $tokens[] = (string)($member['label'] ?? '');
                }
                if (mb_stripos(implode(' ', $tokens), $filters['q']) === false) {
                    continue;
                }
            }

            $dossiers[] = $item;
        }

        return compact('dossiers', 'stats', 'filters', 'options');
    }

    /**
     * Check whether an inquiry track is completed/terminated/forwarded to CSC (Menu 4).
     *
     * @param array<string,mixed> $case
     * @param list<array<string,mixed>> $members
     * @param list<array<string,mixed>> $decisions
     * @return array{is_completed:bool,completed_date:string,completed_label:string}
     */
    public static function resolveLifecycle(
        array $case,
        array $members,
        array $decisions,
        bool $hasKkReports = false,
    ): array {
        $finishedDates = [];
        $orderDates = [];
        $kkDates = [];
        $hasOrderOrDecision = false;
        $hasKkForward = $hasKkReports;

        foreach ($decisions as $dec) {
            $fin = self::validIsoDate((string)($dec['finished_date'] ?? ''));
            if ($fin !== '') {
                $finishedDates[] = $fin;
            }
            $ord = self::validIsoDate((string)($dec['order_date'] ?? ''));
            if ($ord !== '') {
                $orderDates[] = $ord;
            }
            foreach (['kk_resolution_date', 'report_kk_date'] as $field) {
                $kd = self::validIsoDate((string)($dec[$field] ?? ''));
                if ($kd !== '') {
                    $kkDates[] = $kd;
                }
            }
            if (
                trim((string)($dec['commander_decision'] ?? '')) !== ''
                || trim((string)($dec['order_number'] ?? '')) !== ''
                || trim((string)($dec['termination_reason'] ?? '')) !== ''
                || trim((string)($dec['other_outcome'] ?? '')) !== ''
                || $fin !== ''
            ) {
                $hasOrderOrDecision = true;
            }
            if (
                trim((string)($dec['report_kk_date'] ?? '')) !== ''
                || trim((string)($dec['kk_resolution_date'] ?? '')) !== ''
                || trim((string)($dec['kk_resolution'] ?? '')) !== ''
                || trim((string)($dec['proposal_letter_number'] ?? '')) !== ''
            ) {
                $hasKkForward = true;
            }
        }

        $endedDates = [];
        $allMembersEnded = $members !== [];
        foreach ($members as $member) {
            $endedRaw = trim((string)($member['ended_at'] ?? ''));
            if ($endedRaw === '') {
                $allMembersEnded = false;
            } else {
                $endedIso = self::validIsoDate(substr($endedRaw, 0, 10));
                if ($endedIso !== '') {
                    $endedDates[] = $endedIso;
                }
            }
        }

        $caseClosed = (string)($case['stage'] ?? '') === 'closed';
        $caseClosedDate = self::validIsoDate(substr((string)($case['closed_at'] ?? ''), 0, 10));

        if ($finishedDates !== [] || $hasOrderOrDecision) {
            $completedDate = $finishedDates !== []
                ? max($finishedDates)
                : ($orderDates !== [] ? max($orderDates) : ($kkDates !== [] ? max($kkDates) : $caseClosedDate));
            return [
                'is_completed' => true,
                'completed_date' => $completedDate,
                'completed_label' => 'แล้วเสร็จ',
            ];
        }

        if ($hasKkForward) {
            $completedDate = $kkDates !== [] ? max($kkDates) : $caseClosedDate;
            return [
                'is_completed' => true,
                'completed_date' => $completedDate,
                'completed_label' => 'ส่ง ก.ก.',
            ];
        }

        if ($caseClosed) {
            return [
                'is_completed' => true,
                'completed_date' => $caseClosedDate,
                'completed_label' => 'แล้วเสร็จ',
            ];
        }

        if ($allMembersEnded) {
            return [
                'is_completed' => true,
                'completed_date' => $endedDates !== [] ? max($endedDates) : '',
                'completed_label' => 'แล้วเสร็จ',
            ];
        }

        return [
            'is_completed' => false,
            'completed_date' => '',
            'completed_label' => '',
        ];
    }

    /**
     * Build collapsible committee/team blocks for the read-only modal, mirroring /investigations.
     *
     * @param list<array<string,mixed>> $orders
     * @param ?array<string,mixed> $latestAppointOrder
     * @param list<array<string,mixed>> $extensions
     * @param list<array<string,mixed>> $members
     * @param list<string> $sourceCodes
     * @param array<string,mixed> $deadline
     * @return list<array<string,mixed>>
     */
    private function buildCommitteeBlocks(
        int $trackId,
        int $setNo,
        string $teamSummary,
        string $severityLabel,
        array $orders,
        ?array $latestAppointOrder,
        array $extensions,
        array $members,
        string $unit,
        array $sourceCodes,
        int $totalCumulativeDays,
        int $extDaysTotal,
        string $effectiveDue,
        array $deadline,
        bool $isCompleted,
        bool $isSerious,
    ): array {
        $sets = $this->committees->sets($trackId);
        if ($sets === []) {
            $title = $teamSummary !== ''
                ? sprintf('ชุดสอบสวนที่ %d : %s', $setNo, $teamSummary)
                : sprintf('ชุดสอบสวนที่ %d', $setNo);
            return [[
                'block_id' => 'track_' . $trackId,
                'display_title' => $title,
                'severity_label' => $severityLabel,
                'is_serious' => $isSerious,
                'is_active_set' => true,
                'unit' => $unit,
                'source_dossier_codes' => $sourceCodes,
                'order_number' => (string)($latestAppointOrder['order_number'] ?? ''),
                'order_date' => (string)($latestAppointOrder['order_date'] ?? ''),
                'orders' => $orders,
                'extensions' => $extensions,
                'total_cumulative_days' => $totalCumulativeDays,
                'extension_days_total' => $extDaysTotal,
                'effective_due_date' => $effectiveDue,
                'start_date' => (string)($deadline['start_date'] ?? ''),
                'is_completed' => $isCompleted,
                'completed_label' => (string)($deadline['completed_label'] ?? ''),
                'completed_date' => (string)($deadline['completed_date'] ?? ''),
                'elapsed_days' => $deadline['elapsed_days'] ?? null,
                'elapsed_label' => (string)($deadline['elapsed_label'] ?? '-'),
                'remaining_days' => $deadline['remaining_days'] ?? null,
                'remaining_label' => (string)($deadline['remaining_label'] ?? '-'),
                'pill_tone' => (string)($deadline['duration_pill_tone'] ?? 'neutral'),
                'members' => $members,
            ]];
        }

        $membersById = [];
        foreach ($members as $m) {
            $membersById[(int)$m['id']] = $m;
        }
        $setMembersMap = [];
        foreach ($this->committees->setMembers($trackId) as $sm) {
            $csId = (int)$sm['committee_set_id'];
            $sid = (int)$sm['subject_id'];
            if (isset($membersById[$sid])) {
                $setMembersMap[$csId][] = $membersById[$sid];
            }
        }
        $hasAnyExplicitSetMembers = $setMembersMap !== [];

        $blocks = [];
        foreach ($sets as $idx => $set) {
            $csId = (int)$set['id'];
            $setOrderNo = trim((string)($set['order_number'] ?? ''));
            $setOrderDate = trim((string)($set['order_date'] ?? ''));
            $setCode = trim((string)($set['set_code'] ?? ''));
            $title = $setCode !== ''
                ? sprintf('ชุดคณะกรรมการสอบสวนที่ %d (%s)', $idx + 1, $setCode)
                : sprintf('ชุดคณะกรรมการสอบสวนที่ %d', $idx + 1);
            if ($idx === 0 && $teamSummary !== '') {
                $title .= ' : ' . $teamSummary;
            }

            $setMembers = $setMembersMap[$csId] ?? ($hasAnyExplicitSetMembers ? [] : $members);
            $matchedOrders = [];
            foreach ($orders as $ord) {
                if (
                    $setOrderNo !== ''
                    && trim((string)($ord['order_number'] ?? '')) === $setOrderNo
                ) {
                    $matchedOrders[] = $ord;
                }
            }

            $blocks[] = [
                'block_id' => 'set_' . $csId,
                'display_title' => $title,
                'severity_label' => $severityLabel,
                'is_serious' => $isSerious,
                'is_active_set' => !isset($set['active']) || !empty($set['active']),
                'unit' => $unit,
                'source_dossier_codes' => $sourceCodes,
                'order_number' => $setOrderNo !== '' ? $setOrderNo : (string)($latestAppointOrder['order_number'] ?? ''),
                'order_date' => $setOrderDate !== '' ? $setOrderDate : (string)($latestAppointOrder['order_date'] ?? ''),
                'orders' => $matchedOrders !== [] ? $matchedOrders : ($idx === 0 ? $orders : []),
                'extensions' => $idx === 0 ? $extensions : [],
                'total_cumulative_days' => $totalCumulativeDays,
                'extension_days_total' => $extDaysTotal,
                'effective_due_date' => $effectiveDue,
                'start_date' => (string)($deadline['start_date'] ?? ''),
                'is_completed' => $isCompleted,
                'completed_label' => (string)($deadline['completed_label'] ?? ''),
                'completed_date' => (string)($deadline['completed_date'] ?? ''),
                'elapsed_days' => $deadline['elapsed_days'] ?? null,
                'elapsed_label' => (string)($deadline['elapsed_label'] ?? '-'),
                'remaining_days' => $deadline['remaining_days'] ?? null,
                'remaining_label' => (string)($deadline['remaining_label'] ?? '-'),
                'pill_tone' => (string)($deadline['duration_pill_tone'] ?? 'neutral'),
                'members' => $setMembers,
            ];
        }

        return $blocks;
    }

    /**
     * @param array<string,mixed> $track
     * @param list<array<string,mixed>> $orders
     * @param array{is_completed:bool,completed_date:string,completed_label:string} $lifecycle
     * @return array{
     *   start_date:string,
     *   completed_date:string,
     *   completed_label:string,
     *   elapsed_days:?int,
     *   elapsed_label:string,
     *   remaining_days:?int,
     *   remaining_label:string,
     *   duration_pill_tone:string
     * }
     */
    private function summarizeDeadline(array $track, array $orders, string $effectiveDue, array $lifecycle): array
    {
        $tz = new DateTimeZone('Asia/Bangkok');
        $startDate = self::resolveStartDate($track, $orders);

        if ($lifecycle['is_completed']) {
            $completedDate = $lifecycle['completed_date'] !== ''
                ? $lifecycle['completed_date']
                : self::validIsoDate(substr((string)($track['created_at'] ?? ''), 0, 10));
            $elapsedDays = self::inclusiveElapsedDays($startDate, $completedDate, $tz);
            $elapsedLabel = $elapsedDays !== null ? sprintf('ใช้เวลาทั้งหมด %d วัน', $elapsedDays) : '-';
            return [
                'start_date' => $startDate,
                'completed_date' => $completedDate,
                'completed_label' => $lifecycle['completed_label'] ?: 'แล้วเสร็จ',
                'elapsed_days' => $elapsedDays,
                'elapsed_label' => $elapsedLabel,
                'remaining_days' => null,
                'remaining_label' => '-',
                'duration_pill_tone' => 'green',
            ];
        }

        $today = $this->clock->withTimeZone($tz)->now()->setTime(0, 0, 0);
        $elapsedDays = self::inclusiveElapsedDays($startDate, $today->format('Y-m-d'), $tz);
        $elapsedLabel = $elapsedDays !== null ? sprintf('ใช้ไปแล้ว %d วัน', $elapsedDays) : '-';

        $remainingDays = null;
        $remainingLabel = '-';
        if ($effectiveDue !== '') {
            $dueDt = DateTimeImmutable::createFromFormat('!Y-m-d', $effectiveDue, $tz);
            if ($dueDt !== false && $dueDt->format('Y-m-d') === $effectiveDue) {
                $remainingDays = (int)$today->diff($dueDt)->format('%r%a');
                if ($remainingDays < 0) {
                    $remainingLabel = sprintf('เกินกำหนด %d วัน', abs($remainingDays));
                } elseif ($remainingDays === 0) {
                    $remainingLabel = 'ครบกำหนดแล้ว';
                } else {
                    $remainingLabel = sprintf('เหลือ %d วัน', $remainingDays);
                }
            }
        }

        $tone = $remainingDays === null
            ? 'neutral'
            : ($remainingDays < 0 ? 'red' : ($remainingDays <= 3 ? 'amber' : 'blue'));

        return [
            'start_date' => $startDate,
            'completed_date' => '',
            'completed_label' => '',
            'elapsed_days' => $elapsedDays,
            'elapsed_label' => $elapsedLabel,
            'remaining_days' => $remainingDays,
            'remaining_label' => $remainingLabel,
            'duration_pill_tone' => $tone,
        ];
    }

    /**
     * @param array<string,mixed> $track
     * @param list<array<string,mixed>> $orders
     */
    private static function resolveStartDate(array $track, array $orders): string
    {
        foreach (['start_date', 'acknowledged_date', 'first_meeting_date'] as $field) {
            $d = self::validIsoDate((string)($track[$field] ?? ''));
            if ($d !== '') {
                return $d;
            }
        }
        foreach ($orders as $order) {
            if (($order['event_type'] ?? '') === 'appoint') {
                $d = self::validIsoDate((string)($order['order_date'] ?? ''));
                if ($d !== '') {
                    return $d;
                }
            }
        }
        return self::validIsoDate(substr((string)($track['created_at'] ?? ''), 0, 10));
    }

    /** @return array{0:string,1:string} */
    private static function resolveInquiryCodeAndSummary(
        string $definition,
        string $caseNumber,
        int $trackId,
        int $setNo,
        int $trackCountForCase,
    ): array {
        if ($definition !== '') {
            if (preg_match('/^([A-Za-z0-9_-]+)\s*[·|:\-–—]\s*(.*)$/u', $definition, $matches) === 1) {
                return [$matches[1], trim($matches[2])];
            }
            if (preg_match('/^INQ-[A-Za-z0-9_-]+$/u', $definition) === 1) {
                return [$definition, ''];
            }
        }

        $cleanCase = trim($caseNumber);
        if ($cleanCase !== '' && !str_starts_with($cleanCase, '#')) {
            $code = ($trackCountForCase > 1 || $setNo > 1)
                ? sprintf('INQ-%s-%d', $cleanCase, $setNo)
                : sprintf('INQ-%s', $cleanCase);
        } else {
            $code = sprintf('INQ-%05d', $trackId);
        }

        return [$code, $definition];
    }

    private static function inclusiveElapsedDays(string $startDate, string $endDate, DateTimeZone $tz): ?int
    {
        if ($startDate === '' || $endDate === '') {
            return null;
        }
        $startDt = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate, $tz);
        $endDt = DateTimeImmutable::createFromFormat('!Y-m-d', $endDate, $tz);
        if ($startDt === false || $endDt === false) {
            return null;
        }
        $diff = (int)$startDt->diff($endDt)->format('%r%a');
        return $diff >= 0 ? ($diff + 1) : 0;
    }

    private static function validIsoDate(string $value): string
    {
        $value = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    private static function matchesDateRange(
        string $mode,
        string $startDate,
        string $dueDate,
        string $completedDate,
        string $from,
        string $to,
    ): bool {
        $candidates = match ($mode) {
            'start' => [$startDate],
            'due' => [$dueDate],
            'completed' => [$completedDate],
            default => [$startDate, $dueDate, $completedDate],
        };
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
