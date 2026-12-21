<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Application\Command\SaveInvestigationDossier;
use App\Domain\Access\{AccessRole, CaseScope};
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

        return [
            'status' => 200,
            'edit' => $canWrite,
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
            $suspects = $this->dossiers->suspects($dossierId);
            $teams = array_map(
                static fn (array $team): array => SaveInvestigationDossier::formatTeam($team),
                $this->dossiers->teamsWithDetails($dossierId)
            );
            $logs = $this->dossiers->activityLogs($dossierId);

            $results[] = $dossier + [
                'dossier_id' => $dossierId,
                'can_edit' => $isCreator,
                'linked_case_ids' => $linkedIds,
                'linked_cases' => $linkedCases,
                'suspects' => $suspects,
                'suspect_count' => count($suspects),
                'teams' => $teams,
                'team_count' => count($teams),
                'activity_count' => count($logs),
                'primary_case_id' => $linkedIds[0] ?? null,
            ];
        }

        return $results;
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
