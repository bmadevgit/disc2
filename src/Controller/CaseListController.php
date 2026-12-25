<?php

declare(strict_types=1);

namespace App\Controller;

use App\Application\Query\CaseListQuery;
use App\Infrastructure\Persistence\Repository\{AuditRepository, CaseRepository};
use App\Security\CaseVoter;
use App\Security\User;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class CaseListController extends AbstractController
{
    public function __invoke(Request $request, #[CurrentUser] User $user, CaseListQuery $query): Response
    {
        return $this->render('case/index.html.twig', $query->fetch($user->scope, $request->query->all()));
    }

    public function create(CaseRepository $cases): Response
    {
        $this->denyAccessUnlessGranted(CaseVoter::CREATE);
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
        $buddhistYear = (int)$now->format('Y') + 543;
        $month = $now->format('m');
        $sequence = str_pad((string)$cases->nextSequence(), 5, '0', STR_PAD_LEFT);
        $prefix = 'BMA';

        return $this->render('case/create.html.twig', [
            'mode' => 'create',
            'edit' => true,
            'caseId' => null,
            'generatedCode' => sprintf('%s-%d%s-%s', $prefix, $buddhistYear, $month, $sequence),
            'codeParts' => [
                'agency' => $prefix,
                'year' => (string)$buddhistYear,
                'month' => $month,
                'sequence' => $sequence,
            ],
            'intake' => [
                'case_number' => sprintf('%s-%d%s-%s', $prefix, $buddhistYear, $month, $sequence),
                'preliminary_allegation' => '',
                'agency_level1' => '',
                'agency_bureau' => '',
                'agency_division' => '',
                'agency_section' => '',
                'responsible_unit' => '',
                'unit_level2' => '',
                'unit_level3' => '',
                'unit_level4' => '',
                'received_date' => '',
                'bma_received_date' => '',
                'sources' => [[
                    'source_type' => '',
                    'source_other' => '',
                    'doc_number' => '',
                    'doc_date' => '',
                    'urgency_level' => 'ปกติ',
                    'confidentiality_level' => 'ปกติ',
                ]],
            ],
        ]);
    }

    public function view(Request $request, CaseRepository $cases, AuditRepository $audit): Response
    {
        $id = ReadParameters::integer($request, 'id');
        $this->denyAccessUnlessGranted(CaseVoter::READ, $id);
        $case = $cases->find($id);
        if ($case === null) {
            return new Response('ไม่พบสำนวน', 404);
        }
        $snapshot = $audit->latestIntake($id);
        $rawUnit = (string)($case['responsible_unit'] ?: ($case['หน่วยงานต้นเรื่อง'] ?? ''));
        $unitParts = array_map('trim', explode(' / ', $rawUnit, 2));
        $rawLevel2 = (string)($case['unit_level2'] ?? '');
        $level2Parts = array_map('trim', explode(' · ', $rawLevel2, 2));

        $sources = is_array($snapshot['sources'] ?? null) && $snapshot['sources'] !== []
            ? $snapshot['sources']
            : [[
                'source_type' => (string)($case['source_type'] ?? ''),
                'source_other' => (string)($case['source_other'] ?? ''),
                'doc_number' => '',
                'doc_date' => '',
                'urgency_level' => 'ปกติ',
                'confidentiality_level' => 'ปกติ',
            ]];

        $caseNumber = (string)($case['เลขที่สำนวน'] ?: '#' . $id);
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'));
        $requestedView = $request->query->getString('mode') === 'view';
        $isLinked = $cases->isLinkedToDossier($id);
        $isClosed = $cases->isCaseClosed($id);
        $canWrite = $this->isGranted(CaseVoter::WRITE, $id);
        $canModify = !$isLinked && !$isClosed && $canWrite;

        return $this->render('case/create.html.twig', [
            'mode' => 'edit',
            'edit' => !$requestedView && $canModify,
            'requestedView' => $requestedView,
            'isLinkedToDossier' => $isLinked,
            'canModify' => $canModify,
            'caseId' => $id,
            'generatedCode' => $caseNumber,
            'codeParts' => [
                'agency' => 'BMA',
                'year' => (string)((int)$now->format('Y') + 543),
                'month' => $now->format('m'),
                'sequence' => str_pad((string)$id, 5, '0', STR_PAD_LEFT),
            ],
            'intake' => [
                'case_number' => $caseNumber,
                'preliminary_allegation' => (string)($case['preliminary_allegation'] ?? ''),
                'agency_level1' => (string)($snapshot['agency_level1'] ?? ($unitParts[0] ?? '')),
                'agency_bureau' => (string)($snapshot['agency_bureau'] ?? ($unitParts[1] ?? '')),
                'agency_division' => (string)($snapshot['agency_division'] ?? ($level2Parts[0] ?? '')),
                'agency_section' => (string)($snapshot['agency_section'] ?? ($level2Parts[1] ?? '')),
                'responsible_unit' => $rawUnit,
                'unit_level2' => $rawLevel2,
                'unit_level3' => (string)($case['unit_level3'] ?? ''),
                'unit_level4' => (string)($case['unit_level4'] ?? ''),
                'received_date' => (string)($case['received_date'] ?? ''),
                'bma_received_date' => (string)($snapshot['bma_received_date'] ?? ''),
                'sources' => $sources,
            ],
        ]);
    }
}
