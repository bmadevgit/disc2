<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Command\{AssignRole, DeleteRole, WriteFailure};
use App\Form\WriteForm;
use App\Security\{CaseVoter, User};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class RoleController extends AbstractController
{
    public function __invoke(Request $request, #[CurrentUser] User $user, WriteForm $form, AssignRole $assign, DeleteRole $delete): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::ADMIN);
        $input = $request->request->all();
        if (($input['action'] ?? '') === 'delete') {
            try {
                $personalId = $form->assignmentDelete($input);
            } catch (WriteFailure) {
                return $this->redirectToRoute('access_roles');
            }
            try {
                $deleted = $delete->run($user, $personalId);
            } catch (WriteFailure) {
                return $this->redirectToRoute('access_roles', ['error' => 'last_admin']);
            }
            return $this->redirectToRoute('access_roles', $deleted ? ['deleted' => 1] : []);
        }
        try {
            $fields = $form->assignment($input);
        } catch (WriteFailure) {
            return $this->redirectToRoute('access_roles', ['saved' => 1]);
        }
        $requestedAction = is_string($input['action'] ?? null) ? $input['action'] : '';
        try {
            $assign->run($user, $fields, $requestedAction);
        } catch (WriteFailure) {
            return $this->redirectToRoute('access_roles', ['error' => 'last_admin']);
        }
        return $this->redirectToRoute('access_roles', ['saved' => 1]);
    }
}
