<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Application\Query\InquiryDossierQuery;
use App\Domain\Access\AccessRole;
use App\Domain\Workflow\TrackType;
use App\Infrastructure\Persistence\Repository\{CaseRepository, TrackRepository};
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class DeleteInquiryTrack
{
    public function __construct(
        private WriteAccess $access,
        private TransactionManager $transactions,
        private TrackRepository $tracks,
        private CaseRepository $cases,
        private CaseAudit $audit,
    ) {
    }

    public function run(User $user, int $trackId): void
    {
        $this->transactions->run(function () use ($user, $trackId): void {
            $actor = $this->access->editor($user);
            $track = $this->tracks->findDisciplineById($trackId);
            if ($track === null) {
                if ($actor->scope->hasRole(AccessRole::Executive)) {
                    throw new WriteFailure('ไม่พบสำนวนสอบสวนที่ต้องการลบ', 404);
                }
                throw new AccessDeniedException();
            }

            $caseId = (int)$track['case_id'];
            // Enforces CaseVoter::WRITE (created_by === session.citizen_id) on the owning case.
            $this->access->editor($user, $caseId);

            $case = $this->cases->find($caseId);
            if ($case === null) {
                throw new WriteFailure('ไม่พบเรื่องที่ผูกกับสำนวนสอบสวนนี้', 404);
            }

            $members = $this->tracks->membersWithResults($trackId);
            $decisions = $this->tracks->decisionsForTrack($trackId);
            $hasKkReports = $this->tracks->hasKkReportsForTrack($trackId);
            $lifecycle = InquiryDossierQuery::resolveLifecycle($case, $members, $decisions, $hasKkReports);
            $hasEscalation = $this->tracks->hasEscalationReference($trackId);

            if ($lifecycle['is_completed'] || $hasEscalation) {
                throw new WriteFailure(
                    'ไม่สามารถลบสำนวนสอบสวนนี้ได้ เนื่องจากสำนวนแล้วเสร็จ ส่งต่อ ก.ก. หรือมีประวัติการยกระดับแล้ว',
                    409
                );
            }

            $detail = json_encode([
                'track_id' => $trackId,
                'case_id' => $caseId,
                'track_type' => (string)($track['track_type'] ?? ''),
                'set_no' => (int)($track['set_no'] ?? 1),
                'team_definition' => (string)($track['team_definition'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->audit->record($caseId, 'delete_inquiry_track', $detail);

            $this->tracks->deleteDisciplineTrack($trackId);

            // If no remaining discipline tracks on the case, revert stage from discipline.
            if ($this->tracks->disciplineForCase($caseId) === [] && (string)($case['stage'] ?? '') === 'discipline') {
                $hasFact = $this->tracks->find($caseId, TrackType::Fact) !== null
                    || $this->cases->linkedDossiersForCases([$caseId]) !== [];
                $this->cases->setStage($caseId, $hasFact ? 'fact_finding' : 'case_info', null);
            }
        });
    }
}
