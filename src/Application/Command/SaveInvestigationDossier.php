<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Domain\CaseFile\InvestigationOptions;
use App\Domain\Workflow\TrackType;
use App\Infrastructure\Persistence\Repository\{CaseRepository, InvestigationDossierRepository, TrackRepository};
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Atomic create/update command for Investigation Dossiers (สร้าง/แก้ไขสำนวนสืบสวน).
 * Manages nested repeatable Investigation Teams (Level 1) + per-team Time Extensions (Level 2)
 * and automatically appends immutable Section 4 activity logs.
 */
final readonly class SaveInvestigationDossier
{
    public function __construct(
        private TransactionManager $transactions,
        private WriteAccess $access,
        private InvestigationDossierRepository $dossiers,
        private CaseRepository $cases,
        private TrackRepository $tracks,
        private CaseAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *   id:int,
     *   created:bool,
     *   dossier:array<string,mixed>,
     *   suspects:list<array<string,mixed>>,
     *   teams:list<array<string,mixed>>,
     *   activity_logs:list<array<string,mixed>>
     * }
     */
    public function run(User $user, array $data): array
    {
        try {
            return $this->transactions->run(function () use ($user, $data): array {
                $actor = $this->access->editor($user);

                $existingId = $data['dossier_id'];
                $beforeDossier = null;
                $beforeSuspects = [];
                $beforeTeams = [];

                if ($existingId !== null) {
                    $beforeDossier = $this->dossiers->find($existingId);
                    if ($beforeDossier === null) {
                        throw new WriteFailure('ไม่พบสำนวนสืบสวนที่ต้องการแก้ไข', 404);
                    }
                    $createdBy = (string)($beforeDossier['created_by_id'] ?? '');
                    if ($createdBy === '' || $createdBy !== $actor->scope->actorId) {
                        throw new AccessDeniedException();
                    }
                    foreach ($this->dossiers->linkedCaseIds($existingId) as $priorCaseId) {
                        $this->access->editor($user, $priorCaseId);
                    }
                    $beforeSuspects = $this->dossiers->suspects($existingId);
                    $beforeTeams = $this->dossiers->teamsWithDetails($existingId);
                }

                // Verify actor has write permission on every linked Intake case.
                $linkedCaseNumbers = [];
                foreach ($data['case_ids'] as $caseId) {
                    $this->access->editor($user, $caseId);
                    $caseRow = $this->cases->find($caseId);
                    if ($caseRow === null) {
                        throw new WriteFailure('ไม่พบเรื่องในทะเบียนเรื่องที่เลือก', 404);
                    }
                    $linkedCaseNumbers[] = (string)($caseRow['เลขที่สำนวน'] ?: '#' . $caseId);
                }

                // Enforce unique dossier code.
                $duplicate = $this->dossiers->findByCode($data['dossier_code']);
                if ($duplicate !== null && (int)$duplicate['id'] !== $existingId) {
                    throw new WriteFailure('รหัสสำนวนสืบสวนนี้มีอยู่ในระบบแล้ว กรุณาระบุรหัสอื่น', 422);
                }

                $now = $this->clock->withTimeZone('Asia/Bangkok')->now();
                $nowIso = $now->format('Y-m-d H:i:s');
                $isCreate = $beforeDossier === null;

                if ($isCreate) {
                    $dossierId = $this->dossiers->create($data, $actor->scope->actorId, $actor->name, $nowIso);
                } else {
                    $dossierId = (int)$beforeDossier['id'];
                    $this->dossiers->update($dossierId, $data, $nowIso);
                }

                $this->dossiers->syncCases($dossierId, $data['case_ids']);
                $inputSuspects = $data['suspect_mode'] === 'known' ? $data['suspects'] : [];
                $persistedSuspects = $this->dossiers->syncSuspects($dossierId, $inputSuspects, $nowIso);

                // Build client_key -> persisted suspect ID map for team suspect scope binding
                $clientKeyToSuspectId = [];
                foreach ($inputSuspects as $idx => $inRow) {
                    if (isset($persistedSuspects[$idx])) {
                        $sid = (int)$persistedSuspects[$idx]['id'];
                        $clientKeyToSuspectId[$inRow['client_key']] = $sid;
                        $clientKeyToSuspectId['id_' . $sid] = $sid;
                        $clientKeyToSuspectId[(string)$sid] = $sid;
                    }
                }

                $persistedTeams = $this->dossiers->syncTeams(
                    $dossierId,
                    $data['action_type'] === 'conduct' ? $data['teams'] : [],
                    $clientKeyToSuspectId,
                    $actor->scope->actorId,
                    $actor->name,
                    $nowIso
                );

                // Sync linked Intake cases' fact track and case_type so Menu 1-3 remain consistent.
                $this->syncLinkedCases($data, $persistedTeams);

                // Automatically append immutable Section 4 activity logs.
                if ($isCreate) {
                    $this->appendCreateLogs($dossierId, $data, $linkedCaseNumbers, $persistedTeams, $actor->scope->actorId, $actor->name, $nowIso);
                } else {
                    $this->appendUpdateLogs(
                        $dossierId,
                        $beforeDossier,
                        $beforeSuspects,
                        $beforeTeams,
                        $data,
                        $persistedSuspects,
                        $persistedTeams,
                        $actor->scope->actorId,
                        $actor->name,
                        $nowIso
                    );
                }

                // Record system-level audit on primary linked case inside the same transaction.
                $this->audit->record(
                    $data['case_ids'][0],
                    $isCreate ? 'create_investigation_dossier' : 'update_investigation_dossier',
                    json_encode([
                        'dossier_id' => $dossierId,
                        'dossier_code' => $data['dossier_code'],
                        'case_ids' => $data['case_ids'],
                        'suspect_mode' => $data['suspect_mode'],
                        'suspect_count' => count($persistedSuspects),
                        'action_type' => $data['action_type'],
                        'team_count' => count($persistedTeams),
                        'skip_reason_category' => $data['skip_reason_category'],
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                );

                $savedDossier = $this->dossiers->find($dossierId);
                $formattedTeams = array_map(
                    static fn (array $team): array => self::formatTeam($team),
                    $persistedTeams
                );
                $logs = array_map(
                    static fn (array $log): array => self::formatLog($log),
                    $this->dossiers->activityLogs($dossierId)
                );

                return [
                    'id' => $dossierId,
                    'created' => $isCreate,
                    'dossier' => $savedDossier,
                    'suspects' => $persistedSuspects,
                    'teams' => $formattedTeams,
                    'activity_logs' => $logs,
                ];
            });
        } catch (PDOException $error) {
            if (in_array(((int)($error->errorInfo[1] ?? 0)) & 255, [5, 6], true)) {
                throw new WriteFailure('สำนวนกำลังถูกบันทึก กรุณาลองอีกครั้ง', 503);
            }
            throw $error;
        }
    }

    /** @param list<array<string,mixed>> $persistedTeams */
    private function syncLinkedCases(array $data, array $persistedTeams): void
    {
        $primaryTeam = $persistedTeams[0] ?? null;
        foreach ($data['case_ids'] as $caseId) {
            $case = $this->cases->find($caseId);
            if ($case === null) {
                continue;
            }
            if (($data['dossier_type'] ?? '') !== '') {
                $this->cases->setType($caseId, $data['dossier_type'], $data['dossier_type_other'] ?? '');
            }

            $stage = (string)($case['stage'] ?? '');
            $hasDiscipline = $this->tracks->disciplineForCase($caseId) !== [];
            if (!$hasDiscipline) {
                $invClosure = $this->cases->evaluateInvestigationClosure($caseId);
                if ($invClosure['is_closed']) {
                    $closedDate = $invClosure['closed_date'] !== ''
                        ? $invClosure['closed_date']
                        : $this->clock->withTimeZone('Asia/Bangkok')->now()->format('Y-m-d');
                    $this->cases->setStage($caseId, 'closed', $closedDate);
                } elseif ($stage === '' || $stage === 'case_info' || $stage === 'legacy' || $stage === 'closed') {
                    $this->cases->setStage($caseId, 'fact_finding', null);
                }
            }

            $trackId = $this->tracks->ensureFirst($caseId, TrackType::Fact);
            if ($data['action_type'] === 'skip') {
                $this->tracks->saveProcessMode($trackId, 'skip', $data['skip_reason_category']);
                $this->tracks->saveSchedule($trackId, [
                    'acknowledged_date' => '',
                    'first_meeting_date' => '',
                    'start_date' => '',
                    'duration_days' => 0,
                    'due_date' => '',
                    'start_override_reason' => '',
                ]);
            } elseif ($primaryTeam !== null) {
                $method = (string)$primaryTeam['investigation_method'];
                $this->tracks->saveProcessMode($trackId, $method, '');
                if (InvestigationOptions::isCommitteeMethod($method)) {
                    $this->tracks->saveSchedule($trackId, [
                        'acknowledged_date' => (string)$primaryTeam['chair_acknowledged_date'],
                        'first_meeting_date' => (string)$primaryTeam['first_meeting_date'],
                        'start_date' => (string)$primaryTeam['count_start_date'],
                        'duration_days' => (int)$primaryTeam['total_cumulative_days'],
                        'due_date' => (string)$primaryTeam['effective_due_date'],
                        'start_override_reason' => '',
                    ]);
                } else {
                    $this->tracks->saveSchedule($trackId, [
                        'acknowledged_date' => '',
                        'first_meeting_date' => '',
                        'start_date' => (string)$primaryTeam['action_start_date'],
                        'duration_days' => (int)$primaryTeam['extension_days_total'],
                        'due_date' => (string)$primaryTeam['effective_due_date'],
                        'start_override_reason' => '',
                    ]);
                }
            }
        }
    }

    /**
     * @param list<string> $linkedCaseNumbers
     * @param list<array<string,mixed>> $persistedTeams
     */
    private function appendCreateLogs(
        int $dossierId,
        array $data,
        array $linkedCaseNumbers,
        array $persistedTeams,
        string $actorId,
        string $actorName,
        string $nowIso,
    ): void {
        $defNote = ($data['dossier_definition'] ?? '') !== ''
            ? sprintf(' นิยาม “%s”', $data['dossier_definition'])
            : '';

        // 1. สร้างสำนวนสืบสวน
        $this->dossiers->appendActivityLog(
            $dossierId,
            'dossier_created',
            InvestigationOptions::EVENT_LABELS['dossier_created'],
            sprintf(
                'สร้างสำนวนสืบสวน รหัส %s%s เชื่อมโยงเรื่องจากทะเบียนเรื่องจำนวน %d เรื่อง (%s)',
                $data['dossier_code'],
                $defNote,
                count($linkedCaseNumbers),
                implode(', ', $linkedCaseNumbers)
            ),
            [
                'dossier_code' => $data['dossier_code'],
                'dossier_definition' => $data['dossier_definition'] ?? '',
                'case_ids' => $data['case_ids'],
                'case_numbers' => $linkedCaseNumbers,
            ],
            $actorId,
            $actorName,
            $nowIso
        );

        // 2. ข้อมูลผู้ถูกกล่าวหา
        if ($data['suspect_mode'] === 'unknown') {
            $suspectDesc = 'ยังไม่ทราบตัวผู้กระทำผิด';
            $suspectMeta = ['suspect_mode' => 'unknown', 'suspects' => []];
        } else {
            $aliases = array_map(static fn (array $s): string => $s['alias_name'], $data['suspects']);
            $suspectDesc = sprintf(
                'ระบุข้อมูลผู้ถูกกล่าวหา จำนวน %d ราย (%s)',
                count($aliases),
                implode(', ', $aliases)
            );
            $suspectMeta = ['suspect_mode' => 'known', 'suspect_count' => count($aliases), 'aliases' => $aliases];
        }
        $this->dossiers->appendActivityLog(
            $dossierId,
            'suspect_updated',
            InvestigationOptions::EVENT_LABELS['suspect_updated'],
            $suspectDesc,
            $suspectMeta,
            $actorId,
            $actorName,
            $nowIso
        );

        // 3. วิธีดำเนินการสืบสวน, ชุดสืบสวน, การขยายเวลา และผลการสืบสวน
        if ($data['action_type'] === 'skip') {
            $ref = $data['skip_reference_doc'] !== '' ? ' · อ้างอิง: ' . $data['skip_reference_doc'] : '';
            $this->dossiers->appendActivityLog(
                $dossierId,
                'action_method_updated',
                InvestigationOptions::EVENT_LABELS['action_method_updated'],
                sprintf('เลือกวิธีดำเนินการ “ไม่ต้องดำเนินการสืบสวน” — เหตุผลตามระเบียบ: %s%s', $data['skip_reason_category'], $ref),
                ['sub_event' => 'skip_selected', 'skip_reason_category' => $data['skip_reason_category']],
                $actorId,
                $actorName,
                $nowIso
            );
            return;
        }

        foreach ($persistedTeams as $team) {
            $this->dossiers->appendActivityLog(
                $dossierId,
                'action_method_updated',
                InvestigationOptions::EVENT_LABELS['action_method_updated'],
                $this->describeTeamEvent('เพิ่ม', $team),
                [
                    'sub_event' => 'team_added',
                    'team_id' => (int)$team['id'],
                    'team_no' => (int)$team['team_no'],
                    'team_definition' => (string)$team['team_definition'],
                    'dossier_type' => (string)($team['dossier_type'] ?? ''),
                    'investigation_method' => (string)$team['investigation_method'],
                ],
                $actorId,
                $actorName,
                $nowIso
            );

            foreach ($team['extensions'] as $ext) {
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'extension_updated',
                    InvestigationOptions::EVENT_LABELS['extension_updated'],
                    $this->describeExtensionEvent('บันทึกขยายระยะเวลา', (int)$team['team_no'], $ext),
                    [
                        'sub_event' => 'extension_added',
                        'team_id' => (int)$team['id'],
                        'team_no' => (int)$team['team_no'],
                        'extension_no' => (int)$ext['extension_no'],
                        'additional_days' => (int)$ext['additional_days'],
                        'new_due_date' => (string)$ext['new_due_date'],
                    ],
                    $actorId,
                    $actorName,
                    $nowIso
                );
            }

            if (!empty($team['result']['has_result'])) {
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'result_reported',
                    InvestigationOptions::EVENT_LABELS['result_reported'],
                    $this->describeResultEvent('บันทึกผลการสืบสวน', (int)$team['team_no'], $team['result']),
                    [
                        'sub_event' => 'result_recorded',
                        'team_id' => (int)$team['id'],
                        'team_no' => (int)$team['team_no'],
                        'report_outcome' => (string)($team['result']['report_outcome'] ?? ''),
                        'report_severity' => (string)($team['result']['report_severity'] ?? ''),
                        'commander_decision' => (string)($team['result']['commander_decision'] ?? ''),
                        'item_count' => count($team['result']['items'] ?? []),
                    ],
                    $actorId,
                    $actorName,
                    $nowIso
                );
            }
        }
    }

    private function appendUpdateLogs(
        int $dossierId,
        array $beforeDossier,
        array $beforeSuspects,
        array $beforeTeams,
        array $data,
        array $afterSuspects,
        array $afterTeams,
        string $actorId,
        string $actorName,
        string $nowIso,
    ): void {
        // Suspect registry change detection
        $beforeMode = (string)$beforeDossier['suspect_mode'];
        $afterMode = $data['suspect_mode'];
        $beforeNorm = $this->normalizeSuspectsForDiff($beforeSuspects);
        $afterNorm = $this->normalizeSuspectsForDiff($afterSuspects);

        if ($beforeMode !== $afterMode || $beforeNorm !== $afterNorm) {
            $desc = $this->describeSuspectChange($beforeMode, $afterMode, $beforeSuspects, $afterSuspects);
            $this->dossiers->appendActivityLog(
                $dossierId,
                'suspect_updated',
                InvestigationOptions::EVENT_LABELS['suspect_updated'],
                $desc,
                [
                    'from_mode' => $beforeMode,
                    'to_mode' => $afterMode,
                    'before_count' => count($beforeSuspects),
                    'after_count' => count($afterSuspects),
                ],
                $actorId,
                $actorName,
                $nowIso
            );
        }

        // Section 2 change detection (Skip vs Teams, Extensions & Results)
        $beforeActionType = (string)$beforeDossier['action_type'];
        $afterActionType = $data['action_type'];

        if ($afterActionType === 'skip') {
            $skipChanged = $beforeActionType !== 'skip'
                || (string)$beforeDossier['skip_reason_category'] !== $data['skip_reason_category']
                || (string)$beforeDossier['skip_reason_detail'] !== $data['skip_reason_detail']
                || (string)$beforeDossier['skip_reference_doc'] !== $data['skip_reference_doc'];
            if ($skipChanged) {
                $ref = $data['skip_reference_doc'] !== '' ? ' · อ้างอิง: ' . $data['skip_reference_doc'] : '';
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'action_method_updated',
                    InvestigationOptions::EVENT_LABELS['action_method_updated'],
                    sprintf('เลือกวิธีดำเนินการ “ไม่ต้องดำเนินการสืบสวน” — เหตุผลตามระเบียบ: %s%s', $data['skip_reason_category'], $ref),
                    ['sub_event' => 'skip_selected', 'skip_reason_category' => $data['skip_reason_category']],
                    $actorId,
                    $actorName,
                    $nowIso
                );
            }
            return;
        }

        $beforeById = [];
        foreach ($beforeTeams as $bt) {
            $beforeById[(int)$bt['id']] = $bt;
        }
        $afterById = [];
        foreach ($afterTeams as $at) {
            $afterById[(int)$at['id']] = $at;
        }

        // Detect added & updated teams, extensions, and result reports inside each team
        foreach ($afterTeams as $team) {
            $tid = (int)$team['id'];
            if (!isset($beforeById[$tid])) {
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'action_method_updated',
                    InvestigationOptions::EVENT_LABELS['action_method_updated'],
                    $this->describeTeamEvent('เพิ่ม', $team),
                    [
                        'sub_event' => 'team_added',
                        'team_id' => $tid,
                        'team_no' => (int)$team['team_no'],
                        'team_definition' => (string)$team['team_definition'],
                        'dossier_type' => (string)($team['dossier_type'] ?? ''),
                        'investigation_method' => (string)$team['investigation_method'],
                    ],
                    $actorId,
                    $actorName,
                    $nowIso
                );
                foreach ($team['extensions'] as $ext) {
                    $this->dossiers->appendActivityLog(
                        $dossierId,
                        'extension_updated',
                        InvestigationOptions::EVENT_LABELS['extension_updated'],
                        $this->describeExtensionEvent('บันทึกขยายระยะเวลา', (int)$team['team_no'], $ext),
                        [
                            'sub_event' => 'extension_added',
                            'team_id' => $tid,
                            'team_no' => (int)$team['team_no'],
                            'extension_no' => (int)$ext['extension_no'],
                            'additional_days' => (int)$ext['additional_days'],
                            'new_due_date' => (string)$ext['new_due_date'],
                        ],
                        $actorId,
                        $actorName,
                        $nowIso
                    );
                }
                if (!empty($team['result']['has_result'])) {
                    $this->dossiers->appendActivityLog(
                        $dossierId,
                        'result_reported',
                        InvestigationOptions::EVENT_LABELS['result_reported'],
                        $this->describeResultEvent('บันทึกผลการสืบสวน', (int)$team['team_no'], $team['result']),
                        [
                            'sub_event' => 'result_recorded',
                            'team_id' => $tid,
                            'team_no' => (int)$team['team_no'],
                            'report_outcome' => (string)($team['result']['report_outcome'] ?? ''),
                            'report_severity' => (string)($team['result']['report_severity'] ?? ''),
                            'commander_decision' => (string)($team['result']['commander_decision'] ?? ''),
                            'item_count' => count($team['result']['items'] ?? []),
                        ],
                        $actorId,
                        $actorName,
                        $nowIso
                    );
                }
                continue;
            }

            $prev = $beforeById[$tid];
            if ($this->teamCoreSnapshot($prev) !== $this->teamCoreSnapshot($team)) {
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'action_method_updated',
                    InvestigationOptions::EVENT_LABELS['action_method_updated'],
                    $this->describeTeamEvent('แก้ไข', $team),
                    [
                        'sub_event' => 'team_updated',
                        'team_id' => $tid,
                        'team_no' => (int)$team['team_no'],
                        'team_definition' => (string)$team['team_definition'],
                        'dossier_type' => (string)($team['dossier_type'] ?? ''),
                        'investigation_method' => (string)$team['investigation_method'],
                    ],
                    $actorId,
                    $actorName,
                    $nowIso
                );
            }

            // Diff extensions within this existing team
            $prevExtsById = [];
            foreach ($prev['extensions'] as $pe) {
                $prevExtsById[(int)$pe['id']] = $pe;
            }
            foreach ($team['extensions'] as $ext) {
                $eid = (int)$ext['id'];
                if (!isset($prevExtsById[$eid])) {
                    $this->dossiers->appendActivityLog(
                        $dossierId,
                        'extension_updated',
                        InvestigationOptions::EVENT_LABELS['extension_updated'],
                        $this->describeExtensionEvent('บันทึกขยายระยะเวลา', (int)$team['team_no'], $ext),
                        [
                            'sub_event' => 'extension_added',
                            'team_id' => $tid,
                            'team_no' => (int)$team['team_no'],
                            'extension_no' => (int)$ext['extension_no'],
                            'additional_days' => (int)$ext['additional_days'],
                            'new_due_date' => (string)$ext['new_due_date'],
                        ],
                        $actorId,
                        $actorName,
                        $nowIso
                    );
                } elseif ($this->extensionSnapshot($prevExtsById[$eid]) !== $this->extensionSnapshot($ext)) {
                    $this->dossiers->appendActivityLog(
                        $dossierId,
                        'extension_updated',
                        InvestigationOptions::EVENT_LABELS['extension_updated'],
                        $this->describeExtensionEvent('แก้ไขการขยายระยะเวลา', (int)$team['team_no'], $ext),
                        [
                            'sub_event' => 'extension_updated',
                            'team_id' => $tid,
                            'team_no' => (int)$team['team_no'],
                            'extension_no' => (int)$ext['extension_no'],
                            'additional_days' => (int)$ext['additional_days'],
                            'new_due_date' => (string)$ext['new_due_date'],
                        ],
                        $actorId,
                        $actorName,
                        $nowIso
                    );
                }
            }

            // Diff result reporting within this existing team
            $prevResult = $prev['result'] ?? InvestigationDossierRepository::emptyTeamResult();
            $currResult = $team['result'] ?? InvestigationDossierRepository::emptyTeamResult();
            if ($this->resultSnapshot($prevResult) !== $this->resultSnapshot($currResult)) {
                $verb = empty($prevResult['has_result']) ? 'บันทึกผลการสืบสวน' : 'แก้ไขผลการสืบสวน';
                $desc = empty($currResult['has_result'])
                    ? sprintf('ล้างข้อมูลผลการสืบสวน ชุดสืบสวนที่ %d', (int)$team['team_no'])
                    : $this->describeResultEvent($verb, (int)$team['team_no'], $currResult);
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'result_reported',
                    InvestigationOptions::EVENT_LABELS['result_reported'],
                    $desc,
                    [
                        'sub_event' => empty($currResult['has_result']) ? 'result_cleared' : 'result_updated',
                        'team_id' => $tid,
                        'team_no' => (int)$team['team_no'],
                        'report_outcome' => (string)($currResult['report_outcome'] ?? ''),
                        'report_severity' => (string)($currResult['report_severity'] ?? ''),
                        'commander_decision' => (string)($currResult['commander_decision'] ?? ''),
                        'item_count' => count($currResult['items'] ?? []),
                    ],
                    $actorId,
                    $actorName,
                    $nowIso
                );
            }
        }

        // Detect removed teams
        foreach ($beforeTeams as $prev) {
            $tid = (int)$prev['id'];
            if (!isset($afterById[$tid])) {
                $this->dossiers->appendActivityLog(
                    $dossierId,
                    'action_method_updated',
                    InvestigationOptions::EVENT_LABELS['action_method_updated'],
                    $this->describeTeamEvent('ลบ', $prev),
                    [
                        'sub_event' => 'team_removed',
                        'team_id' => $tid,
                        'team_no' => (int)$prev['team_no'],
                        'team_definition' => (string)$prev['team_definition'],
                        'dossier_type' => (string)($prev['dossier_type'] ?? ''),
                        'investigation_method' => (string)$prev['investigation_method'],
                    ],
                    $actorId,
                    $actorName,
                    $nowIso
                );
            }
        }
    }

    private function describeTeamEvent(string $verb, array $team): string
    {
        $teamNo = (int)$team['team_no'];
        $def = trim((string)($team['team_definition'] ?? ''));
        $methodLabel = InvestigationOptions::methodLabel((string)$team['investigation_method']);

        if ($def !== '') {
            return sprintf('%sชุดสืบสวนที่ %d "%s" (%s)', $verb, $teamNo, $def, $methodLabel);
        }
        return sprintf('%sชุดสืบสวนที่ %d (%s)', $verb, $teamNo, $methodLabel);
    }

    private function describeExtensionEvent(string $verb, int $teamNo, array $ext): string
    {
        $dueText = ($ext['new_due_date'] ?? '') !== '' ? (string)$ext['new_due_date'] : 'ยังไม่ระบุ';
        return sprintf(
            '%s ชุดสืบสวนที่ %d (ครั้งที่ %d) เพิ่ม %d วัน (ครบกำหนดใหม่: %s)',
            $verb,
            $teamNo,
            (int)$ext['extension_no'],
            (int)$ext['additional_days'],
            $dueText
        );
    }

    private function describeResultEvent(string $verb, int $teamNo, array $result): string
    {
        $parts = [];
        $outcome = (string)($result['report_outcome'] ?? '');
        if ($outcome !== '') {
            if ($outcome === 'มีมูล' && ($result['report_severity'] ?? '') !== '') {
                $parts[] = sprintf('ผลการสืบสวน: มีมูล (%s)', (string)$result['report_severity']);
            } elseif ($outcome === 'อื่นๆ' && ($result['report_outcome_other'] ?? '') !== '') {
                $parts[] = sprintf('ผลการสืบสวน: อื่นๆ (%s)', (string)$result['report_outcome_other']);
            } else {
                $parts[] = sprintf('ผลการสืบสวน: %s', $outcome);
            }
        }
        $cmd = (string)($result['commander_decision'] ?? '');
        if ($cmd !== '') {
            $cmdText = $cmd === 'อื่นๆ' && ($result['commander_decision_other'] ?? '') !== ''
                ? sprintf('อื่นๆ (%s)', (string)$result['commander_decision_other'])
                : $cmd;
            $parts[] = sprintf('ผู้สั่งแต่งตั้ง: %s', $cmdText);
        }
        $itemCount = count($result['items'] ?? []);
        if ($itemCount > 0) {
            $parts[] = sprintf('ผลรายคณะ/บุคคล %d รายการ', $itemCount);
        }

        $detail = $parts !== [] ? ' — ' . implode(' · ', $parts) : '';
        return sprintf('%s ชุดสืบสวนที่ %d%s', $verb, $teamNo, $detail);
    }

    private function teamCoreSnapshot(array $team): array
    {
        return [
            'team_definition' => (string)($team['team_definition'] ?? ''),
            'dossier_type' => (string)($team['dossier_type'] ?? ''),
            'dossier_type_other' => (string)($team['dossier_type_other'] ?? ''),
            'investigation_method' => (string)($team['investigation_method'] ?? ''),
            'action_start_date' => (string)($team['action_start_date'] ?? ''),
            'action_remarks' => (string)($team['action_remarks'] ?? ''),
            'order_number' => (string)($team['order_number'] ?? ''),
            'order_date' => (string)($team['order_date'] ?? ''),
            'chair_acknowledged_date' => (string)($team['chair_acknowledged_date'] ?? ''),
            'first_meeting_date' => (string)($team['first_meeting_date'] ?? ''),
            'duration_days' => (int)($team['duration_days'] ?? 0),
            'count_start_date' => (string)($team['count_start_date'] ?? ''),
            'due_date' => (string)($team['due_date'] ?? ''),
            'assigned_suspect_ids' => array_values(array_map('intval', $team['assigned_suspect_ids'] ?? [])),
        ];
    }

    private function resultSnapshot(array $result): array
    {
        if (empty($result['has_result'])) {
            return ['has_result' => false];
        }
        $items = [];
        foreach ($result['items'] ?? [] as $item) {
            $sids = array_values(array_map('intval', $item['suspect_ids'] ?? []));
            sort($sids);
            $items[] = [
                'report_outcome' => (string)($item['report_outcome'] ?? ''),
                'report_outcome_other' => (string)($item['report_outcome_other'] ?? ''),
                'commander_decision' => (string)($item['commander_decision'] ?? ''),
                'commander_decision_other' => (string)($item['commander_decision_other'] ?? ''),
                'suspect_ids' => $sids,
            ];
        }
        return [
            'has_result' => true,
            'report_doc_number' => (string)($result['report_doc_number'] ?? ''),
            'report_doc_date' => (string)($result['report_doc_date'] ?? ''),
            'report_outcome' => (string)($result['report_outcome'] ?? ''),
            'report_outcome_other' => (string)($result['report_outcome_other'] ?? ''),
            'report_severity' => (string)($result['report_severity'] ?? ''),
            'submission_doc_number' => (string)($result['submission_doc_number'] ?? ''),
            'submission_doc_date' => (string)($result['submission_doc_date'] ?? ''),
            'directive_doc_number' => (string)($result['directive_doc_number'] ?? ''),
            'directive_date' => (string)($result['directive_date'] ?? ''),
            'commander_decision' => (string)($result['commander_decision'] ?? ''),
            'commander_decision_other' => (string)($result['commander_decision_other'] ?? ''),
            'items' => $items,
        ];
    }

    private function extensionSnapshot(array $ext): array
    {
        return [
            'approval_doc_number' => (string)($ext['approval_doc_number'] ?? ''),
            'approval_date' => (string)($ext['approval_date'] ?? ''),
            'additional_days' => (int)($ext['additional_days'] ?? 0),
            'new_due_date' => (string)($ext['new_due_date'] ?? ''),
            'reason' => (string)($ext['reason'] ?? ''),
        ];
    }

    private function describeSuspectChange(
        string $beforeMode,
        string $afterMode,
        array $beforeSuspects,
        array $afterSuspects,
    ): string {
        if ($beforeMode === 'unknown' && $afterMode === 'known') {
            $aliases = array_map(static fn (array $s): string => (string)$s['alias_name'], $afterSuspects);
            return sprintf(
                'เปลี่ยนสถานะจาก “ยังไม่ทราบตัวผู้กระทำผิด” เป็น “ทราบตัวผู้กระทำผิด” และระบุผู้ถูกกล่าวหาจำนวน %d ราย (%s)',
                count($aliases),
                implode(', ', $aliases)
            );
        }
        if ($beforeMode === 'known' && $afterMode === 'unknown') {
            return 'เปลี่ยนสถานะจาก “ทราบตัวผู้กระทำผิด” เป็น “ยังไม่ทราบตัวผู้กระทำผิด”';
        }

        $beforeById = [];
        foreach ($beforeSuspects as $row) {
            $beforeById[(int)$row['id']] = $row;
        }
        $afterById = [];
        foreach ($afterSuspects as $row) {
            $afterById[(int)$row['id']] = $row;
        }

        $added = [];
        $updated = [];
        foreach ($afterById as $id => $row) {
            if (!isset($beforeById[$id])) {
                $added[] = (string)$row['alias_name'];
                continue;
            }
            $prev = $beforeById[$id];
            if (
                $prev['alias_name'] !== $row['alias_name']
                || $prev['personnel_type'] !== $row['personnel_type']
                || ($prev['other_personnel_type'] ?? '') !== ($row['other_personnel_type'] ?? '')
                || ($prev['other_agency_name'] ?? '') !== ($row['other_agency_name'] ?? '')
                || $prev['current_status'] !== $row['current_status']
                || $prev['remarks'] !== $row['remarks']
            ) {
                $updated[] = sprintf('%s (%s)', (string)$row['alias_name'], (string)$row['current_status']);
            }
        }

        $removed = [];
        foreach ($beforeById as $id => $row) {
            if (!isset($afterById[$id])) {
                $removed[] = (string)$row['alias_name'];
            }
        }

        $parts = [];
        if ($added !== []) {
            $parts[] = sprintf('เพิ่มผู้ถูกกล่าวหาใหม่จำนวน %d ราย (%s)', count($added), implode(', ', $added));
        }
        if ($updated !== []) {
            $parts[] = sprintf('ปรับปรุงข้อมูลผู้ถูกกล่าวหา (%s)', implode(', ', $updated));
        }
        if ($removed !== []) {
            $parts[] = sprintf('นำรายชื่อผู้ถูกกล่าวหาออกจำนวน %d ราย (%s)', count($removed), implode(', ', $removed));
        }

        return $parts !== []
            ? implode(' · ', $parts)
            : 'ปรับปรุงข้อมูลรายชื่อผู้ถูกกล่าวหา (ทราบตัวผู้กระทำผิด)';
    }

    private function normalizeSuspectsForDiff(array $suspects): array
    {
        $rows = [];
        foreach ($suspects as $row) {
            $rows[] = [
                'id' => (int)($row['id'] ?? 0),
                'alias_name' => (string)($row['alias_name'] ?? ''),
                'personnel_type' => (string)($row['personnel_type'] ?? ''),
                'other_personnel_type' => (string)($row['other_personnel_type'] ?? ''),
                'other_agency_name' => (string)($row['other_agency_name'] ?? ''),
                'current_status' => (string)($row['current_status'] ?? ''),
                'remarks' => (string)($row['remarks'] ?? ''),
            ];
        }
        return $rows;
    }

    public static function formatLog(array $log): array
    {
        return $log + [
            'timestamp_display' => self::formatTimestamp((string)($log['occurred_at'] ?? '')),
        ];
    }

    public static function formatTeam(array $team): array
    {
        $type = (string)($team['dossier_type'] ?? '');
        $typeOther = (string)($team['dossier_type_other'] ?? '');
        $typeDisplay = $type !== ''
            ? ($typeOther !== '' ? sprintf('%s (%s)', $type, $typeOther) : $type)
            : '';

        $result = $team['result'] ?? InvestigationDossierRepository::emptyTeamResult();
        $resultSummary = '';
        if (!empty($result['has_result'])) {
            $parts = [];
            $outcome = (string)($result['report_outcome'] ?? '');
            if ($outcome !== '') {
                if ($outcome === 'มีมูล' && ($result['report_severity'] ?? '') !== '') {
                    $parts[] = sprintf('มีมูล (%s)', (string)$result['report_severity']);
                } elseif ($outcome === 'อื่นๆ' && ($result['report_outcome_other'] ?? '') !== '') {
                    $parts[] = sprintf('อื่นๆ (%s)', (string)$result['report_outcome_other']);
                } else {
                    $parts[] = $outcome;
                }
            }
            $cmd = (string)($result['commander_decision'] ?? '');
            if ($cmd !== '') {
                $parts[] = $cmd === 'อื่นๆ' && ($result['commander_decision_other'] ?? '') !== ''
                    ? sprintf('ผู้สั่งแต่งตั้ง: %s', (string)$result['commander_decision_other'])
                    : sprintf('ผู้สั่งแต่งตั้ง: %s', $cmd);
            }
            $itemCount = count($result['items'] ?? []);
            if ($itemCount > 0) {
                $parts[] = sprintf('รายบุคคล/คณะ %d รายการ', $itemCount);
            }
            $resultSummary = implode(' · ', $parts) ?: 'บันทึกผลแล้ว';
        }

        return $team + [
            'method_label' => InvestigationOptions::methodLabel((string)($team['investigation_method'] ?? '')),
            'dossier_type_display' => $typeDisplay,
            'result_summary' => $resultSummary,
            'created_display' => self::formatTimestamp((string)($team['created_at'] ?? '')),
        ];
    }

    public static function formatRound(array $round): array
    {
        return $round + [
            'method_label' => ($round['action_type'] ?? '') === 'skip'
                ? 'ไม่ต้องดำเนินการสืบสวน'
                : InvestigationOptions::methodLabel((string)($round['investigation_method'] ?? '')),
            'created_display' => self::formatTimestamp((string)($round['created_at'] ?? '')),
            'reported_display' => ($round['reported_at'] ?? '') !== ''
                ? self::formatTimestamp((string)$round['reported_at'])
                : '',
        ];
    }

    private static function formatTimestamp(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, new DateTimeZone('Asia/Bangkok'));
        return $dt !== false ? $dt->format('d/m/Y H:i') : $raw;
    }
}
