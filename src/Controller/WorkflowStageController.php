<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Query\{InvestigationDossierQuery, WorkflowPipelineQuery};
use App\Domain\Access\AccessRole;
use App\Security\CaseVoter;
use App\Security\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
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
        if (in_array($user->scope->role, [AccessRole::Executive, AccessRole::UnitHead], true)) {
            return $this->redirectToRoute('dashboard');
        }
        if ($user->scope->role === AccessRole::None) {
            return $this->render('case/unassigned.html.twig');
        }
        return null;
    }
}
