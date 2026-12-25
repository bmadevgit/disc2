<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Command\{CreateCase, DeleteCase, WriteFailure};
use App\Form\WriteForm;
use App\Security\{CaseVoter, User};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request, Response};
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class CaseWriteController extends AbstractController
{
    public function __invoke(Request $request, #[CurrentUser] User $user, WriteForm $form, CreateCase $create, DeleteCase $delete, SubjectWriteController $subjects, WorkflowController $workflow): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('ต้องส่งแบบฟอร์ม', 405, ['Allow'=>'POST']);
        }
        $input = $request->request->all();
        $action = $input['action'] ?? '';
        $wantsJson = in_array($action, ['save_decision', 'delete_case'], true) && $this->expectsJson($request);
        try {
            if ($action === 'create_case') {
                $this->denyAccessUnlessGranted(CaseVoter::CREATE);
                $id = $create->run($user, $form->caseFields($input, true), $form->intakeDetail($input));
                if (($input['return_to'] ?? '') === 'case_index') {
                    return $this->redirectToRoute('case_index', ['saved'=>1]);
                }
                return $this->redirectToRoute('case_detail', ['id'=>$id, 'page'=>1, 'saved'=>1]);
            }
            $id = CaseVoter::caseId($input['case_id'] ?? null);
            if ($id === null) {
                return $wantsJson
                    ? new JsonResponse(['ok' => false, 'message' => 'ไม่พบสำนวน'], 404)
                    : new Response('ไม่พบสำนวน', 404);
            }
            $this->denyAccessUnlessGranted(CaseVoter::WRITE, $id);
            if ($action === 'delete_case') {
                $delete->run($user, $id);
                if ($wantsJson) {
                    return new JsonResponse(['ok' => true, 'message' => 'ลบเรื่องเรียบร้อยแล้ว']);
                }
                return $this->redirectToRoute('case_index', ['deleted' => 1]);
            }
            if ($action === 'save_page1') {
                return $subjects->savePageOne($user, $id, $input);
            }
            $response = $workflow->save($user, $id, $input);
            if ($wantsJson) {
                return new JsonResponse(['ok' => true, 'message' => 'บันทึกคำสั่งและรายงาน ก.ก. เรียบร้อยแล้ว']);
            }
            return $response;
        } catch (WriteFailure $error) {
            if ($wantsJson) {
                $status = (int)$error->getCode() ?: 422;
                return new JsonResponse(['ok' => false, 'message' => $error->getMessage()], $status);
            }
            return WriteErrorResponse::from($error);
        }
    }

    public function delete(int $id, Request $request, #[CurrentUser] User $user, DeleteCase $delete): Response
    {
        $wantsJson = $this->expectsJson($request);
        $this->denyAccessUnlessGranted(CaseVoter::WRITE, $id);
        try {
            $delete->run($user, $id);
            if ($wantsJson) {
                return new JsonResponse(['ok' => true, 'message' => 'ลบเรื่องเรียบร้อยแล้ว']);
            }
            return $this->redirectToRoute('case_index', ['deleted' => 1]);
        } catch (WriteFailure $error) {
            if ($wantsJson) {
                $status = (int)$error->getCode() ?: 422;
                return new JsonResponse(['ok' => false, 'message' => $error->getMessage()], $status);
            }
            return WriteErrorResponse::from($error);
        }
    }

    private function expectsJson(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || str_contains((string)$request->headers->get('Accept', ''), 'application/json');
    }
}
