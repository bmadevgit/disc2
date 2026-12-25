<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Application\Query\CscTrackingQuery;
use App\Domain\Workflow\TrackType;
use App\Form\WorkflowFields as Fields;
use App\Infrastructure\Persistence\Repository\{CaseRepository, DecisionRepository};
use App\Security\User;
use Symfony\Component\Clock\ClockInterface;

/**
 * Owner-only command to update Agency -> CSC dispatch and CSC receipt fields
 * from the /csc/tracking modal popup without overwriting CSC resolution or penalty orders.
 */
final readonly class SaveCscTracking
{
    public function __construct(
        private WorkflowWrite $write,
        private DecisionRepository $decisions,
        private CaseRepository $cases,
        private CaseAudit $audit,
        private ClockInterface $clock,
    ) {
    }

    public function run(User $user, int $caseId, array $input): void
    {
        $this->write->run($user, $caseId, function () use ($user, $caseId, $input): void {
            $sid = Fields::id($input, 'subject_id');
            $track = $this->write->current($caseId, $sid, Fields::id($input, 'track_id'));
            $route = $track['track_type'] === TrackType::Serious->value ? 'serious' : 'nonserious';

            $proposalLetterNumber = Fields::text($input, 'proposal_letter_number');
            $reportKkDate = Fields::date($input, 'report_kk_date');
            $cscReceiptNumber = Fields::text($input, 'csc_receipt_number');
            $cscReceiptDate = Fields::date($input, 'csc_receipt_date');
            $rawDeliveryChannel = Fields::text($input, 'delivery_channel');
            $deliveryChannel = CscTrackingQuery::normalizeDeliveryChannel($rawDeliveryChannel);
            if ($rawDeliveryChannel !== '' && $deliveryChannel === '') {
                throw new WriteFailure('ช่องทางการจัดส่งไม่ถูกต้อง', 422);
            }
            $note = Fields::text($input, 'note');
            $appendEntry = Fields::text($input, 'entry_mode') === 'append';

            $decisionId = $this->decisions->saveDispatchFields(
                $caseId,
                (int)$track['id'],
                $sid,
                $route,
                $proposalLetterNumber,
                $reportKkDate
            );

            $existingReports = $decisionId > 0 ? $this->decisions->reports($decisionId) : [];
            $latestReport = $existingReports !== [] ? $existingReports[count($existingReports) - 1] : null;
            $hasReceipt = $cscReceiptNumber !== '' || $cscReceiptDate !== '';
            $hasAnyEntryData = $proposalLetterNumber !== ''
                || $reportKkDate !== ''
                || $hasReceipt
                || $deliveryChannel !== ''
                || $note !== '';
            $recordedById = $user->scope->actorId;
            $recordedByName = trim($user->name);

            if ($decisionId > 0 && ($hasAnyEntryData || $latestReport !== null)) {
                // Preserve any downstream review status already recorded on /csc/penalties;
                // newly received dossiers start at 'waiting_agenda', while dispatch-only entries stay 'dispatched'.
                $existingStatus = trim((string)($latestReport['status'] ?? ''));
                if ($appendEntry && $latestReport !== null) {
                    $reportStatus = $hasReceipt
                        ? ($existingStatus !== '' && $existingStatus !== 'dispatched' ? $existingStatus : 'waiting_agenda')
                        : 'dispatched';
                    $this->decisions->appendReport(
                        $decisionId,
                        $cscReceiptNumber,
                        $cscReceiptDate,
                        $reportStatus,
                        (string)($latestReport['resolution_date'] ?? ''),
                        (string)($latestReport['resolution_text'] ?? ''),
                        $note,
                        $proposalLetterNumber,
                        $reportKkDate,
                        $deliveryChannel,
                        $recordedById,
                        $recordedByName
                    );
                } else {
                    if ($hasReceipt) {
                        $reportStatus = ($existingStatus !== '' && $existingStatus !== 'dispatched')
                            ? $existingStatus
                            : 'waiting_agenda';
                    } else {
                        $reportStatus = $existingStatus !== '' ? $existingStatus : 'dispatched';
                    }
                    $this->decisions->saveLatestReport(
                        $decisionId,
                        $cscReceiptNumber,
                        $cscReceiptDate,
                        $reportStatus,
                        (string)($latestReport['resolution_date'] ?? ''),
                        (string)($latestReport['resolution_text'] ?? ''),
                        $note,
                        $proposalLetterNumber,
                        $reportKkDate,
                        $deliveryChannel,
                        $recordedById,
                        $recordedByName
                    );
                }
            }

            // Re-evaluate canonical case closure (note: dispatch/receipt alone stays open/linked).
            $discClosure = $this->cases->evaluateDisciplineClosure($caseId);
            if ($discClosure['is_closed']) {
                $closedDate = $discClosure['closed_date'] !== ''
                    ? $discClosure['closed_date']
                    : $this->clock->withTimeZone('Asia/Bangkok')->now()->format('Y-m-d');
                $this->cases->setStage($caseId, 'closed', $closedDate);
            }

            $this->audit->record($caseId, 'save_csc_tracking', $sid . ':' . $track['id']);
        });
    }
}
