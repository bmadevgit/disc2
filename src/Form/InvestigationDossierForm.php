<?php

declare(strict_types=1);

namespace App\Form;

use App\Application\Command\WriteFailure;
use App\Domain\CaseFile\InvestigationOptions;
use App\Domain\Workflow\CalendarDate;
use InvalidArgumentException;

/**
 * Conditional form validator & normalizer for Create/Edit Investigation Dossier.
 * Supports 4-section architecture:
 * - Section 1: Dossier Basic Info (code, optional definition, linked cases)
 * - Section 2: Action Type (conduct/skip), repeatable Teams (with per-team dossier_type, method, suspects, result reporting modal, and time extensions)
 * - Section 3: Dossier Suspect Registry (0 suspects = unknown, >=1 suspects = known)
 */
final readonly class InvestigationDossierForm
{
    public function parse(array $input): array
    {
        $errors = [];

        $rawDossierId = $input['dossier_id'] ?? '';
        $dossierId = null;
        if ($rawDossierId !== '' && $rawDossierId !== null && $rawDossierId !== 0 && $rawDossierId !== '0') {
            $parsedId = filter_var($rawDossierId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsedId === false) {
                throw new WriteFailure('รหัสอ้างอิงสำนวนสืบสวนไม่ถูกต้อง', 404);
            }
            $dossierId = (int)$parsedId;
        }

        // === Section 1: ข้อมูลสำนวนเบื้องต้น ===
        $dossierCode = $this->text($input, 'dossier_code');
        if ($dossierCode === '') {
            $errors[] = 'กรุณาระบุรหัสสำนวนสืบสวน';
        }

        $dossierDefinition = $this->text($input, 'dossier_definition');
        if (mb_strlen($dossierDefinition) > 500) {
            $errors[] = 'นิยามสำนวนสืบสวนต้องไม่เกิน 500 ตัวอักษร';
        }

        $caseIds = $this->parseCaseIds($input['case_ids'] ?? null);
        if ($caseIds === []) {
            $errors[] = 'กรุณาเลือกเรื่องจากทะเบียนเรื่องอย่างน้อย 1 เรื่อง';
        }

        // Optional top-level legacy dossier_type fallback for backward-compatible callers
        $legacyDossierType = $this->text($input, 'dossier_type');
        $legacyDossierTypeOther = $this->text($input, 'dossier_type_other');

        // === Section 3: ข้อมูลผู้ถูกกล่าวหา (Dossier Suspect Registry) ===
        $rawSuspectMode = $this->text($input, 'suspect_mode');
        $rawSuspects = is_array($input['suspects'] ?? null) ? $input['suspects'] : [];

        // If caller explicitly marked suspect_mode='unknown', ignore any hidden legacy suspect rows.
        if ($rawSuspectMode === 'unknown') {
            $rawSuspects = [];
        }

        $suspects = [];
        $rowNumber = 0;
        foreach ($rawSuspects as $idx => $row) {
            if (!is_array($row)) {
                $errors[] = 'ข้อมูลผู้ถูกกล่าวหาไม่ถูกต้อง';
                continue;
            }
            ++$rowNumber;
            $sid = $this->optionalId($row['id'] ?? '', "รหัสผู้ถูกกล่าวหารายที่ {$rowNumber} ไม่ถูกต้อง", $errors);
            $clientKey = $this->text($row, 'client_key', $sid !== null ? 'id_' . $sid : 'row_' . $idx);
            $aliasName = $this->text($row, 'alias_name');
            $personnelType = $this->text($row, 'personnel_type');
            $otherPersonnelType = '';
            $otherAgencyName = '';
            $currentStatus = $this->text($row, 'current_status');
            $remarks = $this->text($row, 'remarks');

            if ($aliasName === '') {
                $errors[] = "กรุณาระบุชื่อสมมติผู้กระทำผิด รายที่ {$rowNumber}";
            }
            if ($personnelType === '') {
                $errors[] = "กรุณาเลือกประเภทข้าราชการหรือบุคลากร รายที่ {$rowNumber}";
            } elseif (!InvestigationOptions::isValidPersonnelType($personnelType)) {
                $errors[] = "ประเภทข้าราชการหรือบุคลากร รายที่ {$rowNumber} ไม่ถูกต้อง";
            } elseif (InvestigationOptions::requiresOtherPersonnelDetail($personnelType)) {
                $otherPersonnelType = $this->text($row, 'other_personnel_type');
                $otherAgencyName = $this->text($row, 'other_agency_name');
                if ($otherPersonnelType === '') {
                    $errors[] = "กรุณาระบุประเภทข้าราชการ/บุคลากรเพิ่มเติม รายที่ {$rowNumber}";
                }
            }

            if ($currentStatus === '') {
                $errors[] = "กรุณาเลือกสถานภาพปัจจุบัน รายที่ {$rowNumber}";
            } elseif (!InvestigationOptions::isValidSuspectStatus($currentStatus)) {
                $errors[] = "สถานภาพปัจจุบัน รายที่ {$rowNumber} ไม่ถูกต้อง";
            } elseif (InvestigationOptions::requiresRemarksForStatus($currentStatus) && $remarks === '') {
                $errors[] = "กรุณาระบุรายละเอียดสถานภาพปัจจุบันเพิ่มเติมในช่องหมายเหตุ รายที่ {$rowNumber}";
            }

            $suspects[] = [
                'id' => $sid,
                'client_key' => $clientKey,
                'alias_name' => $aliasName,
                'personnel_type' => $personnelType,
                'other_personnel_type' => $otherPersonnelType,
                'other_agency_name' => $otherAgencyName,
                'current_status' => $currentStatus,
                'remarks' => $remarks,
                'in_investigation_scope' => true,
            ];
        }

        $suspectMode = $suspects !== [] ? 'known' : 'unknown';

        // === Section 2: วิธีการดำเนินการสืบสวนข้อเท็จจริง (Teams + Results + Extensions OR Skip) ===
        $actionType = $this->text($input, 'action_type', 'conduct');
        if (!array_key_exists($actionType, InvestigationOptions::ACTION_TYPES)) {
            $errors[] = 'กรุณาเลือกแนวทางการดำเนินการสืบสวนข้อเท็จจริง';
            $actionType = 'conduct';
        }

        $teams = [];
        $skipReasonCategory = '';
        $skipReasonDetail = '';
        $skipReferenceDoc = '';

        if ($actionType === 'conduct') {
            $rawTeams = $input['teams'] ?? null;
            // Backward compatibility: if a flat single-team payload is posted without teams[], wrap it as Team 1.
            if ($rawTeams === null && array_key_exists('investigation_method', $input)) {
                $rawTeams = [[
                    'id' => $input['team_id'] ?? '',
                    'team_definition' => $input['team_definition'] ?? '',
                    'dossier_type' => $legacyDossierType,
                    'dossier_type_other' => $legacyDossierTypeOther,
                    'investigation_method' => $input['investigation_method'] ?? '',
                    'action_start_date' => $input['action_start_date'] ?? '',
                    'action_remarks' => $input['action_remarks'] ?? '',
                    'order_number' => $input['order_number'] ?? '',
                    'order_date' => $input['order_date'] ?? '',
                    'chair_acknowledged_date' => $input['chair_acknowledged_date'] ?? '',
                    'first_meeting_date' => $input['first_meeting_date'] ?? '',
                    'duration_days' => $input['duration_days'] ?? '30',
                    'count_start_date' => $input['count_start_date'] ?? '',
                    'due_date' => $input['due_date'] ?? '',
                    'target_suspect_keys_submitted' => array_key_exists('target_suspect_keys_submitted', $input) || array_key_exists('target_suspect_keys', $input) ? '1' : '',
                    'target_suspect_keys' => $input['target_suspect_keys'] ?? [],
                    'extensions' => $input['extensions'] ?? [],
                    'result' => $input['result'] ?? [],
                ]];
            }

            if (!is_array($rawTeams) || $rawTeams === []) {
                $errors[] = 'กรุณาระบุชุดสืบสวนอย่างน้อย 1 ชุด';
            } else {
                $teamIndex = 0;
                foreach ($rawTeams as $tIdx => $rawTeam) {
                    if (!is_array($rawTeam)) {
                        $errors[] = 'ข้อมูลชุดสืบสวนไม่ถูกต้อง';
                        continue;
                    }
                    ++$teamIndex;
                    $teams[] = $this->parseTeam($rawTeam, $teamIndex, (string)$tIdx, $legacyDossierType, $legacyDossierTypeOther, $errors);
                }
            }

            // Mirror selected team suspects onto suspect.in_investigation_scope for summary compatibility
            if ($suspectMode === 'known' && $teams !== []) {
                $anySelectedKeys = [];
                $anyExplicitScope = false;
                foreach ($teams as $team) {
                    if ($team['target_suspect_keys_submitted']) {
                        $anyExplicitScope = true;
                        foreach ($team['target_suspect_keys'] as $k) {
                            $anySelectedKeys[$k] = true;
                        }
                    }
                }
                if ($anyExplicitScope) {
                    foreach ($suspects as $sIdx => $s) {
                        $sidStr = $s['id'] !== null ? (string)$s['id'] : '';
                        $suspects[$sIdx]['in_investigation_scope'] = isset($anySelectedKeys[$s['client_key']])
                            || ($sidStr !== '' && isset($anySelectedKeys[$sidStr]));
                    }
                }
            }
        } else {
            // Option B: ไม่ต้องดำเนินการสืบสวน
            $skipReasonCategory = $this->text($input, 'skip_reason_category');
            if ($skipReasonCategory === '') {
                $errors[] = 'กรุณาเลือกประเภทเหตุผลตามระเบียบ';
            } elseif (!in_array($skipReasonCategory, InvestigationOptions::SKIP_REASON_CATEGORIES, true)) {
                $errors[] = 'ประเภทเหตุผลตามระเบียบไม่ถูกต้อง';
            }
            $skipReasonDetail = $this->text($input, 'skip_reason_detail');
            if ($skipReasonDetail === '') {
                $errors[] = 'กรุณาระบุรายละเอียดประกอบเหตุผลที่ไม่ต้องดำเนินการสืบสวน';
            }
            $skipReferenceDoc = $this->text($input, 'skip_reference_doc');
        }

        if ($errors !== []) {
            throw new WriteFailure(implode(' · ', $errors), 422);
        }

        // Primary team snapshot for dossier table columns (summary compatibility)
        $primaryTeam = $teams[0] ?? null;

        return [
            'dossier_id' => $dossierId,
            'dossier_code' => $dossierCode,
            'dossier_definition' => $dossierDefinition,
            'case_ids' => $caseIds,
            'dossier_type' => $primaryTeam['dossier_type'] ?? $legacyDossierType,
            'dossier_type_other' => $primaryTeam['dossier_type_other'] ?? ($primaryTeam === null ? $legacyDossierTypeOther : ''),
            'suspect_mode' => $suspectMode,
            'suspects' => $suspects,
            'action_type' => $actionType,
            'teams' => $teams,
            'investigation_method' => $primaryTeam['investigation_method'] ?? '',
            'action_start_date' => $primaryTeam['action_start_date'] ?? '',
            'action_remarks' => $primaryTeam['action_remarks'] ?? '',
            'order_number' => $primaryTeam['order_number'] ?? '',
            'order_date' => $primaryTeam['order_date'] ?? '',
            'chair_acknowledged_date' => $primaryTeam['chair_acknowledged_date'] ?? '',
            'first_meeting_date' => $primaryTeam['first_meeting_date'] ?? '',
            'duration_days' => $primaryTeam['duration_days'] ?? 0,
            'count_start_date' => $primaryTeam['count_start_date'] ?? '',
            'due_date' => $primaryTeam['effective_due_date'] ?? ($primaryTeam['due_date'] ?? ''),
            'skip_reason_category' => $skipReasonCategory,
            'skip_reason_detail' => $skipReasonDetail,
            'skip_reference_doc' => $skipReferenceDoc,
        ];
    }

    /** @param list<string> $errors */
    private function parseTeam(
        array $raw,
        int $teamNo,
        string $rawKey,
        string $legacyDossierType,
        string $legacyDossierTypeOther,
        array &$errors,
    ): array {
        $prefix = "ชุดสืบสวนที่ {$teamNo}";
        $teamId = $this->optionalId($raw['id'] ?? '', "{$prefix}: รหัสชุดสืบสวนไม่ถูกต้อง", $errors);
        $clientKey = $this->text($raw, 'client_key', $teamId !== null ? 'id_' . $teamId : 'team_' . $rawKey);

        // 1. นิยาม / ขอบเขตของชุด (Optional)
        $teamDefinition = $this->text($raw, 'team_definition');
        if (mb_strlen($teamDefinition) > 255) {
            $errors[] = "{$prefix}: นิยาม / ขอบเขตของชุดต้องไม่เกิน 255 ตัวอักษร";
        }

        // 2 & 3. ประเภทสำนวน + รายละเอียดเพิ่มเติม (กรณีเลือก "กรณีอื่น")
        $dossierType = array_key_exists('dossier_type', $raw)
            ? $this->text($raw, 'dossier_type')
            : $legacyDossierType;
        $dossierTypeOther = '';
        if ($dossierType === '') {
            $errors[] = "{$prefix}: กรุณาเลือกประเภทสำนวน";
        } elseif (!InvestigationOptions::isValidDossierType($dossierType)) {
            $errors[] = "{$prefix}: ประเภทสำนวนไม่ถูกต้อง";
        } elseif (InvestigationOptions::isOtherDossierType($dossierType)) {
            $dossierTypeOther = array_key_exists('dossier_type_other', $raw)
                ? $this->text($raw, 'dossier_type_other')
                : $legacyDossierTypeOther;
            if ($dossierTypeOther === '') {
                $errors[] = "{$prefix}: กรุณาระบุรายละเอียดประเภทสำนวนเพิ่มเติม (กรณีเลือก “กรณีอื่น”)";
            }
        }

        // 4. วิธีดำเนินการ
        $method = $this->text($raw, 'investigation_method');
        $actionStartDate = '';
        $actionRemarks = '';
        $orderNumber = '';
        $orderDate = '';
        $chairAcknowledgedDate = '';
        $firstMeetingDate = '';
        $durationDays = 30;
        $countStartDate = '';
        $dueDate = '';

        if ($method === '' || !array_key_exists($method, InvestigationOptions::INVESTIGATION_METHODS)) {
            $errors[] = "{$prefix}: กรุณาเลือกวิธีดำเนินการสืบสวนข้อเท็จจริง";
        } elseif (InvestigationOptions::isDirectMethod($method)) {
            $actionStartDate = $this->date($raw, 'action_start_date', "{$prefix} วันที่เริ่มดำเนินการ", $errors);
            if ($actionStartDate === '') {
                $errors[] = "{$prefix}: กรุณาระบุวันที่เริ่มดำเนินการ";
            }
            $actionRemarks = $this->text($raw, 'action_remarks');
            $durationDays = 0;
        } elseif (InvestigationOptions::isCommitteeMethod($method)) {
            $orderNumber = $this->text($raw, 'order_number');
            if ($orderNumber === '') {
                $errors[] = "{$prefix}: กรุณาระบุเลขที่คำสั่งแต่งตั้ง";
            }
            $orderDate = $this->date($raw, 'order_date', "{$prefix} วันที่คำสั่งแต่งตั้ง", $errors);
            if ($orderDate === '') {
                $errors[] = "{$prefix}: กรุณาระบุวันที่คำสั่งแต่งตั้ง";
            }
            $chairAcknowledgedDate = $this->date($raw, 'chair_acknowledged_date', "{$prefix} วันที่ประธานรับทราบคำสั่ง", $errors);
            $firstMeetingDate = $this->date($raw, 'first_meeting_date', "{$prefix} วันประชุมนัดแรก", $errors);

            $rawDuration = $this->text($raw, 'duration_days', '30');
            $parsedDuration = filter_var($rawDuration, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365000]]);
            if ($parsedDuration === false) {
                $errors[] = "{$prefix}: กรุณาระบุระยะเวลาตามคำสั่งเป็นจำนวนวันเต็มบวก";
            } else {
                $durationDays = (int)$parsedDuration;
            }

            $countStartDate = $this->date($raw, 'count_start_date', "{$prefix} วันที่เริ่มนับ", $errors);
            if ($countStartDate === '') {
                if ($chairAcknowledgedDate !== '' && $firstMeetingDate !== '') {
                    $ack = CalendarDate::parse($chairAcknowledgedDate);
                    $first = CalendarDate::parse($firstMeetingDate);
                    $countStartDate = ($ack == $first ? $ack : $ack->modify('+1 day'))->format('Y-m-d');
                } elseif ($chairAcknowledgedDate !== '') {
                    $countStartDate = $chairAcknowledgedDate;
                } elseif ($firstMeetingDate !== '') {
                    $countStartDate = $firstMeetingDate;
                }
            }

            $dueDate = $this->date($raw, 'due_date', "{$prefix} วันครบกำหนด", $errors);
            if ($dueDate === '' && $countStartDate !== '' && $parsedDuration !== false) {
                $start = CalendarDate::parse($countStartDate);
                $dueDate = $start->modify(sprintf('+%d days', $durationDays - 1))->format('Y-m-d');
            }
        }

        // 5. ข้อมูลผู้ถูกกล่าวหาของชุดนี้
        $scopeSubmitted = !empty($raw['target_suspect_keys_submitted']) || array_key_exists('target_suspect_keys', $raw);
        $rawTargetKeys = is_array($raw['target_suspect_keys'] ?? null) ? $raw['target_suspect_keys'] : [];
        $targetKeys = array_values(array_filter(array_map(
            static fn (mixed $v): string => is_scalar($v) ? trim((string)$v) : '',
            $rawTargetKeys
        ), static fn (string $v): bool => $v !== ''));

        // 6. การรายงานผล (Result Reporting Modal)
        $result = $this->parseTeamResult(is_array($raw['result'] ?? null) ? $raw['result'] : [], $prefix, $errors);

        // 7. การขยายระยะเวลาดำเนินการ
        $extensions = [];
        $rawExtensions = is_array($raw['extensions'] ?? null) ? $raw['extensions'] : [];
        $previousDue = $dueDate !== '' ? $dueDate : $actionStartDate;
        $extNo = 0;
        foreach ($rawExtensions as $rawExt) {
            if (!is_array($rawExt)) {
                continue;
            }
            ++$extNo;
            $extPrefix = "{$prefix} ขยายเวลาครั้งที่ {$extNo}";
            $extId = $this->optionalId($rawExt['id'] ?? '', "{$extPrefix}: รหัสรายการขยายเวลาไม่ถูกต้อง", $errors);
            $docNo = $this->text($rawExt, 'approval_doc_number');
            if ($docNo === '') {
                $errors[] = "{$extPrefix}: กรุณาระบุเลขที่หนังสือ/คำสั่งอนุมัติขยายเวลา";
            }
            $approvalDate = $this->date($rawExt, 'approval_date', "{$extPrefix} วันที่อนุมัติขยายเวลา", $errors);
            if ($approvalDate === '') {
                $errors[] = "{$extPrefix}: กรุณาระบุวันที่อนุมัติขยายเวลา";
            }
            $rawDays = $this->text($rawExt, 'additional_days');
            $parsedDays = filter_var($rawDays, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365000]]);
            if ($parsedDays === false) {
                $errors[] = "{$extPrefix}: กรุณาระบุจำนวนวันที่ขยายเพิ่มเป็นจำนวนเต็มบวก";
                $additionalDays = 0;
            } else {
                $additionalDays = (int)$parsedDays;
            }

            $newDueDate = $this->date($rawExt, 'new_due_date', "{$extPrefix} วันครบกำหนดใหม่", $errors);
            if ($newDueDate === '' && $previousDue !== '' && $additionalDays > 0) {
                $newDueDate = CalendarDate::parse($previousDue)->modify("+{$additionalDays} days")->format('Y-m-d');
            }
            if ($newDueDate !== '') {
                $previousDue = $newDueDate;
            }

            $reason = $this->text($rawExt, 'reason');

            $extensions[] = [
                'id' => $extId,
                'extension_no' => $extNo,
                'approval_doc_number' => $docNo,
                'approval_date' => $approvalDate,
                'additional_days' => $additionalDays,
                'new_due_date' => $newDueDate,
                'reason' => $reason,
            ];
        }

        return [
            'id' => $teamId,
            'team_no' => $teamNo,
            'client_key' => $clientKey,
            'team_definition' => $teamDefinition,
            'dossier_type' => $dossierType,
            'dossier_type_other' => $dossierTypeOther,
            'investigation_method' => $method,
            'action_start_date' => $actionStartDate,
            'action_remarks' => $actionRemarks,
            'order_number' => $orderNumber,
            'order_date' => $orderDate,
            'chair_acknowledged_date' => $chairAcknowledgedDate,
            'first_meeting_date' => $firstMeetingDate,
            'duration_days' => $durationDays,
            'count_start_date' => $countStartDate,
            'due_date' => $dueDate,
            'effective_due_date' => $extensions !== [] ? $previousDue : $dueDate,
            'target_suspect_keys_submitted' => $scopeSubmitted,
            'target_suspect_keys' => $targetKeys,
            'result' => $result,
            'extensions' => $extensions,
        ];
    }

    /** @param list<string> $errors */
    private function parseTeamResult(array $raw, string $teamPrefix, array &$errors): array
    {
        $reportDocNumber = $this->text($raw, 'report_doc_number');
        $reportDocDate = $this->date($raw, 'report_doc_date', "{$teamPrefix} วันที่หนังสือรายงานผล", $errors);
        $reportOutcome = $this->text($raw, 'report_outcome');
        $reportOutcomeOther = '';
        $reportSeverity = '';

        if ($reportOutcome !== '') {
            if (!array_key_exists($reportOutcome, InvestigationOptions::RESULT_REPORT_OUTCOMES)) {
                $errors[] = "{$teamPrefix}: ผลการสืบสวน (ส่วนที่ 1.1.3) ไม่ถูกต้อง";
                $reportOutcome = '';
            } elseif ($reportOutcome === 'อื่นๆ') {
                $reportOutcomeOther = $this->text($raw, 'report_outcome_other');
                if ($reportOutcomeOther === '') {
                    $errors[] = "{$teamPrefix}: กรุณาระบุรายละเอียดผลการสืบสวน (กรณีเลือก อื่นๆ)";
                }
            } elseif ($reportOutcome === 'มีมูล') {
                $reportSeverity = $this->text($raw, 'report_severity');
                if ($reportSeverity === '' || !array_key_exists($reportSeverity, InvestigationOptions::RESULT_SEVERITIES)) {
                    $errors[] = "{$teamPrefix}: กรุณาระบุระดับความร้ายแรง (ร้ายแรง หรือ ไม่ร้ายแรง) กรณีผลการสืบสวนมีมูล";
                    $reportSeverity = '';
                }
            }
        }

        $submissionDocNumber = $this->text($raw, 'submission_doc_number');
        $submissionDocDate = $this->date($raw, 'submission_doc_date', "{$teamPrefix} วันที่หนังสือเสนอผู้มีอำนาจ", $errors);
        $directiveDocNumber = $this->text($raw, 'directive_doc_number');
        $directiveDate = $this->date($raw, 'directive_date', "{$teamPrefix} วันที่สั่งการ", $errors);
        $commanderDecision = $this->text($raw, 'commander_decision');
        $commanderDecisionOther = '';

        if ($commanderDecision !== '') {
            if (!array_key_exists($commanderDecision, InvestigationOptions::COMMANDER_DECISIONS_PART1)) {
                $errors[] = "{$teamPrefix}: ผลการพิจารณาของผู้สั่งแต่งตั้ง (ส่วนที่ 1.2.5) ไม่ถูกต้อง";
                $commanderDecision = '';
            } elseif ($commanderDecision === 'อื่นๆ') {
                $commanderDecisionOther = $this->text($raw, 'commander_decision_other');
                if ($commanderDecisionOther === '') {
                    $errors[] = "{$teamPrefix}: กรุณาระบุรายละเอียดผลการพิจารณาของผู้สั่งแต่งตั้ง (กรณีเลือก อื่นๆ)";
                }
            }
        }

        // Part 2: การระบุผลรายคณะหรือบุคคล
        $items = [];
        $rawItems = is_array($raw['items'] ?? null) ? $raw['items'] : [];
        $itemNo = 0;
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $itemReportOutcome = $this->text($rawItem, 'report_outcome');
            $itemReportOther = $this->text($rawItem, 'report_outcome_other');
            $itemCommanderDecision = $this->text($rawItem, 'commander_decision');
            $itemCommanderOther = $this->text($rawItem, 'commander_decision_other');
            $rawKeys = is_array($rawItem['suspect_keys'] ?? null) ? $rawItem['suspect_keys'] : [];
            $suspectKeys = array_values(array_filter(array_map(
                static fn (mixed $v): string => is_scalar($v) ? trim((string)$v) : '',
                $rawKeys
            ), static fn (string $v): bool => $v !== ''));

            // Skip completely empty item rows
            if ($itemReportOutcome === '' && $itemCommanderDecision === '' && $suspectKeys === []) {
                continue;
            }

            ++$itemNo;
            $itemPrefix = "{$teamPrefix} รายการผลรายคณะ/บุคคลที่ {$itemNo}";

            if ($itemReportOutcome === '') {
                $errors[] = "{$itemPrefix}: กรุณาเลือกผลตามรายงานของผู้ดำเนินการ/คณะกรรมการ";
            } elseif (!array_key_exists($itemReportOutcome, InvestigationOptions::RESULT_REPORT_OUTCOMES)) {
                $errors[] = "{$itemPrefix}: ผลตามรายงานของผู้ดำเนินการ/คณะกรรมการไม่ถูกต้อง";
            } elseif ($itemReportOutcome === 'อื่นๆ') {
                if ($itemReportOther === '') {
                    $errors[] = "{$itemPrefix}: กรุณาระบุรายละเอียดผลตามรายงาน (กรณีเลือก อื่นๆ)";
                }
            } else {
                $itemReportOther = '';
            }

            if ($itemCommanderDecision === '') {
                $errors[] = "{$itemPrefix}: กรุณาเลือกผลการพิจารณาของผู้สั่งแต่งตั้ง";
            } elseif (!array_key_exists($itemCommanderDecision, InvestigationOptions::COMMANDER_DECISIONS_PART2)) {
                $errors[] = "{$itemPrefix}: ผลการพิจารณาของผู้สั่งแต่งตั้งไม่ถูกต้อง";
            } elseif ($itemCommanderDecision === 'อื่นๆ') {
                if ($itemCommanderOther === '') {
                    $errors[] = "{$itemPrefix}: กรุณาระบุรายละเอียดผลการพิจารณาของผู้สั่งแต่งตั้ง (กรณีเลือก อื่นๆ)";
                }
            } else {
                $itemCommanderOther = '';
            }

            $items[] = [
                'item_no' => $itemNo,
                'report_outcome' => $itemReportOutcome,
                'report_outcome_other' => $itemReportOther,
                'commander_decision' => $itemCommanderDecision,
                'commander_decision_other' => $itemCommanderOther,
                'suspect_keys' => $suspectKeys,
            ];
        }

        $hasResult = $reportDocNumber !== ''
            || $reportDocDate !== ''
            || $reportOutcome !== ''
            || $submissionDocNumber !== ''
            || $submissionDocDate !== ''
            || $directiveDocNumber !== ''
            || $directiveDate !== ''
            || $commanderDecision !== ''
            || $items !== [];

        return [
            'has_result' => $hasResult,
            'report_doc_number' => $reportDocNumber,
            'report_doc_date' => $reportDocDate,
            'report_outcome' => $reportOutcome,
            'report_outcome_other' => $reportOutcomeOther,
            'report_severity' => $reportSeverity,
            'submission_doc_number' => $submissionDocNumber,
            'submission_doc_date' => $submissionDocDate,
            'directive_doc_number' => $directiveDocNumber,
            'directive_date' => $directiveDate,
            'commander_decision' => $commanderDecision,
            'commander_decision_other' => $commanderDecisionOther,
            'items' => $items,
        ];
    }

    /** @param list<string> $errors */
    private function optionalId(mixed $raw, string $errorMessage, array &$errors): ?int
    {
        if ($raw === '' || $raw === null || $raw === 0 || $raw === '0') {
            return null;
        }
        $valid = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($valid === false) {
            $errors[] = $errorMessage;
            return null;
        }
        return (int)$valid;
    }

    /** @return list<int> */
    private function parseCaseIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $val) {
            if (!is_scalar($val)) {
                continue;
            }
            $id = filter_var($val, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $ids[(int)$id] = (int)$id;
            }
        }
        return array_values($ids);
    }

    private function text(array $input, string $key, string $default = ''): string
    {
        $value = $input[$key] ?? $default;
        if (!is_string($value) && !is_int($value)) {
            return $default;
        }
        return trim((string)$value);
    }

    /** @param list<string> $errors */
    private function date(array $input, string $key, string $label, array &$errors): string
    {
        $value = $this->text($input, $key);
        if ($value === '') {
            return '';
        }
        try {
            CalendarDate::parse($value);
        } catch (InvalidArgumentException) {
            $errors[] = "{$label}ไม่ถูกต้อง (ต้องเป็นรูปแบบ YYYY-MM-DD)";
            return '';
        }
        return $value;
    }
}
