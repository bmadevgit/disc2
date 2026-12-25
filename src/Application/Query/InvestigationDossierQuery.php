<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Application\Command\SaveInvestigationDossier;
use App\Domain\Access\{AccessRole, CaseScope};
use App\Domain\CaseFile\InvestigationOptions;
use App\Infrastructure\Persistence\Repository\{CaseRepository, InvestigationDossierRepository};
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

/** Scoped read models for Create/Edit Investigation Dossier pages and API responses. */
final readonly class InvestigationDossierQuery
{
    public function __construct(
        private InvestigationDossierRepository $dossiers,
        private CaseRepository $cases,
        private ClockInterface $clock,
    ) {
    }

    public function generateNextCode(): string
    {
        $now = $this->clock->withTimeZone('Asia/Bangkok')->now();
        $buddhistYear = (int)$now->format('Y') + 543;
        $month = $now->format('m');
        $sequence = str_pad((string)$this->dossiers->nextSequence(), 5, '0', STR_PAD_LEFT);
        return sprintf('INV-%d%s-%s', $buddhistYear, $month, $sequence);
    }

    /**
     * Load a dossier for view/edit, verifying case scope access.
     * Returns ['status' => 404|403] on missing/denied access, or ['status' => 200, ...].
     */
    public function loadForReader(int $dossierId, CaseScope $scope, ?int $selectedRoundNo = null): array
    {
        $dossier = $this->dossiers->find($dossierId);
        if ($dossier === null) {
            return ['status' => $scope->hasRole(AccessRole::Executive) ? 404 : 403];
        }

        $linkedIds = $this->dossiers->linkedCaseIds($dossierId);
        $isCreator = ($dossier['created_by_id'] ?? '') !== '' && (string)$dossier['created_by_id'] === $scope->actorId;
        $canWrite = $isCreator;

        if ($scope->hasRole(AccessRole::Executive) || $isCreator) {
            $canRead = true;
        } elseif ($linkedIds === []) {
            $canRead = false;
        } else {
            $canRead = true;
            foreach ($linkedIds as $caseId) {
                $access = $this->cases->access($caseId);
                if ($access === null || !$scope->canRead($access)) {
                    $canRead = false;
                    break;
                }
            }
        }

        if ($canWrite && $linkedIds !== []) {
            foreach ($linkedIds as $caseId) {
                $access = $this->cases->access($caseId);
                if ($access === null || !$scope->canWrite($access)) {
                    $canWrite = false;
                    break;
                }
            }
        }

        if (!$canRead) {
            return ['status' => 403];
        }

        $suspects = $this->dossiers->suspects($dossierId);
        $teams = array_map(
            static fn (array $team): array => SaveInvestigationDossier::formatTeam($team),
            $this->dossiers->teamsWithDetails($dossierId)
        );
        $logs = array_map(
            static fn (array $log): array => SaveInvestigationDossier::formatLog($log),
            $this->dossiers->activityLogs($dossierId)
        );

        $isLocked = $this->dossiers->isLockedFromModification($dossierId);

        return [
            'status' => 200,
            'edit' => $canWrite && !$isLocked,
            'is_owner' => $canWrite,
            'is_locked' => $isLocked,
            'dossier' => $dossier,
            'linked_case_ids' => $linkedIds,
            'linked_cases' => $this->dossiers->linkedCases($dossierId),
            'suspects' => $suspects,
            'teams' => $teams,
            'activity_logs' => $logs,
        ];
    }

    /**
     * List all saved investigation dossiers visible to the user's scope.
     *
     * @return list<array<string,mixed>>
     */
    public function listVisible(CaseScope $scope): array
    {
        $visibleCases = [];
        foreach ($this->cases->visibleTo($scope) as $case) {
            $visibleCases[(int)$case['id']] = $case;
        }

        $results = [];
        foreach ($this->dossiers->all() as $dossier) {
            $dossierId = (int)$dossier['id'];
            $linkedIds = $this->dossiers->linkedCaseIds($dossierId);
            $isCreator = ($dossier['created_by_id'] ?? '') !== '' && (string)$dossier['created_by_id'] === $scope->actorId;
            if (!$scope->hasRole(AccessRole::Executive) && !$isCreator) {
                if ($linkedIds === []) {
                    continue;
                }
                $allVisible = true;
                foreach ($linkedIds as $cid) {
                    if (!isset($visibleCases[$cid])) {
                        $allVisible = false;
                        break;
                    }
                }
                if (!$allVisible) {
                    continue;
                }
            }

            $linkedCases = $this->dossiers->linkedCases($dossierId);
            $suspects = array_map(
                static fn (array $s): array => self::enrichSuspect($s),
                $this->dossiers->suspects($dossierId)
            );
            $suspectsById = [];
            foreach ($suspects as $suspect) {
                if (isset($suspect['id'])) {
                    $suspectsById[(int)$suspect['id']] = $suspect;
                }
            }
            $rawTeams = array_map(
                static fn (array $team): array => SaveInvestigationDossier::formatTeam($team),
                $this->dossiers->teamsWithDetails($dossierId)
            );
            $logs = $this->dossiers->activityLogs($dossierId);
            $lifecycle = $this->dossiers->lifecycleStatus($dossierId);
            $isForwarded = $lifecycle['is_forwarded'];
            $isClosed = $lifecycle['is_closed'];
            $isSkipped = ($dossier['action_type'] ?? '') === 'skip';
            $isInProgress = !$isSkipped && !$isClosed && !$isForwarded;
            $isLocked = $isForwarded || $isClosed;
            $dossierTypes = self::collectDossierTypes($dossier, $rawTeams);
            $deadline = $this->summarizeDeadline($dossier, $rawTeams, $lifecycle);
            $statusMeta = self::resolveStatusMeta($isForwarded, $isClosed, $isSkipped);
            $suspectSummary = self::summarizeSuspects($suspects, (string)($dossier['suspect_mode'] ?? 'unknown'));
            $hasExplicitTeamSuspects = false;
            foreach ($rawTeams as $rawTeam) {
                if (!empty($rawTeam['assigned_suspect_ids'])) {
                    $hasExplicitTeamSuspects = true;
                    break;
                }
            }
            $teams = array_map(
                fn (array $team): array => $this->enrichTeamForModal($team, $dossier, $lifecycle, $deadline, $suspectsById, $hasExplicitTeamSuspects),
                $rawTeams
            );

            $results[] = $dossier + [
                'dossier_id' => $dossierId,
                'can_edit' => $isCreator,
                'is_forwarded' => $isForwarded,
                'is_closed' => $isClosed,
                'is_skipped' => $isSkipped,
                'is_in_progress' => $isInProgress,
                'is_locked' => $isLocked,
                'can_modify' => $isCreator && !$isLocked,
                'status_key' => $statusMeta['key'],
                'status_label' => $statusMeta['label'],
                'status_pill_class' => $statusMeta['pill_class'],
                'dossier_types' => $dossierTypes,
                'linked_case_ids' => $linkedIds,
                'linked_cases' => $linkedCases,
                'suspects' => $suspects,
                'suspect_count' => count($suspects),
                'suspect_latest_status' => $suspectSummary['latest_status'],
                'suspect_latest_status_pill_class' => $suspectSummary['latest_status_pill_class'],
                'suspect_status_extra_count' => $suspectSummary['extra_status_count'],
                'suspect_status_summary' => $suspectSummary['status_summary'],
                'teams' => $teams,
                'team_count' => count($teams),
                'activity_count' => count($logs),
                'primary_case_id' => $linkedIds[0] ?? null,
                'start_date' => $deadline['start_date'],
                'latest_due_date' => $deadline['latest_due_date'],
                'completed_date' => $deadline['completed_date'],
                'completed_label' => $deadline['completed_label'],
                'elapsed_days' => $deadline['elapsed_days'],
                'elapsed_label' => $deadline['elapsed_label'],
                'remaining_days' => $deadline['remaining_days'],
                'remaining_label' => $deadline['remaining_label'],
                'remaining_tone' => $deadline['remaining_tone'],
                'duration_pill_tone' => $deadline['duration_pill_tone'],
            ];
        }

        return $results;
    }

    /**
     * Scoped index view model for /investigations with 5 KPI stats and search/date/status filtering.
     *
     * @param array<string,mixed> $parameters
     * @return array{
     *   savedDossiers:list<array<string,mixed>>,
     *   stats:array{total:int,in_progress:int,skip:int,closed:int,forwarded:int},
     *   filters:array{q:string,status:string,date:string,date_from:string,date_to:string},
     *   options:array{date:array<string,string>}
     * }
     */
    public function fetchIndex(CaseScope $scope, array $parameters): array
    {
        $filters = [];
        foreach (['q', 'status', 'date', 'date_from', 'date_to'] as $key) {
            $filters[$key] = is_string($parameters[$key] ?? null) ? trim($parameters[$key]) : '';
        }
        if (!in_array($filters['status'], ['', 'in_progress', 'skip', 'closed', 'forwarded'], true)) {
            $filters['status'] = '';
        }
        if (!in_array($filters['date'], ['', 'start', 'due', 'completed'], true)) {
            $filters['date'] = '';
        }
        $options = [
            'date' => [
                'start' => 'วันที่เริ่มดำเนินการ / วันเริ่มนับ',
                'due' => 'วันที่ครบกำหนด',
                'completed' => 'วันที่ยุติเรื่อง / ส่งสอบสวน',
            ],
        ];
        $dateFrom = self::validIsoDate($filters['date_from']);
        $dateTo = self::validIsoDate($filters['date_to']);
        $hasDateRange = $dateFrom !== '' || $dateTo !== '';

        $all = $this->listVisible($scope);
        $stats = [
            'total' => 0,
            'in_progress' => 0,
            'skip' => 0,
            'closed' => 0,
            'forwarded' => 0,
        ];

        $savedDossiers = [];
        foreach ($all as $item) {
            ++$stats['total'];
            if (!empty($item['is_in_progress'])) {
                ++$stats['in_progress'];
            }
            if (!empty($item['is_skipped'])) {
                ++$stats['skip'];
            }
            if (!empty($item['is_closed'])) {
                ++$stats['closed'];
            }
            if (!empty($item['is_forwarded'])) {
                ++$stats['forwarded'];
            }

            if ($filters['status'] === 'in_progress' && empty($item['is_in_progress'])) {
                continue;
            }
            if ($filters['status'] === 'skip' && empty($item['is_skipped'])) {
                continue;
            }
            if ($filters['status'] === 'closed' && empty($item['is_closed'])) {
                continue;
            }
            if ($filters['status'] === 'forwarded' && empty($item['is_forwarded'])) {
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
                    (string)($item['dossier_code'] ?? ''),
                    (string)($item['dossier_definition'] ?? ''),
                    (string)($item['skip_reason_category'] ?? ''),
                    ...($item['dossier_types'] ?? []),
                ];
                foreach ($item['linked_cases'] ?? [] as $lc) {
                    $tokens[] = (string)($lc['เลขที่สำนวน'] ?? '');
                    $tokens[] = (string)($lc['preliminary_allegation'] ?? '');
                    $tokens[] = (string)($lc['unit'] ?? '');
                }
                foreach ($item['suspects'] ?? [] as $s) {
                    $tokens[] = (string)($s['alias_name'] ?? '');
                }
                if (mb_stripos(implode(' ', $tokens), $filters['q']) === false) {
                    continue;
                }
            }

            $savedDossiers[] = $item;
        }

        return compact('savedDossiers', 'stats', 'filters', 'options');
    }

    /** @return array<string,mixed> */
    private static function enrichSuspect(array $suspect): array
    {
        $type = trim((string)($suspect['personnel_type'] ?? ''));
        $group = InvestigationOptions::personnelGroup($type);
        $otherType = trim((string)($suspect['other_personnel_type'] ?? ''));
        $otherAgency = trim((string)($suspect['other_agency_name'] ?? ''));
        $detailParts = [];
        if ($otherType !== '') {
            $detailParts[] = $otherType;
        }
        if ($otherAgency !== '') {
            $detailParts[] = 'สังกัด: ' . $otherAgency;
        }
        $status = trim((string)($suspect['current_status'] ?? ''));
        return $suspect + [
            'personnel_group' => $group,
            'personnel_detail' => implode(' · ', $detailParts),
            'status_pill_class' => self::suspectStatusPillClass($status),
        ];
    }

    private static function suspectStatusPillClass(string $status): string
    {
        return match ($status) {
            'ปฏิบัติงานอยู่', 'ปฏิบัติราชการอยู่' => 'workflow-clear',
            'พักราชการ/พักงาน', 'ถูกสั่งพักราชการ', 'ให้ออกจากราชการ/งานไว้ก่อน', 'โอนย้าย' => 'pill-tone-amber',
            'ถูกปลดออก/ไล่ออก/เลิกจ้าง', 'ให้ออกจากราชการ/งาน' => 'pill-tone-red',
            default => 'workflow-neutral',
        };
    }

    /** @return array{key:string,label:string,pill_class:string} */
    private static function resolveStatusMeta(bool $isForwarded, bool $isClosed, bool $isSkipped): array
    {
        if ($isForwarded) {
            return ['key' => 'forwarded', 'label' => 'ส่งสอบสวน', 'pill_class' => 'pill-tone-green'];
        }
        if ($isClosed) {
            return ['key' => 'closed', 'label' => 'ยุติเรื่อง', 'pill_class' => 'pill-tone-green'];
        }
        if ($isSkipped) {
            return ['key' => 'skip', 'label' => 'งดสืบสวน', 'pill_class' => 'pill-tone-amber'];
        }
        return ['key' => 'in_progress', 'label' => 'อยู่ระหว่างดำเนินการ', 'pill_class' => 'pill-tone-blue'];
    }

    /**
     * Summarize suspect statuses for the modal KPI strip.
     *
     * @param list<array<string,mixed>> $suspects
     * @return array{
     *   latest_status:string,
     *   latest_status_pill_class:string,
     *   extra_status_count:int,
     *   status_summary:list<array{status:string,count:int,pill_class:string}>
     * }
     */
    private static function summarizeSuspects(array $suspects, string $suspectMode): array
    {
        if ($suspectMode !== 'known' || $suspects === []) {
            return [
                'latest_status' => 'ยังไม่ทราบตัวผู้กระทำผิด',
                'latest_status_pill_class' => 'workflow-neutral',
                'extra_status_count' => 0,
                'status_summary' => [],
            ];
        }

        $counts = [];
        $latestRow = null;
        foreach ($suspects as $row) {
            $status = trim((string)($row['current_status'] ?? ''));
            if ($status === '') {
                $status = 'ยังไม่ทราบสถานภาพ';
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;

            if ($latestRow === null) {
                $latestRow = $row;
            } else {
                $currUpdated = (string)($row['updated_at'] ?? '');
                $prevUpdated = (string)($latestRow['updated_at'] ?? '');
                $currId = (int)($row['id'] ?? 0);
                $prevId = (int)($latestRow['id'] ?? 0);
                if ($currUpdated > $prevUpdated || ($currUpdated === $prevUpdated && $currId > $prevId)) {
                    $latestRow = $row;
                }
            }
        }

        $latestStatus = trim((string)($latestRow['current_status'] ?? ''));
        if ($latestStatus === '') {
            $latestStatus = 'ยังไม่ทราบสถานภาพ';
        }

        $summary = [];
        foreach ($counts as $statusLabel => $count) {
            $summary[] = [
                'status' => $statusLabel,
                'count' => $count,
                'pill_class' => self::suspectStatusPillClass($statusLabel),
            ];
        }

        return [
            'latest_status' => $latestStatus,
            'latest_status_pill_class' => self::suspectStatusPillClass($latestStatus),
            'extra_status_count' => max(0, count($counts) - 1),
            'status_summary' => $summary,
        ];
    }

    /**
     * Enrich a formatted team with linked suspect details, result-item suspect aliases,
     * and per-team duration breakdown (elapsed/remaining/completed).
     *
     * @param array<string,mixed> $team
     * @param array<string,mixed> $dossier
     * @param array{is_forwarded:bool,is_closed:bool,earliest_case_received:string,latest_case_closed:string,earliest_inquiry_date:string} $lifecycle
     * @param array<string,mixed> $dossierDeadline
     * @param array<int,array<string,mixed>> $suspectsById
     * @return array<string,mixed>
     */
    private function enrichTeamForModal(
        array $team,
        array $dossier,
        array $lifecycle,
        array $dossierDeadline,
        array $suspectsById,
        bool $hasExplicitTeamSuspects = false,
    ): array {
        $assignedSuspects = [];
        foreach ($team['assigned_suspect_ids'] ?? [] as $sid) {
            $sidInt = (int)$sid;
            if (isset($suspectsById[$sidInt])) {
                $assignedSuspects[] = $suspectsById[$sidInt];
            }
        }
        if (
            $assignedSuspects === []
            && !$hasExplicitTeamSuspects
            && ($dossier['suspect_mode'] ?? '') === 'known'
            && $suspectsById !== []
        ) {
            $assignedSuspects = array_values($suspectsById);
        }

        $result = $team['result'] ?? [];
        if (is_array($result) && !empty($result['items']) && is_array($result['items'])) {
            foreach ($result['items'] as $idx => $ri) {
                $names = [];
                foreach ($ri['suspect_ids'] ?? [] as $sid) {
                    $sidInt = (int)$sid;
                    if (isset($suspectsById[$sidInt])) {
                        $alias = trim((string)($suspectsById[$sidInt]['alias_name'] ?? ''));
                        if ($alias !== '') {
                            $names[] = $alias;
                        }
                    }
                }
                $result['items'][$idx]['suspect_names'] = $names;
            }
            $team['result'] = $result;
        }

        $team['assigned_suspects'] = $assignedSuspects;
        $team['duration'] = $this->summarizeTeamDuration($team, $lifecycle, $dossierDeadline);
        return $team;
    }

    /**
     * Compute per-team elapsed/remaining/completed duration breakdown using the same
     * BMA day-1 inclusive counting and pill tone rules as the main table.
     *
     * @param array<string,mixed> $team
     * @param array{is_forwarded:bool,is_closed:bool,earliest_case_received:string,latest_case_closed:string,earliest_inquiry_date:string} $lifecycle
     * @param array<string,mixed> $dossierDeadline
     * @return array{
     *   state:string,
     *   start_date:string,
     *   due_date:string,
     *   completed_date:string,
     *   completed_label:string,
     *   elapsed_days:?int,
     *   elapsed_label:string,
     *   remaining_days:?int,
     *   remaining_label:string,
     *   pill_tone:string
     * }
     */
    private function summarizeTeamDuration(array $team, array $lifecycle, array $dossierDeadline): array
    {
        $tz = new DateTimeZone('Asia/Bangkok');
        $startDate = '';
        foreach (['count_start_date', 'action_start_date', 'order_date'] as $field) {
            $candidate = self::validIsoDate((string)($team[$field] ?? ''));
            if ($candidate !== '') {
                $startDate = $candidate;
                break;
            }
        }
        $dueDate = self::validIsoDate((string)($team['effective_due_date'] ?? ($team['due_date'] ?? '')));

        $res = is_array($team['result'] ?? null) ? $team['result'] : [];
        $teamTerminated = InvestigationDossierRepository::isTeamResultTerminallyClosed($res);
        $isForwarded = $lifecycle['is_forwarded'] && !$teamTerminated;
        $isClosed = $teamTerminated || ($lifecycle['is_closed'] && !$lifecycle['is_forwarded']);

        if ($isForwarded || $isClosed) {
            $completedDate = self::resolveTeamCompletedDate($res, $isForwarded, $lifecycle, (string)($dossierDeadline['completed_date'] ?? ''));
            $completedLabel = $isForwarded ? 'ส่งสอบสวน' : 'ยุติเรื่อง';
            $elapsedDays = self::inclusiveElapsedDays($startDate, $completedDate, $tz);
            $elapsedLabel = $elapsedDays !== null ? sprintf('ใช้เวลาทั้งหมด %d วัน', $elapsedDays) : '-';
            return [
                'state' => $isForwarded ? 'forwarded' : 'closed',
                'start_date' => $startDate,
                'due_date' => $dueDate,
                'completed_date' => $completedDate,
                'completed_label' => $completedLabel,
                'elapsed_days' => $elapsedDays,
                'elapsed_label' => $elapsedLabel,
                'remaining_days' => null,
                'remaining_label' => '-',
                'pill_tone' => 'green',
            ];
        }

        $today = $this->clock->withTimeZone($tz)->now()->setTime(0, 0, 0);
        $todayIso = $today->format('Y-m-d');
        $elapsedDays = self::inclusiveElapsedDays($startDate, $todayIso, $tz);
        $elapsedLabel = $elapsedDays !== null ? sprintf('ใช้ไปแล้ว %d วัน', $elapsedDays) : '-';

        $remainingDays = null;
        $remainingLabel = '-';
        if ($dueDate !== '') {
            $dueDt = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate, $tz);
            if ($dueDt !== false && $dueDt->format('Y-m-d') === $dueDate) {
                $remainingDays = (int)$today->diff($dueDt)->format('%r%a');
                $remainingLabel = self::formatRemainingLabel($remainingDays);
            }
        }

        return [
            'state' => 'in_progress',
            'start_date' => $startDate,
            'due_date' => $dueDate,
            'completed_date' => '',
            'completed_label' => '',
            'elapsed_days' => $elapsedDays,
            'elapsed_label' => $elapsedLabel,
            'remaining_days' => $remainingDays,
            'remaining_label' => $remainingLabel,
            'pill_tone' => self::durationPillTone(false, $remainingDays),
        ];
    }

    /**
     * @param array<string,mixed> $res
     * @param array{is_forwarded:bool,is_closed:bool,earliest_case_received:string,latest_case_closed:string,earliest_inquiry_date:string} $lifecycle
     */
    private static function resolveTeamCompletedDate(
        array $res,
        bool $isForwarded,
        array $lifecycle,
        string $fallbackCompletedDate,
    ): string {
        $dir = self::validIsoDate((string)($res['directive_date'] ?? ''));
        if ($dir !== '') {
            return $dir;
        }
        if ($isForwarded) {
            $inq = self::validIsoDate((string)($lifecycle['earliest_inquiry_date'] ?? ''));
            if ($inq !== '') {
                return $inq;
            }
        } else {
            $closed = self::validIsoDate((string)($lifecycle['latest_case_closed'] ?? ''));
            if ($closed !== '') {
                return $closed;
            }
        }
        foreach (['submission_doc_date', 'report_doc_date'] as $field) {
            $candidate = self::validIsoDate((string)($res[$field] ?? ''));
            if ($candidate !== '') {
                return $candidate;
            }
        }
        return self::validIsoDate($fallbackCompletedDate);
    }

    /** Inclusive day count where start day counts as day 1 per BMA workflow rule. */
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

    private static function formatRemainingLabel(int $days): string
    {
        if ($days < 0) {
            return sprintf('เกินกำหนด %d วัน', abs($days));
        }
        if ($days === 0) {
            return 'ครบกำหนดแล้ว';
        }
        return sprintf('เหลือ %d วัน', $days);
    }

    private static function durationPillTone(bool $isCompleted, ?int $remainingDays): string
    {
        if ($isCompleted) {
            return 'green';
        }
        if ($remainingDays === null) {
            return 'neutral';
        }
        if ($remainingDays < 0) {
            return 'red';
        }
        return $remainingDays <= 3 ? 'amber' : 'blue';
    }

    /**
     * Collect unique formatted dossier type labels across teams (falling back to dossier-level type).
     *
     * @param list<array<string,mixed>> $teams
     * @return list<string>
     */
    private static function collectDossierTypes(array $dossier, array $teams): array
    {
        $labels = [];
        foreach ($teams as $team) {
            $formatted = self::formatDossierType(
                (string)($team['dossier_type'] ?? ''),
                (string)($team['dossier_type_other'] ?? '')
            );
            if ($formatted !== '' && !in_array($formatted, $labels, true)) {
                $labels[] = $formatted;
            }
        }
        if ($labels === []) {
            $fallback = self::formatDossierType(
                (string)($dossier['dossier_type'] ?? ''),
                (string)($dossier['dossier_type_other'] ?? '')
            );
            if ($fallback !== '') {
                $labels[] = $fallback;
            }
        }
        return $labels;
    }

    private static function formatDossierType(string $type, string $other): string
    {
        $type = trim($type);
        $other = trim($other);
        if ($type === '') {
            return '';
        }
        if ($other !== '') {
            return sprintf('%s: %s', $type, $other);
        }
        return $type;
    }

    /**
     * Compute start date, latest effective due date, remaining days (for active dossiers),
     * and total elapsed days + closure/forwarding date (for closed or forwarded dossiers).
     *
     * @param list<array<string,mixed>> $teams
     * @param array{is_forwarded:bool,is_closed:bool,earliest_case_received:string,latest_case_closed:string,earliest_inquiry_date:string} $lifecycle
     * @return array{
     *   start_date:string,
     *   latest_due_date:string,
     *   completed_date:string,
     *   completed_label:string,
     *   elapsed_days:?int,
     *   elapsed_label:string,
     *   remaining_days:?int,
     *   remaining_label:string,
     *   remaining_tone:string,
     *   duration_pill_tone:string
     * }
     */
    private function summarizeDeadline(array $dossier, array $teams, array $lifecycle): array
    {
        $tz = new DateTimeZone('Asia/Bangkok');
        $startDate = self::resolveStartDate($dossier, $teams, $lifecycle);
        $isSkipped = ($dossier['action_type'] ?? '') === 'skip';
        $dueDates = [];
        if (!$isSkipped) {
            foreach ($teams as $team) {
                $candidate = self::validIsoDate((string)($team['effective_due_date'] ?? ($team['due_date'] ?? '')));
                if ($candidate !== '') {
                    $dueDates[] = $candidate;
                }
            }
            if ($dueDates === []) {
                $fallbackDue = self::validIsoDate((string)($dossier['due_date'] ?? ''));
                if ($fallbackDue !== '') {
                    $dueDates[] = $fallbackDue;
                }
            }
        }
        $latestDue = $dueDates !== [] ? max($dueDates) : '';

        $isForwarded = $lifecycle['is_forwarded'];
        $isClosed = $lifecycle['is_closed'];
        if ($isForwarded || $isClosed) {
            $completedDate = self::resolveCompletedDate($dossier, $teams, $lifecycle);
            $completedLabel = $isForwarded ? 'ส่งสอบสวน' : 'ยุติเรื่อง';
            $elapsedDays = self::inclusiveElapsedDays($startDate, $completedDate, $tz);
            $elapsedLabel = $elapsedDays !== null ? sprintf('ใช้เวลาทั้งหมด %d วัน', $elapsedDays) : '-';
            return [
                'start_date' => $startDate,
                'latest_due_date' => $latestDue,
                'completed_date' => $completedDate,
                'completed_label' => $completedLabel,
                'elapsed_days' => $elapsedDays,
                'elapsed_label' => $elapsedLabel,
                'remaining_days' => null,
                'remaining_label' => '-',
                'remaining_tone' => $isForwarded ? 'stage' : 'clear',
                'duration_pill_tone' => 'green',
            ];
        }

        if ($isSkipped) {
            return [
                'start_date' => $startDate,
                'latest_due_date' => '',
                'completed_date' => '',
                'completed_label' => '',
                'elapsed_days' => null,
                'elapsed_label' => '-',
                'remaining_days' => null,
                'remaining_label' => '-',
                'remaining_tone' => 'neutral',
                'duration_pill_tone' => 'neutral',
            ];
        }

        $today = $this->clock->withTimeZone($tz)->now()->setTime(0, 0, 0);
        $activeElapsedDays = self::inclusiveElapsedDays($startDate, $today->format('Y-m-d'), $tz);
        $activeElapsedLabel = $activeElapsedDays !== null ? sprintf('ใช้ไปแล้ว %d วัน', $activeElapsedDays) : '-';

        if ($latestDue === '') {
            return [
                'start_date' => $startDate,
                'latest_due_date' => '',
                'completed_date' => '',
                'completed_label' => '',
                'elapsed_days' => $activeElapsedDays,
                'elapsed_label' => $activeElapsedLabel,
                'remaining_days' => null,
                'remaining_label' => '-',
                'remaining_tone' => 'neutral',
                'duration_pill_tone' => 'neutral',
            ];
        }

        $due = DateTimeImmutable::createFromFormat('!Y-m-d', $latestDue, $tz);
        if ($due === false || $due->format('Y-m-d') !== $latestDue) {
            return [
                'start_date' => $startDate,
                'latest_due_date' => $latestDue,
                'completed_date' => '',
                'completed_label' => '',
                'elapsed_days' => $activeElapsedDays,
                'elapsed_label' => $activeElapsedLabel,
                'remaining_days' => null,
                'remaining_label' => '-',
                'remaining_tone' => 'neutral',
                'duration_pill_tone' => 'neutral',
            ];
        }

        $days = (int)$today->diff($due)->format('%r%a');
        $pillTone = self::durationPillTone(false, $days);
        if ($days < 0) {
            return [
                'start_date' => $startDate,
                'latest_due_date' => $latestDue,
                'completed_date' => '',
                'completed_label' => '',
                'elapsed_days' => $activeElapsedDays,
                'elapsed_label' => $activeElapsedLabel,
                'remaining_days' => $days,
                'remaining_label' => self::formatRemainingLabel($days),
                'remaining_tone' => 'alert',
                'duration_pill_tone' => $pillTone,
            ];
        }
        if ($days === 0) {
            return [
                'start_date' => $startDate,
                'latest_due_date' => $latestDue,
                'completed_date' => '',
                'completed_label' => '',
                'elapsed_days' => $activeElapsedDays,
                'elapsed_label' => $activeElapsedLabel,
                'remaining_days' => 0,
                'remaining_label' => self::formatRemainingLabel(0),
                'remaining_tone' => 'warn',
                'duration_pill_tone' => $pillTone,
            ];
        }
        return [
            'start_date' => $startDate,
            'latest_due_date' => $latestDue,
            'completed_date' => '',
            'completed_label' => '',
            'elapsed_days' => $activeElapsedDays,
            'elapsed_label' => $activeElapsedLabel,
            'remaining_days' => $days,
            'remaining_label' => self::formatRemainingLabel($days),
            'remaining_tone' => $days <= 7 ? 'warn' : 'clear',
            'duration_pill_tone' => $pillTone,
        ];
    }

    /** @param list<array<string,mixed>> $teams */
    private static function resolveStartDate(array $dossier, array $teams, array $lifecycle): string
    {
        $primary = [];
        $secondary = [];
        foreach ($teams as $team) {
            foreach (['count_start_date', 'action_start_date'] as $field) {
                $d = self::validIsoDate((string)($team[$field] ?? ''));
                if ($d !== '') {
                    $primary[] = $d;
                }
            }
            $ord = self::validIsoDate((string)($team['order_date'] ?? ''));
            if ($ord !== '') {
                $secondary[] = $ord;
            }
        }
        if ($primary !== []) {
            return min($primary);
        }
        if ($secondary !== []) {
            return min($secondary);
        }
        foreach (['count_start_date', 'action_start_date', 'order_date'] as $field) {
            $d = self::validIsoDate((string)($dossier[$field] ?? ''));
            if ($d !== '') {
                return $d;
            }
        }
        $received = self::validIsoDate((string)($lifecycle['earliest_case_received'] ?? ''));
        if ($received !== '') {
            return $received;
        }
        return self::validIsoDate(substr((string)($dossier['created_at'] ?? ''), 0, 10));
    }

    /** @param list<array<string,mixed>> $teams */
    private static function resolveCompletedDate(array $dossier, array $teams, array $lifecycle): string
    {
        $directives = [];
        $reports = [];
        foreach ($teams as $team) {
            $res = $team['result'] ?? [];
            if (!is_array($res)) {
                continue;
            }
            $dir = self::validIsoDate((string)($res['directive_date'] ?? ''));
            if ($dir !== '') {
                $directives[] = $dir;
            }
            foreach (['submission_doc_date', 'report_doc_date'] as $field) {
                $r = self::validIsoDate((string)($res[$field] ?? ''));
                if ($r !== '') {
                    $reports[] = $r;
                }
            }
        }
        if ($directives !== []) {
            return max($directives);
        }
        if ($lifecycle['is_forwarded']) {
            $inq = self::validIsoDate((string)($lifecycle['earliest_inquiry_date'] ?? ''));
            if ($inq !== '') {
                return $inq;
            }
        }
        if ($lifecycle['is_closed']) {
            $closed = self::validIsoDate((string)($lifecycle['latest_case_closed'] ?? ''));
            if ($closed !== '') {
                return $closed;
            }
        }
        if ($reports !== []) {
            return max($reports);
        }
        return self::validIsoDate(substr((string)($dossier['updated_at'] ?? ($dossier['created_at'] ?? '')), 0, 10));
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

    public function defaultDraft(): array
    {
        return [
            'id' => null,
            'dossier_code' => $this->generateNextCode(),
            'dossier_definition' => '',
            'dossier_type' => '',
            'dossier_type_other' => '',
            'suspect_mode' => 'unknown',
            'action_type' => 'conduct',
            'investigation_method' => 'fact_finding_committee',
            'action_start_date' => '',
            'action_remarks' => '',
            'order_number' => '',
            'order_date' => '',
            'chair_acknowledged_date' => '',
            'first_meeting_date' => '',
            'duration_days' => 30,
            'count_start_date' => '',
            'due_date' => '',
            'skip_reason_category' => '',
            'skip_reason_detail' => '',
            'skip_reference_doc' => '',
        ];
    }
}
