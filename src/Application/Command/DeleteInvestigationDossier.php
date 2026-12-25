<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Domain\Access\AccessRole;
use App\Infrastructure\Persistence\Repository\{CaseRepository, InvestigationDossierRepository, TrackRepository};
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class DeleteInvestigationDossier
{
    public function __construct(
        private WriteAccess $access,
        private TransactionManager $transactions,
        private InvestigationDossierRepository $dossiers,
        private CaseRepository $cases,
        private TrackRepository $tracks,
        private CaseAudit $audit,
    ) {
    }

    public function run(User $user, int $dossierId): void
    {
        $this->transactions->run(function () use ($user, $dossierId): void {
            $actor = $this->access->editor($user);
            $dossier = $this->dossiers->find($dossierId);
            if ($dossier === null) {
                if ($actor->scope->hasRole(AccessRole::Executive)) {
                    throw new WriteFailure('ไม่พบสำนวนสืบสวนที่ต้องการลบ', 404);
                }
                throw new AccessDeniedException();
            }

            $createdBy = (string)($dossier['created_by_id'] ?? '');
            if ($createdBy === '' || $createdBy !== $actor->scope->actorId) {
                throw new AccessDeniedException();
            }

            $linkedCaseIds = $this->dossiers->linkedCaseIds($dossierId);
            foreach ($linkedCaseIds as $caseId) {
                $this->access->editor($user, $caseId);
            }

            if ($this->dossiers->isLockedFromModification($dossierId)) {
                throw new WriteFailure(
                    'ไม่สามารถลบสำนวนสืบสวนนี้ได้ เนื่องจากสำนวนยุติเรื่องแล้วหรือถูกส่งต่อไปยังสำนวนสอบสวนแล้ว',
                    409
                );
            }

            $detail = json_encode([
                'dossier_id' => $dossierId,
                'dossier_code' => (string)($dossier['dossier_code'] ?? ''),
                'linked_case_ids' => $linkedCaseIds,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->audit->record(null, 'delete_investigation_dossier', $detail);

            $this->dossiers->delete($dossierId);

            // Revert orphaned cases (not linked to any other dossier or inquiry track) back to case_info.
            foreach ($linkedCaseIds as $caseId) {
                if ($this->dossiers->hasOtherDossierForCase($caseId, $dossierId)) {
                    continue;
                }
                if ($this->tracks->disciplineForCase($caseId) !== []) {
                    continue;
                }
                $this->tracks->deleteFactTracksForCase($caseId);
                $caseRow = $this->cases->find($caseId);
                if ($caseRow !== null && (string)($caseRow['stage'] ?? '') === 'fact_finding') {
                    $this->cases->setStage($caseId, 'case_info', null);
                }
            }
        });
    }
}
