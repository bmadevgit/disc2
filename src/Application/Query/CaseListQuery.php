<?php

declare(strict_types=1);

namespace App\Application\Query;

use App\Domain\Access\CaseScope;
use App\Infrastructure\Persistence\Repository\AuditRepository;
use App\Infrastructure\Persistence\Repository\CaseRepository;
use App\Infrastructure\Persistence\Repository\SubjectRepository;

final readonly class CaseListQuery
{
    public function __construct(
        private CaseRepository $cases,
        private SubjectRepository $subjects,
        private AuditRepository $audit,
    ) {
    }

    public function fetch(CaseScope $scope, array $parameters): array
    {
        $filters = [];
        foreach (['q', 'unit', 'type', 'stage', 'finding', 'date', 'date_from', 'date_to', 'dossier_status'] as $key) {
            $filters[$key] = is_string($parameters[$key] ?? null) ? trim($parameters[$key]) : '';
        }
        if (!in_array($filters['dossier_status'], ['', 'waiting', 'linked', 'closed'], true)) {
            $filters['dossier_status'] = '';
        }
        $options = [
            'unit' => [],
            'type' => [],
            'stage' => WorkflowLabels::STAGES,
            'finding' => array_map(static fn ($badge) => $badge[0], WorkflowLabels::FINDINGS),
            'date' => [
                'received' => 'วันที่รับเรื่อง',
                'bma_received' => 'วันที่กรุงเทพมหานครรับหรือทราบเรื่อง',
            ],
        ];
        $dateFrom = $this->validIsoDate($filters['date_from']);
        $dateTo = $this->validIsoDate($filters['date_to']);
        $hasDateRange = $dateFrom !== '' || $dateTo !== '';

        $stats = [
            'total' => 0,
            'waiting' => 0,
            'linked' => 0,
            'closed' => 0,
        ];

        $scopedCases = $this->cases->visibleTo($scope);
        $dossiersByCase = $this->cases->linkedDossiersForCases(
            array_map(static fn (array $row): int => (int)$row['id'], $scopedCases)
        );
        $closureByCase = $this->cases->closureStatusForCases($scopedCases);

        $visibleCases = [];
        foreach ($scopedCases as $case) {
            $caseId = (int)$case['id'];
            $linkedDossiers = $dossiersByCase[$caseId] ?? [];
            $isLinked = ((int)($case['dossier_count'] ?? 0) > 0) || ((int)($case['track_count'] ?? 0) > 0);
            $isClosed = !empty($closureByCase[$caseId]['is_closed']);
            ++$stats['total'];
            if ($isClosed) {
                ++$stats['closed'];
            } elseif ($isLinked) {
                ++$stats['linked'];
            } else {
                ++$stats['waiting'];
            }

            $unit = $case['unit'] ?: 'ยังไม่ระบุ';
            $type = $case['case_type'] ?: 'ยังไม่ระบุ';
            $options['unit'][$unit] = $unit;
            $options['type'][$type] = $type;

            if ($filters['dossier_status'] === 'waiting' && ($isLinked || $isClosed)) {
                continue;
            }
            if ($filters['dossier_status'] === 'linked' && (!$isLinked || $isClosed)) {
                continue;
            }
            if ($filters['dossier_status'] === 'closed' && !$isClosed) {
                continue;
            }
            if (($filters['unit'] !== '' && $unit !== $filters['unit'])
                || ($filters['type'] !== '' && $type !== $filters['type'])
                || ($filters['stage'] !== '' && $case['stage'] !== $filters['stage'])) {
                continue;
            }

            $snapshot = $this->audit->latestIntake((int)$case['id']);
            $unitParts = array_map('trim', explode(' / ', (string)($case['unit'] ?? ''), 2));
            $agency = trim((string)($snapshot['agency_level1'] ?? ''));
            if ($agency === '') {
                $agency = $unitParts[0] ?? '';
            }
            $bureau = trim((string)($snapshot['agency_bureau'] ?? ($unitParts[1] ?? '')));
            $agencyDisplay = ($agency !== '' && $bureau !== '' && $bureau !== '-')
                ? $agency . ' - ' . $bureau
                : $agency;
            $receivedDate = (string)($case['received_date'] ?? '');
            $bmaReceivedDate = (string)($snapshot['bma_received_date'] ?? '');
            if ($hasDateRange && !$this->matchesDateRange($filters['date'], $receivedDate, $bmaReceivedDate, $dateFrom, $dateTo)) {
                continue;
            }

            $tokens = [$case['เลขที่สำนวน'], $case['preliminary_allegation'] ?? '', $agencyDisplay, $case['unit']];
            foreach ($linkedDossiers as $dossierItem) {
                $tokens[] = $dossierItem['code'];
            }
            $counts = [];
            foreach ($this->subjects->withCurrentFindings($case['id']) as $row) {
                $person = SubjectPresentation::forReader($row, $scope->canAdminister());
                $tokens[] = $person['reference_code'];
                $tokens[] = $person['label'];
                $code = $person['finding'] ?? '';
                $finding = isset(WorkflowLabels::FINDINGS[$code]) ? $code : 'pending';
                $counts[$finding] = ($counts[$finding] ?? 0) + 1;
            }
            if (($filters['q'] !== '' && mb_stripos(implode(' ', $tokens), $filters['q']) === false)
                || ($filters['finding'] !== '' && !isset($counts[$filters['finding']]))) {
                continue;
            }
            $isOwner = ($case['submitted_by_id'] ?? '') !== '' && (string)$case['submitted_by_id'] === $scope->actorId;
            $canModify = $isOwner && !$isLinked && !$isClosed;
            $visibleCases[] = $case + [
                'agency' => $agencyDisplay,
                'counts' => $counts,
                'subject_count' => array_sum($counts),
                'linked_dossiers' => $linkedDossiers,
                'is_linked_to_dossier' => $isLinked,
                'is_closed' => $isClosed,
                'is_owner' => $isOwner,
                'can_edit' => $canModify,
                'can_delete' => $canModify,
            ];
        }
        asort($options['unit'], SORT_NATURAL);
        asort($options['type'], SORT_NATURAL);
        return compact('visibleCases', 'filters', 'options', 'stats');
    }

    private function validIsoDate(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    private function matchesDateRange(string $mode, string $receivedDate, string $bmaReceivedDate, string $from, string $to): bool
    {
        $candidates = match ($mode) {
            'received' => [$receivedDate],
            'bma_received' => [$bmaReceivedDate],
            default => [$receivedDate, $bmaReceivedDate],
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
