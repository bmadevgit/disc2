<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Domain\Access\{AccessRole, CaseScope};
use App\Domain\Workflow\{CalendarDate, TrackType};
use App\Infrastructure\Persistence\Repository\{CaseRepository, TrackRepository};
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class DashboardQuery
{
    public const THAI_MONTHS = [
        '01' => 'มกราคม',
        '02' => 'กุมภาพันธ์',
        '03' => 'มีนาคม',
        '04' => 'เมษายน',
        '05' => 'พฤษภาคม',
        '06' => 'มิถุนายน',
        '07' => 'กรกฎาคม',
        '08' => 'สิงหาคม',
        '09' => 'กันยายน',
        '10' => 'ตุลาคม',
        '11' => 'พฤศจิกายน',
        '12' => 'ธันวาคม',
    ];

    public const THAI_MONTH_SHORT = [
        '01' => 'ม.ค.',
        '02' => 'ก.พ.',
        '03' => 'มี.ค.',
        '04' => 'เม.ย.',
        '05' => 'พ.ค.',
        '06' => 'มิ.ย.',
        '07' => 'ก.ค.',
        '08' => 'ส.ค.',
        '09' => 'ก.ย.',
        '10' => 'ต.ค.',
        '11' => 'พ.ย.',
        '12' => 'ธ.ค.',
    ];

    private const CHART_COLORS = [
        '#00744b',
        '#0e7490',
        '#d97706',
        '#7c3aed',
        '#2563eb',
        '#dc2626',
        '#475569',
    ];

    public function __construct(
        private CaseRepository $cases,
        private TrackRepository $tracks,
        private InvestigationDossierQuery $investigations,
        private InquiryDossierQuery $inquiries,
        private CscTrackingQuery $cscTracking,
    ) {
    }

    /**
     * Scoped dashboard summary with unit/month/year filters across all 4 process groups and SLA tracker.
     *
     * @param array<string,mixed> $parameters
     * @return array<string,mixed>
     */
    public function fetch(CaseScope $scope, array $parameters = []): array
    {
        $zone = new DateTimeZone('Asia/Bangkok');
        $now = new DateTimeImmutable('today', $zone);
        $today = CalendarDate::parse($now->format('Y-m-d'));
        $currentYear = (int)$now->format('Y');

        $scopedCases = $this->cases->visibleTo($scope);
        $closureByCase = $this->cases->closureStatusForCases($scopedCases);

        $unitOptions = [];
        $caseUnitById = [];
        $caseDateById = [];
        $yearsSeen = [$currentYear => true, $currentYear - 1 => true];

        foreach ($scopedCases as $case) {
            $caseId = (int)$case['id'];
            $unit = self::resolveCaseUnit($case);
            $caseUnitById[$caseId] = $unit;
            if ($unit !== '' && $unit !== 'ยังไม่ระบุ') {
                $unitOptions[$unit] = $unit;
            }
            $date = self::extractIsoDate((string)($case['received_date'] ?? ''))
                ?: self::extractIsoDate((string)($case['created_at'] ?? ''));
            $caseDateById[$caseId] = $date;
            self::collectYear($yearsSeen, $date);
        }
        if (
            $unitOptions === []
            && $scope->unit !== ''
            && !$scope->hasRole(AccessRole::Executive)
            && !$scope->canAdminister()
        ) {
            $unitOptions[$scope->unit] = $scope->unit;
        }
        asort($unitOptions, SORT_NATURAL);

        $allInvestigations = $this->investigations->listVisible($scope);
        foreach ($allInvestigations as $inv) {
            $invDate = self::extractIsoDate((string)($inv['start_date'] ?? ''))
                ?: self::extractIsoDate((string)($inv['created_at'] ?? ''));
            self::collectYear($yearsSeen, $invDate);
        }

        $allInquiries = $this->inquiries->listVisible($scope);
        foreach ($allInquiries as $inq) {
            $inqDate = self::extractIsoDate((string)($inq['start_date'] ?? ''))
                ?: self::extractIsoDate((string)($inq['due_date'] ?? ''));
            self::collectYear($yearsSeen, $inqDate);
        }

        $allCsc = $this->cscTracking->listVisible($scope);
        foreach ($allCsc as $csc) {
            $cscDate = self::resolveCscDate($csc, $caseDateById[(int)$csc['case_id']] ?? '');
            self::collectYear($yearsSeen, $cscDate);
        }

        $allDeadlines = $this->tracks->deadlines($scope);
        foreach ($allDeadlines as $track) {
            self::collectYear($yearsSeen, self::extractIsoDate((string)($track['effective_due'] ?? '')));
        }

        $yearKeys = array_keys($yearsSeen);
        rsort($yearKeys, SORT_NUMERIC);
        $yearOptions = [];
        foreach ($yearKeys as $yr) {
            $yearOptions[(string)$yr] = sprintf('%d (%d)', $yr + 543, $yr);
        }

        // Normalize & validate filters within RBAC-allowed units.
        $rawUnit = is_string($parameters['unit'] ?? null) ? trim($parameters['unit']) : '';
        $selectedUnit = ($rawUnit !== '' && isset($unitOptions[$rawUnit])) ? $rawUnit : '';
        $selectedMonth = self::normalizeMonth(is_string($parameters['month'] ?? null) ? $parameters['month'] : '');
        $selectedYear = self::normalizeYear(is_string($parameters['year'] ?? null) ? $parameters['year'] : '');

        $filters = [
            'unit' => $selectedUnit,
            'month' => $selectedMonth,
            'year' => $selectedYear,
        ];
        $hasActiveFilters = $selectedUnit !== '' || $selectedMonth !== '' || $selectedYear !== '';

        // 1. กลุ่มเรื่อง (Menu 1: /index.php) + Chart aggregates (case types & monthly trend)
        $casesGroup = [
            'total' => 0,
            'waiting' => 0,
            'linked' => 0,
            'closed' => 0,
        ];
        $caseTypeCounts = [];
        $monthlyCounts = array_fill_keys(array_keys(self::THAI_MONTHS), 0);
        $stageDiscipline = 0;
        $stageClosed = 0;
        foreach ($scopedCases as $case) {
            $caseId = (int)$case['id'];
            $unit = $caseUnitById[$caseId] ?? 'ยังไม่ระบุ';
            $date = $caseDateById[$caseId] ?? '';
            if ($selectedUnit !== '' && $unit !== $selectedUnit) {
                continue;
            }
            // Monthly trend uses active unit + year scope (all 12 months) while highlighting selected month.
            if (self::matchesYearMonth($date, $selectedYear, '') && $date !== '' && strlen($date) >= 7) {
                $mKey = substr($date, 5, 2);
                if (isset($monthlyCounts[$mKey])) {
                    ++$monthlyCounts[$mKey];
                }
            }
            if (!self::matchesYearMonth($date, $selectedYear, $selectedMonth)) {
                continue;
            }
            $isLinked = ((int)($case['dossier_count'] ?? 0) > 0) || ((int)($case['track_count'] ?? 0) > 0);
            $isClosed = !empty($closureByCase[$caseId]['is_closed']);
            ++$casesGroup['total'];
            if ($isClosed) {
                ++$casesGroup['closed'];
            } elseif ($isLinked) {
                ++$casesGroup['linked'];
            } else {
                ++$casesGroup['waiting'];
            }
            $caseTypeLabel = trim((string)($case['case_type'] ?? '')) ?: 'ยังไม่ระบุประเภท';
            $caseTypeCounts[$caseTypeLabel] = ($caseTypeCounts[$caseTypeLabel] ?? 0) + 1;
            if ((string)($case['stage'] ?? '') === 'discipline') {
                ++$stageDiscipline;
            }
            if ((string)($case['stage'] ?? '') === 'closed') {
                ++$stageClosed;
            }
        }

        // 2. กลุ่มสำนวนสืบสวน (Menu 2: /investigations)
        $investigationsGroup = [
            'total' => 0,
            'in_progress' => 0,
            'skip' => 0,
            'closed' => 0,
            'forwarded' => 0,
        ];
        foreach ($allInvestigations as $inv) {
            $invUnits = [];
            $fallbackDate = '';
            foreach (($inv['linked_case_ids'] ?? []) as $cid) {
                $cidInt = (int)$cid;
                if (isset($caseUnitById[$cidInt])) {
                    $invUnits[$caseUnitById[$cidInt]] = true;
                }
                if ($fallbackDate === '' && ($caseDateById[$cidInt] ?? '') !== '') {
                    $fallbackDate = $caseDateById[$cidInt];
                }
            }
            if ($invUnits === [] && ($inv['unit'] ?? '') !== '') {
                $invUnits[(string)$inv['unit']] = true;
            }
            if ($selectedUnit !== '' && !isset($invUnits[$selectedUnit])) {
                continue;
            }
            $invDate = self::extractIsoDate((string)($inv['start_date'] ?? ''))
                ?: self::extractIsoDate((string)($inv['created_at'] ?? ''))
                ?: $fallbackDate;
            if (!self::matchesYearMonth($invDate, $selectedYear, $selectedMonth)) {
                continue;
            }
            ++$investigationsGroup['total'];
            if (!empty($inv['is_in_progress'])) {
                ++$investigationsGroup['in_progress'];
            }
            if (!empty($inv['is_skipped'])) {
                ++$investigationsGroup['skip'];
            }
            if (!empty($inv['is_closed'])) {
                ++$investigationsGroup['closed'];
            }
            if (!empty($inv['is_forwarded'])) {
                ++$investigationsGroup['forwarded'];
            }
        }

        // 3. กลุ่มสำนวนสอบสวน (Menu 3: /inquiries)
        $inquiriesGroup = [
            'total' => 0,
            'in_progress' => 0,
            'in_progress_nonserious' => 0,
            'in_progress_serious' => 0,
            'completed' => 0,
            'completed_nonserious' => 0,
            'completed_serious' => 0,
        ];
        foreach ($allInquiries as $inq) {
            $caseId = (int)$inq['case_id'];
            $unit = $caseUnitById[$caseId] ?? ((string)($inq['unit'] ?? '') ?: 'ยังไม่ระบุ');
            if ($selectedUnit !== '' && $unit !== $selectedUnit) {
                continue;
            }
            $inqDate = self::extractIsoDate((string)($inq['start_date'] ?? ''))
                ?: self::extractIsoDate((string)($inq['due_date'] ?? ''))
                ?: ($caseDateById[$caseId] ?? '');
            if (!self::matchesYearMonth($inqDate, $selectedYear, $selectedMonth)) {
                continue;
            }
            ++$inquiriesGroup['total'];
            if (!empty($inq['is_completed'])) {
                ++$inquiriesGroup['completed'];
                if (!empty($inq['is_serious'])) {
                    ++$inquiriesGroup['completed_serious'];
                } else {
                    ++$inquiriesGroup['completed_nonserious'];
                }
            } else {
                ++$inquiriesGroup['in_progress'];
                if (!empty($inq['is_serious'])) {
                    ++$inquiriesGroup['in_progress_serious'];
                } else {
                    ++$inquiriesGroup['in_progress_nonserious'];
                }
            }
        }

        // 4. กลุ่มวินัย (Menu 4: /csc/tracking + /csc/penalties)
        $disciplineGroup = [
            'total' => 0,
            'waiting_dispatch' => 0,
            'dispatched' => 0,
            'received' => 0,
            'penalties_total' => 0,
            'agenda' => 0,
            'pending_vote' => 0,
            'resolved' => 0,
            'in_review' => 0,
            'finalized' => 0,
        ];
        foreach ($allCsc as $csc) {
            $caseId = (int)$csc['case_id'];
            $unit = $caseUnitById[$caseId] ?? ((string)($csc['unit'] ?? '') ?: 'ยังไม่ระบุ');
            if ($selectedUnit !== '' && $unit !== $selectedUnit) {
                continue;
            }
            $cscDate = self::resolveCscDate($csc, $caseDateById[$caseId] ?? '');
            if (!self::matchesYearMonth($cscDate, $selectedYear, $selectedMonth)) {
                continue;
            }
            ++$disciplineGroup['total'];
            $dispatchKey = (string)($csc['dispatch_status'] ?? '');
            if (isset($disciplineGroup[$dispatchKey])) {
                ++$disciplineGroup[$dispatchKey];
            }
            $penaltyStage = $csc['penalty_stage'] ?? null;
            if (is_string($penaltyStage) && isset($disciplineGroup[$penaltyStage])) {
                ++$disciplineGroup['penalties_total'];
                ++$disciplineGroup[$penaltyStage];
                if (in_array($penaltyStage, ['agenda', 'pending_vote', 'resolved'], true)) {
                    ++$disciplineGroup['in_review'];
                }
            }
        }

        // SLA tracker (tracks within 30 days or overdue, scoped by RBAC + active filters)
        $items = [];
        $overdue = 0;
        $within7Days = 0;
        $byProcess = [];
        foreach ($allDeadlines as $track) {
            $caseId = (int)($track['case_id'] ?? 0);
            $unit = $caseUnitById[$caseId] ?? '';
            if ($selectedUnit !== '' && $unit !== $selectedUnit) {
                continue;
            }
            try {
                $due = CalendarDate::parse((string)$track['effective_due']);
            } catch (InvalidArgumentException) {
                continue;
            }
            $dueIso = $due->format('Y-m-d');
            if (!self::matchesYearMonth($dueIso, $selectedYear, $selectedMonth)) {
                continue;
            }
            $left = (int)$today->diff($due)->format('%r%a');
            if ($left <= 30) {
                $items[] = $track + ['left' => $left, 'unit' => $unit];
            }
            $type = (string)($track['track_type'] ?? '');
            if (TrackType::tryFrom($type) !== null) {
                $byProcess[$type] ??= ['overdue' => 0, 'within_7_days' => 0];
                if ($left < 0) {
                    ++$overdue;
                    ++$byProcess[$type]['overdue'];
                } elseif ($left <= 7) {
                    ++$within7Days;
                    ++$byProcess[$type]['within_7_days'];
                }
            }
        }

        $legacyCounts = $this->cases->dashboardCounts($scope);
        $stats = [
            'total' => $casesGroup['total'],
            'discipline' => $stageDiscipline,
            'closed' => $stageClosed,
            'subjects' => (int)($legacyCounts['subjects'] ?? 0),
        ];

        $groups = [
            'cases' => $casesGroup,
            'investigations' => $investigationsGroup,
            'inquiries' => $inquiriesGroup,
            'discipline' => $disciplineGroup,
        ];

        $sla = [
            'overdue' => $overdue,
            'within_7_days' => $within7Days,
            'within_30_days' => count($items),
            'by_process' => $byProcess,
        ];

        $options = [
            'unit' => $unitOptions,
            'month' => self::THAI_MONTHS,
            'year' => $yearOptions,
        ];

        $charts = [
            'case_types' => self::buildCaseTypesChart($caseTypeCounts, $investigationsGroup, $inquiriesGroup),
            'monthly' => self::buildMonthlyChart($monthlyCounts, $selectedMonth),
        ];

        return compact('stats', 'groups', 'charts', 'items', 'sla', 'filters', 'options', 'hasActiveFilters');
    }

    /**
     * Build Chart 1 aggregate view model: case/offense categories + dossier process types.
     *
     * @param array<string,int> $caseTypeCounts
     * @param array<string,int> $investigationsGroup
     * @param array<string,int> $inquiriesGroup
     * @return array<string,mixed>
     */
    private static function buildCaseTypesChart(
        array $caseTypeCounts,
        array $investigationsGroup,
        array $inquiriesGroup,
    ): array {
        arsort($caseTypeCounts, SORT_NUMERIC);
        $total = array_sum($caseTypeCounts);
        $max = $caseTypeCounts !== [] ? max($caseTypeCounts) : 0;
        $items = [];
        $idx = 0;
        foreach ($caseTypeCounts as $label => $count) {
            $pct = $total > 0 ? round(($count / $total) * 100, 1) : 0.0;
            $barPct = $max > 0 ? max(6, (int)round(($count / $max) * 100)) : 0;
            $items[] = [
                'label' => $label,
                'count' => $count,
                'percent' => $pct,
                'bar_pct' => $barPct,
                'color' => self::CHART_COLORS[$idx % count(self::CHART_COLORS)],
            ];
            ++$idx;
        }

        $nonserious = (int)($inquiriesGroup['in_progress_nonserious'] ?? 0) + (int)($inquiriesGroup['completed_nonserious'] ?? 0);
        $serious = (int)($inquiriesGroup['in_progress_serious'] ?? 0) + (int)($inquiriesGroup['completed_serious'] ?? 0);
        $investigation = (int)($investigationsGroup['total'] ?? 0);

        return [
            'total' => $total,
            'items' => $items,
            'dossier_types' => [
                'investigation' => $investigation,
                'nonserious' => $nonserious,
                'serious' => $serious,
                'total' => $investigation + $nonserious + $serious,
            ],
        ];
    }

    /**
     * Build Chart 2 aggregate view model: monthly case counts (ม.ค.–ธ.ค.) + peak-month caption.
     *
     * @param array<string,int> $monthlyCounts
     * @return array<string,mixed>
     */
    private static function buildMonthlyChart(array $monthlyCounts, string $selectedMonth): array
    {
        $total = array_sum($monthlyCounts);
        $max = $monthlyCounts !== [] ? max($monthlyCounts) : 0;
        $peakMonths = [];
        if ($max > 0) {
            foreach ($monthlyCounts as $mKey => $count) {
                if ($count === $max) {
                    $peakMonths[] = self::THAI_MONTHS[$mKey] ?? $mKey;
                }
            }
        }

        $months = [];
        foreach (self::THAI_MONTHS as $mKey => $fullLabel) {
            $mKeyStr = sprintf('%02d', (int)$mKey);
            $count = (int)($monthlyCounts[$mKey] ?? 0);
            $heightPct = ($max > 0 && $count > 0) ? max(8, (int)round(($count / $max) * 100)) : 0;
            $months[] = [
                'key' => $mKeyStr,
                'short_label' => self::THAI_MONTH_SHORT[$mKey] ?? $mKeyStr,
                'full_label' => $fullLabel,
                'count' => $count,
                'height_pct' => $heightPct,
                'is_selected' => $selectedMonth !== '' && $selectedMonth === $mKeyStr,
                'is_peak' => $max > 0 && $count === $max,
            ];
        }

        return [
            'total' => $total,
            'max' => $max,
            'selected_month' => $selectedMonth,
            'months' => $months,
            'peak_label' => implode(', ', $peakMonths),
            'peak_count' => $max,
        ];
    }

    /** @param array<string,mixed> $case */
    private static function resolveCaseUnit(array $case): string
    {
        $u1 = trim((string)($case['unit_level1'] ?? ''));
        if ($u1 !== '') {
            return $u1;
        }
        $u = trim((string)($case['unit'] ?? ''));
        return $u !== '' ? $u : 'ยังไม่ระบุ';
    }

    /** @param array<string,mixed> $csc */
    private static function resolveCscDate(array $csc, string $fallbackCaseDate): string
    {
        foreach (['finished_date', 'order_date', 'kk_resolution_date', 'csc_receipt_date', 'agency_dispatch_date'] as $field) {
            $iso = self::extractIsoDate((string)($csc[$field] ?? ''));
            if ($iso !== '') {
                return $iso;
            }
        }
        return $fallbackCaseDate;
    }

    private static function extractIsoDate(string $value): string
    {
        $trimmed = trim($value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $trimmed, $m) === 1) {
            return $m[1];
        }
        return '';
    }

    /** @param array<int,bool> $years */
    private static function collectYear(array &$years, string $isoDate): void
    {
        if (preg_match('/^(\d{4})-\d{2}-\d{2}$/', $isoDate, $m) === 1) {
            $yr = (int)$m[1];
            if ($yr >= 2000 && $yr <= 2100) {
                $years[$yr] = true;
            }
        }
    }

    private static function normalizeMonth(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return '';
        }
        $month = (int)$trimmed;
        return ($month >= 1 && $month <= 12) ? sprintf('%02d', $month) : '';
    }

    private static function normalizeYear(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || !ctype_digit($trimmed)) {
            return '';
        }
        $year = (int)$trimmed;
        if ($year >= 2500 && $year <= 2650) {
            $year -= 543;
        }
        return ($year >= 2000 && $year <= 2100) ? (string)$year : '';
    }

    private static function matchesYearMonth(string $isoDate, string $year, string $month): bool
    {
        if ($year === '' && $month === '') {
            return true;
        }
        if ($isoDate === '' || strlen($isoDate) < 7) {
            return false;
        }
        if ($year !== '' && substr($isoDate, 0, 4) !== $year) {
            return false;
        }
        if ($month !== '' && substr($isoDate, 5, 2) !== $month) {
            return false;
        }
        return true;
    }
}
