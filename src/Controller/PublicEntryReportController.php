<?php

declare(strict_types=1);

namespace App\Controller;

use App\Infrastructure\Persistence\Repository\PublicEntryReportRepository;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

final class PublicEntryReportController extends AbstractController
{
    public function __invoke(PublicEntryReportRepository $report): Response
    {
        $since = new DateTimeImmutable('today -29 days', new DateTimeZone('Asia/Bangkok'));
        $agencyTotals = [];
        $recent = [];

        $cutoff = $since->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        foreach ($report->totalsByAgencyAndHour($cutoff) as $row) {
            $agency = $row['agency'] ?? 'ไม่ระบุหน่วยงานตามทะเบียน';
            $count = (int) $row['entries'];
            $agencyTotals[$agency] = ($agencyTotals[$agency] ?? 0) + $count;
            if ($row['hour'] !== null) {
                $recent[] = ['agency' => $agency, 'hour' => $row['hour'], 'count' => $count];
            }
        }

        arsort($agencyTotals);

        return $this->render('report/public-entry.html.twig', [
            'total' => array_sum($agencyTotals),
            'agencyTotals' => $agencyTotals,
            'recent' => $recent,
            'since' => $since->format('Y-m-d'),
            'activity' => $report->latestActivityByAgency($cutoff),
        ]);
    }
}
