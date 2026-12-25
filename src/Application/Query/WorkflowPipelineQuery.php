<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Domain\Access\CaseScope;
use App\Domain\Workflow\TrackType;
use App\Infrastructure\Persistence\Repository\{AuditRepository, CaseRepository, DecisionRepository, FindingRepository, InvestigationDossierRepository, SubjectRepository, TrackRepository};

/** Scoped read models for the 5-stage BMA Linear Disciplinary Workflow views. */
final readonly class WorkflowPipelineQuery
{
    public function __construct(
        private CaseRepository $cases,
        private SubjectRepository $subjects,
        private TrackRepository $tracks,
        private FindingRepository $findings,
        private DecisionRepository $decisions,
        private AuditRepository $audit,
        private InvestigationDossierRepository $dossiers,
    ) {
    }

    /** Menu 1 cases available to bundle into a Menu 2 investigation dossier (with complete read-only Intake details). */
    public function intakeCases(CaseScope $scope): array
    {
        $items = [];
        foreach ($this->cases->visibleTo($scope) as $case) {
            $caseId = (int)$case['id'];
            $factTrack = $this->tracks->find($caseId, TrackType::Fact);
            $snapshot = $this->audit->latestIntake($caseId);

            $rawUnit = (string)($case['unit'] ?? '');
            $unitParts = array_map('trim', explode(' / ', $rawUnit, 2));
            $rawLevel2 = (string)($case['unit_level2'] ?? '');
            $level2Parts = array_map('trim', explode(' · ', $rawLevel2, 2));

            $sources = is_array($snapshot['sources'] ?? null) && $snapshot['sources'] !== []
                ? $snapshot['sources']
                : ((($case['source_type'] ?? '') !== '' || ($case['source_other'] ?? '') !== '')
                    ? [[
                        'source_type' => (string)($case['source_type'] ?? ''),
                        'source_other' => (string)($case['source_other'] ?? ''),
                        'doc_number' => '',
                        'doc_date' => '',
                        'urgency_level' => 'ปกติ',
                        'confidentiality_level' => 'ปกติ',
                    ]]
                    : []);

            $items[] = $case + [
                'has_fact_track' => $factTrack !== null,
                'stage_label' => WorkflowLabels::STAGES[$case['stage']] ?? 'รับเรื่อง',
                'intake_detail' => [
                    'id' => $caseId,
                    'case_number' => (string)($case['เลขที่สำนวน'] ?: '#' . $caseId),
                    'preliminary_allegation' => (string)($case['preliminary_allegation'] ?? ''),
                    'agency_level1' => (string)($snapshot['agency_level1'] ?? ($unitParts[0] ?? '')),
                    'agency_bureau' => (string)($snapshot['agency_bureau'] ?? ($unitParts[1] ?? '')),
                    'agency_division' => (string)($snapshot['agency_division'] ?? ($level2Parts[0] ?? '')),
                    'agency_section' => (string)($snapshot['agency_section'] ?? ($level2Parts[1] ?? '')),
                    'received_date' => (string)($case['received_date'] ?? ''),
                    'bma_received_date' => (string)($snapshot['bma_received_date'] ?? ''),
                    'sources' => $sources,
                ],
            ];
        }
        return $items;
    }

    /** Menu 2: All fact-finding investigation dossiers within the user's scope. */
    public function investigations(CaseScope $scope): array
    {
        $identity = $scope->canAdminister();
        $teamsByCase = [];
        $menu2GroundByCase = [];
        $menu2SkipByCase = [];
        foreach ($this->dossiers->all() as $dossierRow) {
            $dId = (int)$dossierRow['id'];
            $teams = $this->dossiers->teamsWithDetails($dId);
            $teamLabels = array_map(
                static fn (array $t): string => (string)$t['display_title'],
                $teams
            );
            $isSkipDossier = (string)($dossierRow['action_type'] ?? '') === 'skip';
            $dossierHasGround = false;
            foreach ($teams as $team) {
                $res = is_array($team['result'] ?? null) ? $team['result'] : [];
                if (trim((string)($res['report_outcome'] ?? '')) === 'มีมูล') {
                    $dossierHasGround = true;
                    break;
                }
                foreach ($res['items'] ?? [] as $ri) {
                    if (
                        trim((string)($ri['report_outcome'] ?? '')) === 'มีมูล'
                        || trim((string)($ri['commander_decision'] ?? '')) === 'ดำเนินการทางวินัย'
                    ) {
                        $dossierHasGround = true;
                        break 2;
                    }
                }
            }
            foreach ($this->dossiers->linkedCaseIds($dId) as $cid) {
                $teamsByCase[$cid] = array_values(array_unique(array_merge($teamsByCase[$cid] ?? [], $teamLabels)));
                if ($isSkipDossier) {
                    $menu2SkipByCase[$cid] = true;
                }
                if ($dossierHasGround) {
                    $menu2GroundByCase[$cid] = true;
                }
            }
        }
        $dossiers = [];
        foreach ($this->cases->visibleTo($scope) as $case) {
            $caseId = (int)$case['id'];
            $track = $this->tracks->find($caseId, TrackType::Fact);
            if ($track === null && $case['stage'] !== 'fact_finding') {
                continue;
            }
            $counts = [];
            $subjectRows = [];
            if ($track !== null) {
                $findingsBySubject = [];
                foreach ($this->findings->forTrack((int)$track['id']) as $findingRow) {
                    $findingsBySubject[(int)$findingRow['subject_id']] = $findingRow;
                }
                foreach ($this->subjects->activeForCase($caseId) as $row) {
                    $person = SubjectPresentation::forReader($row, $identity);
                    $code = $findingsBySubject[(int)$row['id']]['finding'] ?? 'pending';
                    $key = isset(WorkflowLabels::FINDINGS[$code]) ? $code : 'pending';
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $subjectRows[] = $person + ['finding' => $key];
                }
            }
            $hasGround = ($counts['ground'] ?? 0) > 0 || !empty($menu2GroundByCase[$caseId]);
            $skipped = ($track !== null && ($track['process_mode'] ?? '') === 'skip') || !empty($menu2SkipByCase[$caseId]);
            $qualifiedForInquiry = $hasGround || $skipped;
            $canEdit = ($case['submitted_by_id'] ?? '') !== '' && (string)$case['submitted_by_id'] === $scope->actorId;
            $dossiers[] = [
                'case_id' => $caseId,
                'can_edit' => $canEdit,
                'case_number' => $case['เลขที่สำนวน'] ?: '#' . $caseId,
                'unit' => $case['unit'] ?: 'ยังไม่ระบุ',
                'case_type' => $case['case_type'] ?: 'ยังไม่ระบุ',
                'track_id' => $track['id'] ?? null,
                'action_mode' => $skipped ? 'skip' : 'conduct',
                'duration_days' => (int)($track['duration_days'] ?? 30) ?: 30,
                'start_date' => $track['start_date'] ?? '',
                'due_date' => $track['due_date'] ?? '',
                'subject_count' => count($subjectRows),
                'subjects' => $subjectRows,
                'counts' => $counts,
                'has_ground' => $hasGround,
                'qualified_for_inquiry' => $qualifiedForInquiry,
                'team_labels' => $teamsByCase[$caseId] ?? [],
                'created_at' => $case['created_at'] ?? '',
            ];
        }
        return $dossiers;
    }

    /** Menu 3: All formal disciplinary inquiry dossiers within the user's scope. */
    public function inquiries(CaseScope $scope): array
    {
        $identity = $scope->canAdminister();
        $dossiers = [];
        foreach ($this->cases->visibleTo($scope) as $case) {
            $caseId = (int)$case['id'];
            foreach ($this->tracks->disciplineForCase($caseId) as $track) {
                $members = $this->tracks->membersWithResults((int)$track['id']);
                $counts = [];
                $people = [];
                foreach ($members as $row) {
                    $person = SubjectPresentation::forReader($row, $identity);
                    $code = $row['finding'] ?? 'pending';
                    $key = isset(WorkflowLabels::FINDINGS[$code]) ? $code : 'pending';
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                    $people[] = $person + ['finding' => $key];
                }
                $dossiers[] = [
                    'case_id' => $caseId,
                    'case_number' => $case['เลขที่สำนวน'] ?: '#' . $caseId,
                    'unit' => $case['unit'] ?: 'ยังไม่ระบุ',
                    'track_id' => (int)$track['id'],
                    'track_type' => $track['track_type'],
                    'track_title' => WorkflowLabels::trackTitle($track),
                    'team_definition' => (string)($track['team_definition'] ?? ''),
                    'set_no' => (int)$track['set_no'],
                    'duration_days' => (int)$track['duration_days'] ?: ($track['track_type'] === 'discipline_serious' ? 120 : 60),
                    'start_date' => $track['start_date'] ?? '',
                    'due_date' => $track['due_date'] ?? '',
                    'subject_count' => count($people),
                    'counts' => $counts,
                    'is_serious' => $track['track_type'] === TrackType::Serious->value,
                ];
            }
        }
        return $dossiers;
    }

    /** Menu 3 prerequisite: ONLY Menu 2 dossiers with finding=ground OR action=skip. */
    public function qualifiedForInquiry(CaseScope $scope): array
    {
        return array_values(array_filter(
            $this->investigations($scope),
            static fn (array $dossier): bool => $dossier['qualified_for_inquiry']
        ));
    }

    /** Menu 4 & 5: Scoped CSC tracking, penalty orders, and punished individuals. */
    public function cscDecisions(CaseScope $scope): array
    {
        $identity = $scope->canAdminister();
        $rows = [];
        foreach ($this->cases->visibleTo($scope) as $case) {
            $caseId = (int)$case['id'];
            foreach ($this->decisions->currentForCase($caseId) as $row) {
                $person = SubjectPresentation::forReader($row, $identity);
                $decisionId = isset($row['id']) && $row['id'] !== null ? (int)$row['id'] : null;
                $reports = $decisionId ? $this->decisions->reports($decisionId) : [];
                $rows[] = [
                    'case_id' => $caseId,
                    'case_number' => $case['เลขที่สำนวน'] ?: '#' . $caseId,
                    'unit' => $case['unit'] ?: 'ยังไม่ระบุ',
                    'subject_id' => (int)$row['form_subject_id'],
                    'subject_label' => $person['label'],
                    'track_type' => $row['track_type'] ?? '',
                    'is_serious' => ($row['track_type'] ?? '') === TrackType::Serious->value,
                    'report_kk_date' => $row['report_kk_date'] ?? '',
                    'kk_resolution_date' => $row['kk_resolution_date'] ?? '',
                    'kk_resolution' => $row['kk_resolution'] ?? '',
                    'commander_decision' => $row['commander_decision'] ?? '',
                    'order_number' => $row['order_number'] ?? '',
                    'order_date' => $row['order_date'] ?? '',
                    'finished_date' => $row['finished_date'] ?? '',
                    'reports' => $reports,
                ];
            }
        }
        return $rows;
    }
}
