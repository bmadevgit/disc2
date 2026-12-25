<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Command\{DeleteInvestigationDossier, SaveInvestigationDossier, WriteFailure};
use App\Application\Query\{InvestigationDossierQuery, WorkflowPipelineQuery};
use App\Form\InvestigationDossierForm;
use App\Security\{CaseVoter, User};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class InvestigationDossierController extends AbstractController
{
    public function create(
        #[CurrentUser] User $user,
        WorkflowPipelineQuery $pipeline,
        InvestigationDossierQuery $dossiers,
    ): Response {
        $this->denyAccessUnlessGranted(CaseVoter::CREATE);

        return $this->render('investigations/create.html.twig', [
            'mode' => 'create',
            'edit' => true,
            'dossier' => $dossiers->defaultDraft(),
            'linked_case_ids' => [],
            'suspects' => [],
            'teams' => [],
            'activity_logs' => [],
            'cases' => $pipeline->intakeCases($user->scope),
        ]);
    }

    public function edit(
        int $id,
        Request $request,
        #[CurrentUser] User $user,
        WorkflowPipelineQuery $pipeline,
        InvestigationDossierQuery $dossiers,
    ): Response {
        $loaded = $dossiers->loadForReader($id, $user->scope);
        if ($loaded['status'] === 404) {
            return new Response('ไม่พบสำนวนสืบสวน', 404);
        }
        if ($loaded['status'] === 403) {
            return new Response('ไม่มีสิทธิ์เข้าดูสำนวนสืบสวนนี้', 403);
        }

        $requestedView = $request->query->getString('mode') === 'view';

        return $this->render('investigations/create.html.twig', [
            'mode' => 'edit',
            'edit' => !$requestedView && $loaded['edit'],
            'dossier' => $loaded['dossier'],
            'linked_case_ids' => $loaded['linked_case_ids'],
            'suspects' => $loaded['suspects'],
            'teams' => $loaded['teams'],
            'activity_logs' => $loaded['activity_logs'],
            'cases' => $pipeline->intakeCases($user->scope),
        ]);
    }

    public function delete(
        int $id,
        Request $request,
        #[CurrentUser] User $user,
        DeleteInvestigationDossier $delete,
    ): Response {
        $wantsJson = $request->isXmlHttpRequest()
            || str_contains((string)$request->headers->get('Accept', ''), 'application/json');

        try {
            $delete->run($user, $id);
            if ($wantsJson) {
                return new JsonResponse(['ok' => true, 'message' => 'ลบสำนวนสืบสวนเรียบร้อยแล้ว']);
            }
            return $this->redirectToRoute('investigation_index', ['deleted' => 1]);
        } catch (WriteFailure $error) {
            $status = (int)$error->getCode() ?: 422;
            if ($wantsJson) {
                return new JsonResponse(['ok' => false, 'message' => $error->getMessage()], $status);
            }
            return WriteErrorResponse::from($error);
        }
    }

    public function save(
        Request $request,
        #[CurrentUser] User $user,
        InvestigationDossierForm $form,
        SaveInvestigationDossier $command,
    ): Response {
        if (!$request->isMethod('POST')) {
            return new Response(
                $this->renderView('investigations/error.html.twig', [
                    'message' => 'กรุณาส่งข้อมูลผ่านแบบฟอร์มสร้างหรือแก้ไขสำนวนสืบสวน',
                    'back_url' => $this->generateUrl('investigation_index'),
                ]),
                405,
                ['Allow' => 'POST']
            );
        }

        $wantsJson = $request->isXmlHttpRequest()
            || str_contains((string)$request->headers->get('Accept', ''), 'application/json');

        try {
            $this->denyAccessUnlessGranted(CaseVoter::CREATE);
            $data = $form->parse($request->request->all());
            $result = $command->run($user, $data);

            $redirectUrl = $this->generateUrl('investigation_edit', [
                'id' => $result['id'],
                'saved' => 1,
            ]);

            if ($wantsJson) {
                return new JsonResponse([
                    'ok' => true,
                    'dossier_id' => $result['id'],
                    'created' => $result['created'],
                    'dossier' => $result['dossier'],
                    'suspects' => $result['suspects'],
                    'teams' => $result['teams'],
                    'activity_logs' => $result['activity_logs'],
                    'redirect_url' => $redirectUrl,
                ], $result['created'] ? 201 : 200);
            }

            return $this->redirect($redirectUrl);
        } catch (WriteFailure $error) {
            $status = (int)$error->getCode() ?: 422;
            if ($wantsJson) {
                return new JsonResponse([
                    'ok' => false,
                    'message' => $error->getMessage(),
                ], $status);
            }
            $dossierId = filter_var($request->request->get('dossier_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $backUrl = $dossierId !== false
                ? $this->generateUrl('investigation_edit', ['id' => (int)$dossierId])
                : $this->generateUrl('investigation_create');
            $headers = $status === 503 ? ['Retry-After' => '1'] : [];
            return new Response(
                $this->renderView('investigations/error.html.twig', [
                    'message' => $error->getMessage(),
                    'back_url' => $backUrl,
                ]),
                $status,
                $headers
            );
        }
    }
}
