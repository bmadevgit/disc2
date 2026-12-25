<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

use DateTimeImmutable;
use DateTimeZone;

final class DashboardFilterAndProcessCardsTest extends WriteTestCase
{
    public function testDashboardFiltersFourProcessGroupCardsSlaAndRbacScope(): void
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Bangkok'));
        $dueSoon = $today->modify('+5 days')->format('Y-m-d');
        $dueNextYear = $today->modify('+400 days')->format('Y-m-d');

        // Seed 3 cases across 2 agencies and 2 months/years:
        // Case 51 (Unit A, 2026-11-10): waiting case (no dossiers/tracks)
        // Case 52 (Unit A, 2026-12-05): linked to Inv 501 (in_progress) + Inq 51 (serious, in_progress, dueSoon) + CSC waiting_dispatch
        // Case 53 (Unit B, 2026-12-12): linked to Inv 502 (skip/closed) + Inq 52 (nonserious, completed) + CSC finalized (order + finished_date)
        $this->db->exec("
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (51, 'DASH-51', 'สำนักปลัดกรุงเทพมหานคร', 'สำนักปลัดกรุงเทพมหานคร', '2'),
                (52, 'DASH-52', 'สำนักปลัดกรุงเทพมหานคร', 'สำนักปลัดกรุงเทพมหานคร', '2'),
                (53, 'DASH-53', 'สำนักงานเขตลาดกระบัง', 'สำนักงานเขตลาดกระบัง', '99');

            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, case_type, stage, received_date)
            VALUES
                (51, 'สำนักปลัดกรุงเทพมหานคร', 'สำนักปลัดกรุงเทพมหานคร', 'ส่วน ก', 'กลุ่ม 1', 'ทุจริต คอร์รัปชั่น',                   'intake',     '2026-11-10'),
                (52, 'สำนักปลัดกรุงเทพมหานคร', 'สำนักปลัดกรุงเทพมหานคร', 'ส่วน ก', 'กลุ่ม 1', 'ทุจริต คอร์รัปชั่น',                   'discipline', '2026-12-05'),
                (53, 'สำนักงานเขตลาดกระบัง',    'สำนักงานเขตลาดกระบัง',    'ส่วน ข', 'กลุ่ม 2', 'ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', 'closed',     '2026-12-12');

