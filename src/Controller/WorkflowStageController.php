<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Query\{CaseViewQuery, InvestigationDossierQuery, WorkflowPipelineQuery};
use App\Security\{CaseVoter, SubjectIdentityVoter, User};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Response};
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class WorkflowStageController extends AbstractController
{
    public function investigations(#[CurrentUser] User $user, WorkflowPipelineQuery $query, InvestigationDossierQuery $dossiers): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('investigations/index.html.twig', [
            'dossiers' => $query->investigations($user->scope),
            'savedDossiers' => $dossiers->listVisible($user->scope),
        ]);
    }

    public function createInvestigation(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::CREATE);
        return $this->render('investigations/create.html.twig', [
            'cases' => $query->intakeCases($user->scope),
        ]);
    }

    public function inquiries(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('inquiries/index.html.twig', [
            'dossiers' => $query->inquiries($user->scope),
            'qualifiedCount' => count($query->qualifiedForInquiry($user->scope)),
        ]);
    }

    public function createInquiry(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::CREATE);
        return $this->render('inquiries/create.html.twig', [
            'qualifiedDossiers' => $query->qualifiedForInquiry($user->scope),
            'allInvestigations' => $query->investigations($user->scope),
        ]);
    }

    public function cscTracking(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('csc/tracking.html.twig', [
            'records' => $query->cscDecisions($user->scope),
        ]);
    }

    public function cscPenalties(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('csc/penalties.html.twig', [
            'records' => $query->cscDecisions($user->scope),
        ]);
    }

    public function penaltyOrderModal(int $id, CaseViewQuery $caseView): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::READ, $id);
        $data = $caseView->fetch($id, 4, $this->isGranted(SubjectIdentityVoter::VIEW, $id));
        if ($data === null) {
            return new JsonResponse(['ok' => false, 'message' => 'ไม่พบสำนวน'], Response::HTTP_NOT_FOUND);
        }
        $edit = $this->isGranted(CaseVoter::WRITE, $id);
        $data['edit'] = $edit;
        $caseNumber = (string)(($data['case']['เลขที่สำนวน'] ?? '') ?: '#' . $id);
        $unit = (string)(($data['case']['responsible_unit'] ?? '') ?: ($data['case']['หน่วยงานต้นเรื่อง'] ?? ''));

        return new JsonResponse([
            'ok' => true,
            'case_id' => $id,
            'case_number' => $caseNumber,
            'unit' => $unit,
            'edit' => $edit,
            'decision_count' => count($data['decisionRows'] ?? []),
            'full_case_url' => $this->generateUrl('case_detail', ['id' => $id, 'page' => 4]),
            'html' => $this->renderView('csc/_penalty_order_modal_body.html.twig', $data),
        ]);
    }

    public function appeals(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        $all = $query->cscDecisions($user->scope);
        $punished = array_values(array_filter(
            $all,
            static fn (array $row): bool => $row['order_number'] !== '' || $row['commander_decision'] !== ''
        ));
        return $this->render('appeals/index.html.twig', [
            'punishedRecords' => $punished,
            'allDecisions' => $all,
        ]);
    }

    private function gateRead(User $user): ?Response
    {
        return null;
    }
}
