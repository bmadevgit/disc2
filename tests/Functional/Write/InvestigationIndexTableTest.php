<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

final class InvestigationIndexTableTest extends WriteTestCase
{
    public function testFiveKpiCardsFiltersElapsedDurationAndRemovedSecondaryTable(): void
    {
        $original = Clock::get();
        Clock::set(new MockClock('2026-12-23 10:00:00', 'Asia/Bangkok'));
        try {
            // Prepare 5 dossiers owned by demo-owner ('2'):
            // #1 INV-OPEN     (active, start 2026-12-03, due 2027-01-17 => เหลือ 25 วัน; 2 teams incl. กรณีอื่น; 2 suspects) -> EDITABLE & DELETABLE
            // #2 INV-TERM     (closed via commander_decision='ยุติเรื่อง', start 2026-12-01, directive 2026-12-10 => ใช้เวลาทั้งหมด 10 วัน, ยุติเรื่อง: 2026-12-10) -> LOCKED
            // #3 INV-FWD      (forwarded via discipline_serious, start 2026-12-05, directive 2026-12-20 => ใช้เวลาทั้งหมด 16 วัน, ส่งสอบสวน: 2026-12-20) -> LOCKED
            // #4 INV-SKIP     (action_type='skip', unforwarded, '-' & งดสืบสวนตามระเบียบ) -> EDITABLE & DELETABLE
            // #5 INV-OVERDUE  (active, due 2026-12-20 => เกินกำหนด 3 วัน) -> EDITABLE & DELETABLE
            $this->db->exec("
                INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
                VALUES
                    (2, 'UAT-15', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (3, 'UAT-16', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (4, 'UAT-17', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (5, 'UAT-18', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (6, 'UAT-19', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (7, 'UAT-20', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2');
                INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
                VALUES
                    (2, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (3, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (4, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (5, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                    (6, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (7, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding');

                INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_definition, dossier_type, dossier_type_other, suspect_mode, action_type, skip_reason_category, created_by_id, created_by_name)
                VALUES
                    (1, 'INV-OPEN', 'สำนวนเปิดอยู่', 'ทุจริต คอร์รัปชั่น', '', 'known', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (2, 'INV-TERM', 'สำนวนยุติเรื่องแล้ว', 'ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', '', 'unknown', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (3, 'INV-FWD', 'สำนวนส่งต่อเมนู 3', 'ทุจริต คอร์รัปชั่น', '', 'known', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (4, 'INV-SKIP', 'สำนวนงดสืบสวน', '', '', 'unknown', 'skip', 'ป.ป.ช./ป.ป.ท. ชี้มูลความผิดแล้ว', '2', 'เจ้าของสำนวนสมมติ'),
                    (5, 'INV-OVERDUE', 'สำนวนเกินกำหนด', 'ทุจริต คอร์รัปชั่น', '', 'unknown', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ');

                INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES (1,2),(1,3),(2,4),(3,5),(4,6),(5,7);

                INSERT INTO uat_investigation_suspects(id, dossier_id, sequence_no, alias_name, personnel_type, current_status, remarks)
                VALUES
                    (1, 1, 1, 'นาย ก. ลับ', 'ข้าราชการกรุงเทพมหานครสามัญ', 'ปฏิบัติงานอยู่', 'หมายเหตุ ก.'),
                    (2, 1, 2, 'นาง ข. ลับ', 'ลูกจ้างชั่วคราว', 'ลาออก', 'หมายเหตุ ข.'),
                    (3, 3, 1, 'นาย ค. ลับ', 'พนักงานกรุงเทพมหานคร', 'พักราชการ/พักงาน', '');

                INSERT INTO uat_investigation_teams(id, dossier_id, team_no, team_definition, dossier_type, dossier_type_other, investigation_method, count_start_date, duration_days, due_date)
                VALUES
                    (1, 1, 1, 'ชุดจัดซื้อ', 'ทุจริต คอร์รัปชั่น', '', 'fact_finding_committee', '2026-12-03', 30, '2027-01-02'),
                    (2, 1, 2, 'ชุดทรัพย์สิน', 'กรณีอื่น', 'ความเสียหายทรัพย์สิน', 'assigned_officer', '', 0, ''),
                    (3, 2, 1, 'ชุดยุติ', 'ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', '', 'fact_checking_committee', '2026-12-01', 30, '2026-12-30'),
                    (4, 3, 1, 'ชุดส่งต่อ', 'ทุจริต คอร์รัปชั่น', '', 'fact_finding_committee', '2026-12-05', 30, '2027-01-03'),
                    (5, 5, 1, 'ชุดเกินกำหนด', 'ทุจริต คอร์รัปชั่น', '', 'fact_finding_committee', '2026-11-21', 30, '2026-12-20');

                INSERT INTO uat_investigation_team_extensions(id, team_id, extension_no, additional_days, new_due_date, reason)
                VALUES (1, 1, 1, 15, '2027-01-17', 'ขอขยายเวลา');

                INSERT INTO uat_investigation_team_results(id, team_id, report_outcome, directive_date, commander_decision)
                VALUES
                    (1, 3, 'ไม่มีมูล', '2026-12-10', 'ยุติเรื่อง'),
                    (2, 4, 'มีมูล', '2026-12-20', '');

                INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days)
                VALUES (20, 5, 'discipline_serious', 1, 120);
            ");

            $this->login('demo-owner');
            $page = $this->client->request('GET', '/investigations');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());

            // 1. Secondary table is removed completely.
            self::assertStringNotContainsString('รายการเรื่องในขั้นสืบสวนข้อเท็จจริงตามขอบเขตสิทธิ์', $page->text());

            // 2. Compact 4 KPI stat cards with exact titles, counts, and active state attributes.
            self::assertCount(4, $page->filter('.pipeline-kpi-grid.inv-kpi-grid [data-stat-card]'));
            self::assertSame('5', $page->filter('[data-stat-card="total"] b')->text());
            self::assertSame('2', $page->filter('[data-stat-card="in_progress"] b')->text());
            self::assertSame('1', $page->filter('[data-stat-card="closed"] b')->text());
            self::assertSame('1', $page->filter('[data-stat-card="forwarded"] b')->text());
            self::assertSame('สำนวนสืบสวนทั้งหมด', trim($page->filter('[data-stat-card="total"] span')->text()));
            self::assertSame('อยู่ระหว่างการสืบสวน', trim($page->filter('[data-stat-card="in_progress"] span')->text()));
            self::assertSame('ยุติเรื่อง', trim($page->filter('[data-stat-card="closed"] span')->text()));
            self::assertSame('ส่งสอบสวน', trim($page->filter('[data-stat-card="forwarded"] span')->text()));
            self::assertSame('true', $page->filter('[data-stat-card="total"]')->attr('aria-pressed'));
            self::assertSame('false', $page->filter('[data-stat-card="closed"]')->attr('aria-pressed'));

            // 3. Search & filter bar with icon buttons (matching /index.php).
            $searchBtn = $page->filter('form.case-filter-bar button[type="submit"]');
            self::assertCount(1, $searchBtn);
            self::assertSame('ค้นหา', $searchBtn->attr('aria-label'));
            self::assertSame('ค้นหา', $searchBtn->attr('title'));
            self::assertCount(1, $searchBtn->filter('svg'));
            $resetBtn = $page->filter('form.case-filter-bar a[data-tooltip="ล้างตัวกรอง"]');
            self::assertCount(1, $resetBtn);
            self::assertSame('/investigations', $resetBtn->attr('href'));
            self::assertCount(1, $resetBtn->filter('svg'));

            // 4. Exact 6 column headers.
            self::assertSame(
                ['รหัส', 'ประเภทสำนวน', 'จำนวนผู้ถูกกล่าวหา', 'วิธีดำเนินการสืบสวน', 'ระยะเวลา', 'จัดการ'],
                $page->filter('#inv-dossiers-table thead th')->each(static fn ($th): string => trim($th->text()))
            );

            // 5. Row #1 (active INV-OPEN): เหลือ 25 วัน + 2027-01-17, View+Edit+Delete, no inline suspect/team details.
            $row1 = $page->filter('#inv-dossiers-table tr[data-dossier-id="1"]');
            $cells1 = $row1->filter('td');
            self::assertSame('INV-OPEN', trim($cells1->eq(0)->filter('b')->text()));
            self::assertSame(['UAT-15', 'UAT-16'], $cells1->eq(0)->filter('a.dossier-code-link')->each(static fn ($a): string => trim($a->text())));
            self::assertStringContainsString('ทุจริต คอร์รัปชั่น', $cells1->eq(1)->text());
            self::assertStringContainsString('กรณีอื่น: ความเสียหายทรัพย์สิน', $cells1->eq(1)->text());
            self::assertStringContainsString('2 ราย', $cells1->eq(2)->text());
            self::assertStringNotContainsString('นาย ก. ลับ', $cells1->eq(2)->text());
            self::assertStringContainsString('ดำเนินการสืบสวน (2 ชุด)', $cells1->eq(3)->text());
            self::assertStringNotContainsString('ชุดจัดซื้อ', $cells1->eq(3)->text());
            self::assertStringContainsString('เหลือ 25 วัน', $cells1->eq(4)->text());
            self::assertStringContainsString('2027-01-17', $cells1->eq(4)->text());
            self::assertCount(1, $cells1->eq(5)->filter('a[data-tooltip="ดูรายละเอียด"]'));
            self::assertCount(1, $cells1->eq(5)->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(1, $cells1->eq(5)->filter('form[data-dossier-delete-form] button[data-tooltip="ลบ"]'));

            // 6. Row #2 (closed INV-TERM): total elapsed duration (ใช้เวลาทั้งหมด 10 วัน) + ยุติเรื่อง: 2026-12-10, LOCKED.
            $row2 = $page->filter('#inv-dossiers-table tr[data-dossier-id="2"]');
            self::assertStringContainsString('ใช้เวลาทั้งหมด 10 วัน', $row2->filter('td')->eq(4)->text());
            self::assertStringContainsString('ยุติเรื่อง: 2026-12-10', $row2->filter('td')->eq(4)->text());
            self::assertCount(0, $row2->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $row2->filter('form[data-dossier-delete-form]'));

            // 7. Row #3 (forwarded INV-FWD): total elapsed duration (ใช้เวลาทั้งหมด 16 วัน) + ส่งสอบสวน: 2026-12-20, LOCKED.
            $row3 = $page->filter('#inv-dossiers-table tr[data-dossier-id="3"]');
            self::assertStringContainsString('ใช้เวลาทั้งหมด 16 วัน', $row3->filter('td')->eq(4)->text());
            self::assertStringContainsString('ส่งสอบสวน: 2026-12-20', $row3->filter('td')->eq(4)->text());
            self::assertCount(0, $row3->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $row3->filter('form[data-dossier-delete-form]'));

            // 8. Row #4 (unforwarded skip INV-SKIP): '-' & งดสืบสวนตามระเบียบ, EDITABLE & DELETABLE.
            $row4 = $page->filter('#inv-dossiers-table tr[data-dossier-id="4"]');
            self::assertStringContainsString('งดสืบสวนตามระเบียบ', $row4->filter('td')->eq(4)->text());
            self::assertCount(1, $row4->filter('a[data-tooltip="แก้ไข"]'));

            // 9. Row #5 (active overdue INV-OVERDUE): เกินกำหนด 3 วัน + 2026-12-20.
            $row5 = $page->filter('#inv-dossiers-table tr[data-dossier-id="5"]');
            self::assertStringContainsString('เกินกำหนด 3 วัน', $row5->filter('td')->eq(4)->text());
            self::assertStringContainsString('2026-12-20', $row5->filter('td')->eq(4)->text());

            // 10. Clicking KPI stat cards and using search/date filters filter rows while keeping 4 KPI counts stable and highlighting active card.
            $closedFilter = $this->client->request('GET', '/investigations?status=closed');
            self::assertSame(['INV-TERM'], $closedFilter->filter('#inv-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));
            self::assertSame('5', $closedFilter->filter('[data-stat-card="total"] b')->text());
            self::assertSame('true', $closedFilter->filter('[data-stat-card="closed"]')->attr('aria-pressed'));
            self::assertStringContainsString('is-active', (string)$closedFilter->filter('[data-stat-card="closed"]')->attr('class'));

            $fwdFilter = $this->client->request('GET', '/investigations?status=forwarded');
            self::assertSame(['INV-FWD'], $fwdFilter->filter('#inv-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));

            $searchQ = $this->client->request('GET', '/investigations?q=UAT-15');
            self::assertSame(['INV-OPEN'], $searchQ->filter('#inv-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));

            $dateFilter = $this->client->request('GET', '/investigations?date=completed&date_from=2026-12-15&date_to=2026-12-25');
            self::assertSame(['INV-FWD'], $dateFilter->filter('#inv-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));

            // 11. Executive viewer sees all 5 dossiers, accurate stats, modals, and ZERO Edit/Delete actions.
            $this->db->exec("UPDATE uat_access_assignments SET access_role='executive', active=1 WHERE bma_personal_id='3';
                DELETE FROM uat_user_roles WHERE bma_personal_id='3';
                INSERT INTO uat_user_roles(bma_personal_id, access_role) VALUES ('3', 'executive');");
            $this->login('demo-reader');
            $execPage = $this->client->request('GET', '/investigations');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame('5', $execPage->filter('[data-stat-card="total"] b')->text());
            self::assertCount(5, $execPage->filter('#inv-dossiers-table tbody tr'));
            self::assertCount(5, $execPage->filter('#inv-dossiers-table a[data-tooltip="ดูรายละเอียด"]'));
            self::assertCount(0, $execPage->filter('#inv-dossiers-table a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $execPage->filter('#inv-dossiers-table form[data-dossier-delete-form]'));
        } finally {
            Clock::set($original);
        }
    }

    public function testDeleteInvestigationDossierEnforcesCsrfOwnershipAndEligibility(): void
    {
        $this->db->exec("
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (2, 'UAT-OPEN', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (3, 'UAT-TERM', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (4, 'UAT-FWD',  'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
            VALUES
                (2, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (3, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (4, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline');

            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
            VALUES
                (1, 'INV-DEL-OPEN', 'ทุจริต คอร์รัปชั่น', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (2, 'INV-DEL-TERM', 'ทุจริต คอร์รัปชั่น', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (3, 'INV-DEL-FWD',  'ทุจริต คอร์รัปชั่น', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ');

            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES (1,2),(2,3),(3,4);
            INSERT INTO uat_investigation_teams(id, dossier_id, team_no, investigation_method) VALUES (1,1,1,'assigned_officer'),(2,2,1,'assigned_officer'),(3,3,1,'assigned_officer');
            INSERT INTO uat_investigation_team_results(id, team_id, report_outcome, commander_decision) VALUES (1,2,'ไม่มีมูล','ยุติเรื่อง');
            INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days) VALUES (30,2,'fact',1,30),(31,4,'discipline_nonserious',1,60);
        ");

        // Non-owner (group_head / admin) gets 403 Forbidden.
        foreach (['demo-reader', 'demo-admin'] as $other) {
            $this->login($other);
            $this->post([], 403, '/investigations/1/delete');
            $this->client->request('POST', '/investigations/1/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
            self::assertFalse(json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['ok']);
        }

        // Invalid CSRF gets 419.
        $this->login('demo-owner');
        $this->client->request('POST', '/investigations/1/delete', ['csrf' => 'bad-token']);
        self::assertSame(419, $this->client->getResponse()->getStatusCode());

        // Owner trying to delete terminated (#2) or forwarded (#3) dossier gets 409 Conflict.
        foreach ([2, 3] as $lockedId) {
            $this->post([], 409, '/investigations/'.$lockedId.'/delete');
            $this->client->request('POST', '/investigations/'.$lockedId.'/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(409, $this->client->getResponse()->getStatusCode());
            $payload = json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($payload['ok']);
        }
        self::assertCount(3, $this->rows('SELECT id FROM uat_investigation_dossiers'));

        // Owner CAN delete eligible open dossier (#1); dossier cascades and orphaned case reverts to case_info (waiting).
        $this->client->request('POST', '/investigations/1/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertTrue(json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['ok']);

        self::assertSame([], $this->rows('SELECT id FROM uat_investigation_dossiers WHERE id=1'));
        self::assertSame([], $this->rows('SELECT * FROM uat_investigation_dossier_cases WHERE dossier_id=1'));
        self::assertSame([], $this->rows("SELECT * FROM uat_tracks WHERE case_id=2 AND track_type='fact'"));
        self::assertSame('case_info', $this->rows('SELECT stage FROM uat_case_meta WHERE case_id=2')[0]['stage']);
        self::assertCount(1, $this->rows("SELECT id FROM uat_audit_log WHERE action='delete_investigation_dossier'"));
    }

    public function testMethodModalKpiStripSuspectsSectionDurationBreakdownAndRbac(): void
    {
        $original = Clock::get();
        Clock::set(new MockClock('2026-12-23 10:00:00', 'Asia/Bangkok'));
        try {
            $this->db->exec("
                INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
                VALUES
                    (11, 'UAT-M1', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (12, 'UAT-M2', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (13, 'UAT-M3', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (14, 'UAT-M4', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (15, 'UAT-M5', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (16, 'UAT-M6', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (17, 'UAT-OUT', 'หน่วยงานนอกขอบเขต', 'หน่วยงานนอกขอบเขต', '99');
                INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
                VALUES
                    (11, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (12, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (13, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (14, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (15, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                    (16, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                    (17, 'หน่วยงานนอกขอบเขต', 'หน่วยงานนอกขอบเขต', 'ส่วนอื่น', 'กลุ่มงานอื่น', 'fact_finding');

                INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_definition, dossier_type, suspect_mode, action_type, skip_reason_category, created_by_id, created_by_name)
                VALUES
                    (11, 'INV-M-BLUE',  'สำนวนปกติเหลือเกิน 3 วัน', 'ทุจริต คอร์รัปชั่น', 'known', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (12, 'INV-M-AMBER', 'สำนวนใกล้ครบกำหนด', 'ทุจริต คอร์รัปชั่น', 'unknown', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (13, 'INV-M-RED',   'สำนวนเกินกำหนด', 'ทุจริต คอร์รัปชั่น', 'unknown', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (14, 'INV-M-TERM',  'สำนวนยุติเรื่อง', 'ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', 'unknown', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (15, 'INV-M-FWD',   'สำนวนส่งสอบสวน', 'ทุจริต คอร์รัปชั่น', 'known', 'conduct', '', '2', 'เจ้าของสำนวนสมมติ'),
                    (16, 'INV-M-SKIP',  'สำนวนงดสืบสวน', '', 'unknown', 'skip', 'ป.ป.ช./ป.ป.ท. ชี้มูลความผิดแล้ว', '2', 'เจ้าของสำนวนสมมติ'),
                    (17, 'INV-M-OTHER', 'สำนวนนอกขอบเขตสิทธิ์', 'ทุจริต คอร์รัปชั่น', 'known', 'conduct', '', '99', 'ผู้ใช้อื่น');

                INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id)
                VALUES (11,11),(12,12),(13,13),(14,14),(15,15),(16,16),(17,17);

                INSERT INTO uat_investigation_suspects(id, dossier_id, sequence_no, alias_name, personnel_type, current_status, remarks, updated_at)
                VALUES
                    (11, 11, 1, 'นางสาว จ.', 'ข้าราชการกรุงเทพมหานครสามัญ', 'ปฏิบัติงานอยู่', 'หมายเหตุ จ.', '2026-12-20 10:00:00'),
                    (12, 11, 2, 'นาง ข. ลับ', 'ลูกจ้างชั่วคราว', 'ลาออก', 'หมายเหตุ ข.', '2026-12-22 10:00:00'),
                    (13, 15, 1, 'นาย ค. ลับ', 'พนักงานกรุงเทพมหานคร', 'พักราชการ/พักงาน', '', '2026-12-19 10:00:00'),
                    (14, 17, 1, 'ผู้ต้องหานอกสิทธิ์', 'ข้าราชการกรุงเทพมหานครสามัญ', 'ปฏิบัติงานอยู่', 'ข้อมูลลับนอกสิทธิ์', '2026-12-20 10:00:00');

                INSERT INTO uat_investigation_teams(id, dossier_id, team_no, team_definition, dossier_type, investigation_method, order_number, order_date, count_start_date, duration_days, due_date)
                VALUES
                    (11, 11, 1, 'ชุดจัดซื้อ', 'ทุจริต คอร์รัปชั่น', 'fact_finding_committee', 'กท 100/2569', '2026-12-01', '2026-12-03', 30, '2027-01-02'),
                    (18, 11, 2, 'ชุดพัสดุ', 'ทุจริต คอร์รัปชั่น', 'assigned_officer', '', '', '2026-12-10', 30, '2027-01-08'),
                    (12, 12, 1, 'ชุดเร่งด่วน', 'ทุจริต คอร์รัปชั่น', 'fact_finding_committee', 'กท 101/2569', '2026-11-24', '2026-11-26', 30, '2026-12-25'),
                    (13, 13, 1, 'ชุดเกินกำหนด', 'ทุจริต คอร์รัปชั่น', 'fact_finding_committee', 'กท 102/2569', '2026-11-20', '2026-11-21', 30, '2026-12-20'),
                    (14, 14, 1, 'ชุดยุติ', 'ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ', 'fact_checking_committee', 'กท 103/2569', '2026-11-30', '2026-12-01', 30, '2026-12-30'),
                    (15, 15, 1, 'ชุดส่งต่อ', 'ทุจริต คอร์รัปชั่น', 'fact_finding_committee', 'กท 104/2569', '2026-12-04', '2026-12-05', 30, '2027-01-03'),
                    (17, 17, 1, 'ชุดนอกสิทธิ์', 'ทุจริต คอร์รัปชั่น', 'fact_finding_committee', 'กท 999/2569', '2026-12-01', '2026-12-03', 30, '2027-01-02');

                INSERT INTO uat_investigation_team_suspects(team_id, suspect_id) VALUES (11, 11), (18, 12);
                INSERT INTO uat_investigation_team_extensions(id, team_id, extension_no, additional_days, new_due_date, reason)
                VALUES (11, 11, 1, 15, '2027-01-17', 'ขอขยายเวลา');
                INSERT INTO uat_investigation_team_results(id, team_id, report_outcome, directive_date, commander_decision)
                VALUES
                    (14, 14, 'ไม่มีมูล', '2026-12-10', 'ยุติเรื่อง'),
                    (15, 15, 'มีมูล', '2026-12-20', '');
                INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days)
                VALUES (55, 15, 'discipline_serious', 1, 120);
            ");

            $this->login('demo-owner');
            $page = $this->client->request('GET', '/investigations');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());

            // Read-only badge preserved in #inv-method-modal header.
            self::assertSame('อ่านอย่างเดียว', trim($page->filter('#inv-method-modal .pill.readonly')->text()));
            self::assertCount(1, $page->filter('#inv-method-modal .modal-dialog.modal-dialog-wide'));

            // 1. Active (>3 days, blue pill), 2 collapsible teams, summary tile = จำนวนสำนวนสืบสวน, no standalone suspects block.
            $panelBlue = $page->filter('[data-inv-method-panel="11"]');
            self::assertCount(3, $panelBlue->filter('.inv-modal-kpi-strip .inv-modal-kpi-card'));
            self::assertCount(0, $panelBlue->filter('[data-modal-kpi="suspects"]'));
            self::assertCount(0, $panelBlue->filter('[data-modal-section="suspects"]'));
            self::assertStringContainsString('จำนวนสำนวนสืบสวน', $panelBlue->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('2 ชุด', $panelBlue->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ดำเนินการสืบสวน · อยู่ระหว่างดำเนินการ', $panelBlue->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ใช้ไปแล้ว 21 วัน', $panelBlue->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('เหลือ 25 วัน', $panelBlue->filter('[data-modal-kpi="duration"] .pill-tone-blue')->text());
            self::assertStringContainsString('ครบกำหนด: 2027-01-17', $panelBlue->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('อยู่ระหว่างดำเนินการ', $panelBlue->filter('[data-modal-kpi="status"]')->text());

            // Multi-team accordion toolbar & default open/collapsed state (Team 1 expanded, Team 2 collapsed).
            self::assertCount(1, $panelBlue->filter('[data-toggle-all-teams]'));
            $accordionsBlue = $panelBlue->filter('details.inv-team-accordion');
            self::assertCount(2, $accordionsBlue);

            $teamBlue1 = $panelBlue->filter('details.inv-team-accordion[data-modal-team-id="11"]');
            $teamBlue2 = $panelBlue->filter('details.inv-team-accordion[data-modal-team-id="18"]');
            self::assertNotNull($teamBlue1->attr('open'));
            self::assertNull($teamBlue2->attr('open'));
            self::assertCount(1, $teamBlue1->filter('summary.inv-team-accordion-summary .inv-team-accordion-chevron'));
            self::assertCount(4, $teamBlue1->filter('dl.inv-team-meta-grid > .meta-item'));
            self::assertStringContainsString('ใช้ไปแล้ว 21 วัน', $teamBlue1->filter('[data-team-duration-breakdown]')->text());
            self::assertStringContainsString('เหลือ 25 วัน', $teamBlue1->filter('[data-team-duration-breakdown] .pill-tone-blue')->text());
            self::assertStringContainsString('ครบกำหนด: 2027-01-17', $teamBlue1->filter('[data-team-duration-breakdown]')->text());
            self::assertStringContainsString('ผู้ถูกกล่าวหาในขอบเขตชุดสืบสวนนี้', $teamBlue1->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('นางสาว จ.', $teamBlue1->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('ข้าราชการกรุงเทพมหานคร · ข้าราชการกรุงเทพมหานครสามัญ', $teamBlue1->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('หมายเหตุ จ.', $teamBlue1->filter('[data-team-suspects]')->text());
            self::assertStringNotContainsString('นาง ข. ลับ', $teamBlue1->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('นาง ข. ลับ', $teamBlue2->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('บุคลากรกรุงเทพมหานคร · ลูกจ้างชั่วคราว', $teamBlue2->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('หมายเหตุ ข.', $teamBlue2->filter('[data-team-suspects]')->text());

            // 2. Active (<=3 days, amber pill), unknown suspect fallback inside team card, no toggle-all for single team.
            $panelAmber = $page->filter('[data-inv-method-panel="12"]');
            self::assertCount(0, $panelAmber->filter('[data-toggle-all-teams]'));
            self::assertStringContainsString('เหลือ 2 วัน', $panelAmber->filter('[data-modal-kpi="duration"] .pill-tone-amber')->text());
            self::assertStringContainsString('ใช้ไปแล้ว 28 วัน', $panelAmber->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('เหลือ 2 วัน', $panelAmber->filter('[data-team-duration-breakdown] .pill-tone-amber')->text());
            self::assertStringContainsString('ยังไม่ทราบตัวผู้กระทำผิด', $panelAmber->filter('[data-team-suspects]')->text());

            // 3. Overdue (red pill).
            $panelRed = $page->filter('[data-inv-method-panel="13"]');
            self::assertStringContainsString('เกินกำหนด 3 วัน', $panelRed->filter('[data-modal-kpi="duration"] .pill-tone-red')->text());
            self::assertStringContainsString('ใช้ไปแล้ว 33 วัน', $panelRed->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('ครบกำหนด: 2026-12-20', $panelRed->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('เกินกำหนด 3 วัน', $panelRed->filter('[data-team-duration-breakdown] .pill-tone-red')->text());

            // 4. Closed (ยุติเรื่อง, green pill).
            $panelTerm = $page->filter('[data-inv-method-panel="14"]');
            self::assertStringContainsString('1 ชุด', $panelTerm->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ดำเนินการสืบสวน · ยุติเรื่อง', $panelTerm->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ยุติเรื่อง', $panelTerm->filter('[data-modal-kpi="status"]')->text());
            self::assertStringContainsString('ใช้เวลาทั้งหมด 10 วัน', $panelTerm->filter('[data-modal-kpi="duration"] .pill-tone-green')->text());
            self::assertStringContainsString('ยุติเรื่อง: 2026-12-10', $panelTerm->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('ใช้เวลาทั้งหมด 10 วัน', $panelTerm->filter('[data-team-duration-breakdown] .pill-tone-green')->text());

            // 5. Forwarded (ส่งสอบสวน, green pill) + fallback suspect display when team has no explicit team_suspects rows.
            $panelFwd = $page->filter('[data-inv-method-panel="15"]');
            self::assertStringContainsString('1 ชุด', $panelFwd->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ดำเนินการสืบสวน · ส่งสอบสวน', $panelFwd->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ส่งสอบสวน', $panelFwd->filter('[data-modal-kpi="status"]')->text());
            self::assertStringContainsString('ใช้เวลาทั้งหมด 16 วัน', $panelFwd->filter('[data-modal-kpi="duration"] .pill-tone-green')->text());
            self::assertStringContainsString('ส่งสอบสวน: 2026-12-20', $panelFwd->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('ใช้เวลาทั้งหมด 16 วัน', $panelFwd->filter('[data-team-duration-breakdown] .pill-tone-green')->text());
            self::assertStringContainsString('นาย ค. ลับ', $panelFwd->filter('[data-team-suspects]')->text());

            // 6. Skipped (งดสืบสวนตามระเบียบ).
            $panelSkip = $page->filter('[data-inv-method-panel="16"]');
            self::assertStringContainsString('0 ชุด', $panelSkip->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('ไม่ต้องดำเนินการสืบสวน · งดสืบสวน', $panelSkip->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('งดสืบสวน', $panelSkip->filter('[data-modal-kpi="status"]')->text());
            self::assertStringContainsString('-', $panelSkip->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('ป.ป.ช./ป.ป.ท. ชี้มูลความผิดแล้ว', $panelSkip->filter('[data-modal-kpi="duration"]')->text());
            self::assertStringContainsString('ป.ป.ช./ป.ป.ท. ชี้มูลความผิดแล้ว', $panelSkip->filter('[data-modal-section="skip"]')->text());

            // 7. RBAC enforcement: out-of-scope dossier #17 and its suspect must NOT leak into modal panels.
            self::assertCount(0, $page->filter('[data-inv-method-panel="17"]'));
            self::assertStringNotContainsString('ผู้ต้องหานอกสิทธิ์', $page->html());
            self::assertStringNotContainsString('ข้อมูลลับนอกสิทธิ์', $page->html());
        } finally {
            Clock::set($original);
        }
    }
}