            INSERT INTO uat_subjects(id, case_id, sequence_no, reference_code, title_th, first_name_th, last_name_th, active)
            VALUES
                (52, 52, 1, 'SUB-52', 'นาย', 'ลับห้าสอง', 'ทดสอบ', 1),
                (53, 53, 1, 'SUB-53', 'นาง', 'ลับห้าสาม', 'ทดสอบ', 1);

            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_definition, dossier_type, suspect_mode, action_type, action_start_date, created_by_id, created_by_name)
            VALUES
                (501, 'INV-DASH-52', 'สืบสวน 52', 'การเงินและบัญชี', 'known', 'conduct', '2026-12-06', '2', 'เจ้าของสำนวนสมมติ'),
                (502, 'INV-DASH-53', 'สืบสวน 53', 'การเงินและบัญชี', 'known', 'skip',    '2026-12-13', '99', 'เจ้าของนอกสิทธิ์');

            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id)
            VALUES (501, 52), (502, 53);
        ");

        $insTrack = $this->db->prepare("
            INSERT INTO uat_tracks(id, case_id, track_type, set_no, start_date, duration_days, due_date, team_definition)
            VALUES (?, ?, ?, 1, ?, ?, ?, ?)
        ");
        $insTrack->execute([51, 52, 'discipline_serious', '2026-12-08', 120, $dueSoon, 'INQ-DASH-52 · ร้ายแรง']);
        $insTrack->execute([52, 53, 'discipline_nonserious', '2026-12-14', 60, $dueNextYear, 'INQ-DASH-53 · ไม่ร้ายแรง']);

        $this->db->exec("
            INSERT INTO uat_track_subjects(track_id, subject_id) VALUES (51, 52), (52, 53);
            INSERT INTO uat_decisions(id, case_id, subject_id, route_type, track_id, proposal_letter_number, report_kk_date, commander_decision, order_number, order_date, finished_date)
            VALUES
                (51, 52, 52, 'serious',    51, '', '', '', '', '', ''),
                (52, 53, 53, 'nonserious', 52, 'กท 0401/530', '2026-12-15', 'ลดขั้นเงินเดือน', 'กท 0401/531', '2026-12-18', '2026-12-19');
            INSERT INTO uat_kk_reports(id, decision_id, sequence_no, report_date, letter_number, status, note)
            VALUES (52, 52, 1, '2026-12-16', 'รับ ก.ก. 530/2569', 'resolved', 'รับแล้ว');
        ");

        // Promote demo-reader ('3') to executive (sees all agencies).
        $this->db->exec("
            UPDATE uat_access_assignments SET access_role='executive', active=1 WHERE bma_personal_id='3';
            DELETE FROM uat_user_roles WHERE bma_personal_id='3';
            INSERT INTO uat_user_roles(bma_personal_id, access_role) VALUES ('3', 'executive');
        ");
        $this->login('demo-reader');

        // 1. Unfiltered executive dashboard: compact filter bar replaces static scope text, 4 process-group cards + SLA + AI intact.
        $dash = $this->client->request('GET', '/admin.php');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('ขอบเขตสถิติ:', $dash->text());
        self::assertCount(1, $dash->filter('form#dashboard-filter-form select[name="unit"]'));
        self::assertCount(1, $dash->filter('form#dashboard-filter-form select[name="month"]'));
        self::assertCount(1, $dash->filter('form#dashboard-filter-form select[name="year"]'));
        self::assertCount(1, $dash->filter('form#dashboard-filter-form a[href="/admin.php"][aria-label="ล้างตัวกรอง"]'));
        self::assertCount(1, $dash->filter('#sla-tracker'));
        self::assertCount(1, $dash->filter('.ai-panel'));

        // Executive sees both agencies in หน่วยงาน dropdown (plus fixture unit).
        $execUnits = $dash->filter('select[name="unit"] option')->each(static fn ($o): string => trim($o->text()));
        self::assertContains('สำนักปลัดกรุงเทพมหานคร', $execUnits);
        self::assertContains('สำนักงานเขตลาดกระบัง', $execUnits);

        // 4 Process-Group Cards & Links.
        self::assertSame('/index.php', $dash->filter('[data-process-card="cases"] a.dash-card-link')->attr('href'));
        self::assertSame('/investigations', $dash->filter('[data-process-card="investigations"] a.dash-card-link')->attr('href'));
        self::assertSame('/inquiries', $dash->filter('[data-process-card="inquiries"] a.dash-card-link')->attr('href'));
        self::assertSame(
            ['/csc/tracking', '/csc/penalties'],
            $dash->filter('[data-process-card="discipline"] a.dash-card-link')->each(static fn ($a): string => (string)$a->attr('href'))
        );

        // Unfiltered counts include seeded Cases 1, 51, 52, 53 (4 total cases), 2 investigations, 2 inquiries, 2 CSC discipline records.
        self::assertSame('4', trim($dash->filter('[data-process-card="cases"] b')->text()));
        self::assertSame('2', trim($dash->filter('[data-process-card="investigations"] b')->text()));
        self::assertSame('2', trim($dash->filter('[data-process-card="inquiries"] b')->text()));
        self::assertSame('2', trim($dash->filter('[data-process-card="discipline"] b')->text()));
        self::assertStringContainsString('DASH-52', $dash->filter('#sla-tracker')->text());

        // 1b. 2 Analytics Charts (Case Types & Monthly Trend) present, accurate, and PII-free.
        self::assertCount(1, $dash->filter('.dash-charts-grid #chart-case-types'));
        self::assertCount(1, $dash->filter('.dash-charts-grid #chart-monthly-cases'));
        self::assertStringContainsString('ทุจริต คอร์รัปชั่น', $dash->filter('#chart-case-types')->text());
        self::assertStringContainsString('ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', $dash->filter('#chart-case-types')->text());
        self::assertStringContainsString('สืบสวน 2', preg_replace('/\s+/', ' ', trim($dash->filter('#chart-case-types .dash-dossier-type-strip')->text())));
        self::assertCount(12, $dash->filter('#chart-monthly-cases [data-month-bar]'));
        self::assertSame('3', $dash->filter('#chart-monthly-cases [data-month-bar="12"]')->attr('data-month-count'));
        self::assertSame('1', $dash->filter('#chart-monthly-cases [data-month-bar="11"]')->attr('data-month-count'));
        self::assertStringContainsString('เดือนที่มีเรื่องสูงสุด:', $dash->filter('#chart-monthly-cases [data-peak-caption]')->text());
        self::assertStringContainsString('ธันวาคม', $dash->filter('#chart-monthly-cases [data-peak-caption]')->text());
        self::assertStringNotContainsString('ลับห้าสอง', $dash->filter('.dash-charts-grid')->text());
        self::assertStringNotContainsString('DASH-52', $dash->filter('.dash-charts-grid')->text());

        // 2. Filter by หน่วยงาน = สำนักปลัดกรุงเทพมหานคร -> recomputes all 4 cards & SLA table.
        $unitA = $this->client->request('GET', '/admin.php?unit=' . urlencode('สำนักปลัดกรุงเทพมหานคร'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('2', trim($unitA->filter('[data-process-card="cases"] b')->text()));
        self::assertSame('1', trim($unitA->filter('[data-process-card="investigations"] b')->text()));
        self::assertSame('1', trim($unitA->filter('[data-process-card="inquiries"] b')->text()));
        self::assertSame('1', trim($unitA->filter('[data-process-card="discipline"] b')->text()));
        self::assertStringContainsString('DASH-52', $unitA->filter('#sla-tracker')->text());

        // Filter by หน่วยงาน = สำนักงานเขตลาดกระบัง -> 1 closed case, 1 skip inv, 1 completed inq, 1 finalized discipline, 0 SLA due within 30d.
        $unitB = $this->client->request('GET', '/admin.php?unit=' . urlencode('สำนักงานเขตลาดกระบัง'));
        self::assertSame('1', trim($unitB->filter('[data-process-card="cases"] b')->text()));
        self::assertSame('1', trim($unitB->filter('[data-process-card="investigations"] b')->text()));
        self::assertSame('1', trim($unitB->filter('[data-process-card="inquiries"] b')->text()));
        self::assertSame('1', trim($unitB->filter('[data-process-card="discipline"] b')->text()));
        self::assertStringNotContainsString('DASH-52', $unitB->filter('#sla-tracker')->text());

        // 3. Filter by เดือน = 11 & ปี = 2569 (2026) -> matches only Case 51 (waiting case), highlights Nov bar while keeping 2026 monthly trend.
        $nov = $this->client->request('GET', '/admin.php?month=11&year=2569');
        self::assertSame('1', trim($nov->filter('[data-process-card="cases"] b')->text()));
        self::assertSame('0', trim($nov->filter('[data-process-card="investigations"] b')->text()));
        self::assertSame('0', trim($nov->filter('[data-process-card="inquiries"] b')->text()));
        self::assertSame('0', trim($nov->filter('[data-process-card="discipline"] b')->text()));
        self::assertSame('1', $nov->filter('#chart-monthly-cases [data-month-bar="11"]')->attr('data-month-selected'));
        self::assertSame('0', $nov->filter('#chart-monthly-cases [data-month-bar="12"]')->attr('data-month-selected'));
        self::assertSame('3', $nov->filter('#chart-monthly-cases [data-month-bar="12"]')->attr('data-month-count'));

        // Empty-state handling when filtering a year with 0 records (2568 / 2025).
        $emptyYear = $this->client->request('GET', '/admin.php?year=2568');
        self::assertSame('ไม่มีข้อมูลในช่วงที่เลือก', trim($emptyYear->filter('[data-chart-empty="case-types"]')->text()));
        self::assertSame('ไม่มีข้อมูลในช่วงที่เลือก', trim($emptyYear->filter('[data-chart-empty="monthly-cases"]')->text()));

        // 4. Scoped agency_head RBAC: only sees own allowed agency ('สำนักงานเขตลาดกระบัง') and cannot bypass via ?unit=...
        $this->db->exec("
            UPDATE uat_access_assignments
            SET access_role='agency_head', unit_level1='สำนักงานเขตลาดกระบัง', unit_level2='', unit_level3='', unit_level4='', active=1
            WHERE bma_personal_id='3';
            DELETE FROM uat_user_roles WHERE bma_personal_id='3';
            INSERT INTO uat_user_roles(bma_personal_id, access_role) VALUES ('3', 'agency_head');
        ");
        $this->login('demo-reader');

        $scopedDash = $this->client->request('GET', '/admin.php?unit=' . urlencode('สำนักปลัดกรุงเทพมหานคร'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $scopedUnits = $scopedDash->filter('select[name="unit"] option')->each(static fn ($o): string => trim($o->text()));
        self::assertContains('สำนักงานเขตลาดกระบัง', $scopedUnits);
        self::assertNotContains('สำนักปลัดกรุงเทพมหานคร', $scopedUnits);
        self::assertSame('1', trim($scopedDash->filter('[data-process-card="cases"] b')->text()));
        self::assertStringNotContainsString('DASH-52', $scopedDash->filter('#sla-tracker')->text());
        self::assertStringContainsString('ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', $scopedDash->filter('#chart-case-types')->text());
        self::assertStringNotContainsString('ทุจริต คอร์รัปชั่น', $scopedDash->filter('#chart-case-types')->text());
        self::assertSame('1', $scopedDash->filter('#chart-monthly-cases [data-month-bar="12"]')->attr('data-month-count'));
        self::assertSame('0', $scopedDash->filter('#chart-monthly-cases [data-month-bar="11"]')->attr('data-month-count'));

        // 5. case_owner remains redirected away from /admin.php.
        $this->login('demo-owner');
        $this->client->request('GET', '/admin.php');
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
    }
}
