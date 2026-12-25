<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Command\{DeleteInquiryTrack, SaveCscTracking, WriteFailure};
use App\Application\Query\{CaseViewQuery, CscTrackingQuery, InquiryDossierQuery, InvestigationDossierQuery, WorkflowPipelineQuery};
use App\Infrastructure\Persistence\Repository\DecisionRepository;
use App\Security\{CaseVoter, SubjectIdentityVoter, User};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class WorkflowStageController extends AbstractController
{
    public function investigations(Request $request, #[CurrentUser] User $user, InvestigationDossierQuery $dossiers): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('investigations/index.html.twig', $dossiers->fetchIndex($user->scope, $request->query->all()));
    }

    public function createInvestigation(#[CurrentUser] User $user, WorkflowPipelineQuery $query): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::CREATE);
        return $this->render('investigations/create.html.twig', [
            'cases' => $query->intakeCases($user->scope),
        ]);
    }

    public function inquiries(Request $request, #[CurrentUser] User $user, InquiryDossierQuery $inquiries): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('inquiries/index.html.twig', $inquiries->fetchIndex($user->scope, $request->query->all()));
    }

    public function deleteInquiry(
        int $id,
        Request $request,
        #[CurrentUser] User $user,
        DeleteInquiryTrack $delete,
    ): Response {
        $wantsJson = $request->isXmlHttpRequest()
            || str_contains((string)$request->headers->get('Accept', ''), 'application/json');

        try {
            $delete->run($user, $id);
            if ($wantsJson) {
                return new JsonResponse(['ok' => true, 'message' => 'ลบสำนวนสอบสวนเรียบร้อยแล้ว']);
            }
            return $this->redirectToRoute('inquiry_index', ['deleted' => 1]);
        } catch (WriteFailure $error) {
            $status = (int)$error->getCode() ?: 422;
            if ($wantsJson) {
                return new JsonResponse(['ok' => false, 'message' => $error->getMessage()], $status);
            }
            return WriteErrorResponse::from($error);
        }
    }

    public function createInquiry(
        Request $request,
        #[CurrentUser] User $user,
        WorkflowPipelineQuery $query,
        InquiryDossierQuery $inquiries,
    ): Response {
        $requestedId = ReadParameters::integer($request, 'id');
        if ($requestedId > 0 && $request->query->getString('mode') === 'view') {
            return $this->viewInquiry($requestedId, $user, $inquiries);
        }

        $this->denyAccessUnlessGranted(CaseVoter::CREATE);
        return $this->render('inquiries/create.html.twig', [
            'mode' => 'create',
            'edit' => true,
            'isReadOnly' => false,
            'inquiry' => null,
            'qualifiedDossiers' => $query->qualifiedForInquiry($user->scope),
            'allInvestigations' => $query->investigations($user->scope),
        ]);
    }

    public function redirectInquiryView(int $id): Response
    {
        return $this->redirectToRoute('inquiry_edit', ['id' => $id, 'mode' => 'view']);
    }

    public function viewInquiry(
        int $id,
        #[CurrentUser] User $user,
        InquiryDossierQuery $inquiries,
    ): Response {
        $loaded = $inquiries->loadForReader($id, $user->scope);
        if ($loaded['status'] === 404) {
            return new Response('ไม่พบสำนวนสอบสวน', 404);
        }
        if ($loaded['status'] === 403) {
            return new Response('ไม่มีสิทธิ์เข้าดูสำนวนสอบสวนนี้', 403);
        }

        return $this->render('inquiries/create.html.twig', $loaded);
    }

    public function cscTracking(Request $request, #[CurrentUser] User $user, CscTrackingQuery $tracking): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('csc/tracking.html.twig', $tracking->fetchIndex($user->scope, $request->query->all()));
    }

    public function saveCscTracking(
        Request $request,
        #[CurrentUser] User $user,
        SaveCscTracking $save,
    ): Response {
        $wantsJson = $request->isXmlHttpRequest()
            || str_contains((string)$request->headers->get('Accept', ''), 'application/json');
        $input = $request->request->all();
        $caseId = CaseVoter::caseId($input['case_id'] ?? null);
        if ($caseId === null) {
            return $wantsJson
                ? new JsonResponse(['ok' => false, 'message' => 'ไม่พบสำนวน'], Response::HTTP_NOT_FOUND)
                : new Response('ไม่พบสำนวน', Response::HTTP_NOT_FOUND);
        }
        $this->denyAccessUnlessGranted(CaseVoter::WRITE, $caseId);

        try {
            $save->run($user, $caseId, $input);
            if ($wantsJson) {
                return new JsonResponse(['ok' => true, 'message' => 'บันทึกสถานะส่งต่อ ก.ก. เรียบร้อยแล้ว']);
            }
            return $this->redirectToRoute('csc_tracking', ['saved' => 1]);
        } catch (WriteFailure $error) {
            $status = (int)$error->getCode() ?: 422;
            if ($wantsJson) {
                return new JsonResponse(['ok' => false, 'message' => $error->getMessage()], $status);
            }
            return WriteErrorResponse::from($error);
        }
    }

    public function cscPenalties(Request $request, #[CurrentUser] User $user, CscTrackingQuery $tracking): Response
    {
        if ($gate = $this->gateRead($user)) {
            return $gate;
        }
        return $this->render('csc/penalties.html.twig', $tracking->fetchPenaltiesIndex($user->scope, $request->query->all()));
    }

    public function penaltyOrderModal(int $id, CaseViewQuery $caseView, DecisionRepository $decisions): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::READ, $id);
        $data = $caseView->fetch($id, 4, $this->isGranted(SubjectIdentityVoter::VIEW, $id));
        if ($data === null) {
            return new JsonResponse(['ok' => false, 'message' => 'ไม่พบสำนวน'], Response::HTTP_NOT_FOUND);
        }
        $edit = $this->isGranted(CaseVoter::WRITE, $id);
        $data['edit'] = $edit;
        foreach ($data['decisionRows'] ?? [] as $idx => $row) {
            $decisionId = isset($row['id']) && $row['id'] !== null ? (int)$row['id'] : 0;
            $reports = $decisionId > 0 ? $decisions->reports($decisionId) : [];
            $latest = $reports !== [] ? $reports[count($reports) - 1] : null;
            $data['decisionRows'][$idx]['csc_review_status'] = trim((string)($latest['status'] ?? ''));
        }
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
