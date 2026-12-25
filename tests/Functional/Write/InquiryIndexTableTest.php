<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;

final class InquiryIndexTableTest extends WriteTestCase
{
    public function testThreeKpiCardsFiltersFiveColumnsDurationModalAndRbac(): void
    {
        $original = Clock::get();
        Clock::set(new MockClock('2026-12-23 10:00:00', 'Asia/Bangkok'));
        try {
            // Prepare 5 inquiries owned by demo-owner ('2') + 1 out-of-scope inquiry owned by '99':
            // Track 11: active non-serious, >3 days (blue), due 2027-01-20 (ext +15d -> 2027-02-04 => เหลือ 43 วัน), explicit code INQ-UAT-05, linked to INV-SRC-01, 2 committee sets
            // Track 12: active serious, <=3 days (amber), due 2026-12-25 => เหลือ 2 วัน
            // Track 13: active non-serious, overdue (red), due 2026-12-20 => เกินกำหนด 3 วัน
            // Track 14: completed serious (green), start 2026-11-01, finished 2026-12-10 => ใช้เวลาทั้งหมด 40 วัน, แล้วเสร็จ: 2026-12-10 -> LOCKED
            // Track 16: completed/forwarded non-serious to CSC (Menu 4 via report_kk_date + uat_kk_reports), start 2026-11-10, report_kk_date 2026-12-15 => ใช้เวลาทั้งหมด 36 วัน, ส่ง ก.ก.: 2026-12-15 -> LOCKED
            // Track 15: out-of-scope case owned by '99' -> must NOT appear for demo-owner
            $this->db->exec("
                INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
                VALUES
                    (11, 'UAT-11', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (12, 'UAT-12', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (13, 'UAT-13', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (14, 'UAT-14', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (16, 'UAT-16', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                    (15, 'UAT-OUT', 'หน่วยงานนอกขอบเขต', 'หน่วยงานนอกขอบเขต', '99');
                INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage, preliminary_allegation)
                VALUES
                    (11, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline', 'จัดซื้อจัดจ้างไม่โปร่งใส'),
                    (12, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline', 'ทุจริตต่อหน้าที่'),
                    (13, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline', 'ละทิ้งหน้าที่ราชการ'),
                    (14, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'closed', 'กระทำผิดวินัยร้ายแรง'),
                    (16, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline', 'ส่งรายงานสำนักงาน ก.ก. แล้ว'),
                    (15, 'หน่วยงานนอกขอบเขต', 'หน่วยงานนอกขอบเขต', 'ส่วนอื่น', 'กลุ่มงานอื่น', 'discipline', 'เรื่องนอกขอบเขต');

                INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_definition, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
                VALUES (11, 'INV-SRC-01', 'สำนวนสืบสวนต้นทาง', 'ทุจริต คอร์รัปชั่น', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ');
                INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES (11, 11);

                INSERT INTO uat_subjects(id, case_id, sequence_no, reference_code, title_th, first_name_th, last_name_th, active)
                VALUES
                    (11, 11, 1, 'SUB-011', 'นาย', 'สมชาย', 'ลับมาก', 1),
                    (14, 14, 1, 'SUB-014', 'นาง', 'สมหญิง', 'ปิดลับ', 1),
                    (16, 16, 1, 'SUB-016', 'นาย', 'ส่งกอกอ', 'ปิดลับ', 1),
                    (15, 15, 1, 'SUB-015', 'นาย', 'นอกสิทธิ์', 'ห้ามเห็น', 1);

                INSERT INTO uat_tracks(id, case_id, track_type, set_no, start_date, duration_days, due_date, team_definition)
                VALUES
                    (11, 11, 'discipline_nonserious', 1, '2026-12-01', 60, '2027-01-20', 'INQ-UAT-05 · คณะกรรมการสอบสวนชุดจัดซื้อ'),
                    (12, 12, 'discipline_serious', 1, '2026-08-28', 120, '2026-12-25', 'ชุดร้ายแรงเร่งด่วน'),
                    (13, 13, 'discipline_nonserious', 1, '2026-10-22', 60, '2026-12-20', ''),
                    (14, 14, 'discipline_serious', 1, '2026-11-01', 120, '2027-02-28', 'ชุดร้ายแรงแล้วเสร็จ'),
                    (16, 16, 'discipline_nonserious', 1, '2026-11-10', 60, '2027-01-08', 'ชุดส่ง ก.ก. แล้ว'),
                    (15, 15, 'discipline_serious', 1, '2026-11-01', 120, '2027-02-28', 'INQ-SECRET · นอกสิทธิ์');

                INSERT INTO uat_track_subjects(track_id, subject_id) VALUES (11, 11), (14, 14), (16, 16), (15, 15);
                INSERT INTO uat_committee_orders(id, track_id, event_type, order_date, order_number, detail)
                VALUES (11, 11, 'appoint', '2026-11-28', 'กท 456/2569', 'แต่งตั้งคณะกรรมการสอบสวน');
                INSERT INTO uat_committee_sets(id, track_id, set_code, order_date, order_number, active)
                VALUES
                    (11, 11, 'SET-1', '2026-11-28', 'กท 456/2569', 1),
                    (12, 11, 'SET-2', '2026-12-05', 'กท 499/2569', 1);
                INSERT INTO uat_committee_set_subjects(committee_set_id, subject_id) VALUES (11, 11);
                INSERT INTO uat_extensions(id, track_id, sequence_no, requested_days, reason, new_due_date)
                VALUES (11, 11, 1, 15, 'รอพยานเอกสาร', '2027-02-04');
                INSERT INTO uat_subject_findings(id, track_id, subject_id, finding, committee_opinion, offense_basis)
                VALUES
                    (11, 11, 11, 'guilty', 'เห็นควรลงโทษภาคทัณฑ์', 'ไม่ปฏิบัติตามระเบียบ'),
                    (14, 14, 14, 'guilty', 'เห็นควรไล่ออก', 'ทุจริตต่อหน้าที่'),
                    (16, 16, 16, 'guilty', 'เห็นควรตัดเงินเดือน', 'ฝ่าฝืนคำสั่ง');
                INSERT INTO uat_decisions(id, case_id, subject_id, route_type, track_id, commander_decision, order_number, order_date, finished_date, report_kk_date)
                VALUES
                    (14, 14, 14, 'serious', 14, 'ไล่ออก', 'กท 900/2569', '2026-12-08', '2026-12-10', ''),
                    (16, 16, 16, 'nonserious', 16, '', '', '', '', '2026-12-15');
                INSERT INTO uat_kk_reports(id, decision_id, sequence_no, report_date, note)
                VALUES (16, 16, 1, '2026-12-15', 'ส่งรายงานสำนักงาน ก.ก.');
            ");

            $this->login('demo-owner');
            $page = $this->client->request('GET', '/inquiries');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());

            // 1. Exactly 3 main KPI cards + mutually exclusive active & completed severity sub-badges; old 4th card removed.
            self::assertCount(3, $page->filter('.pipeline-kpi-grid.is-three [data-stat-card]'));
            self::assertStringNotContainsString('สำนวนสืบที่พร้อมตั้งสอบสวน', $page->text());
            self::assertSame('จำนวนสำนวนสอบสวนทั้งหมด', trim($page->filter('[data-stat-card="total"] span')->text()));
            self::assertSame('5', $page->filter('[data-stat-card="total"] b')->text());
            self::assertSame('จำนวนสำนวนที่อยู่ระหว่างการพิจารณา', trim($page->filter('[data-stat-card="in_progress"] > span')->text()));
            self::assertSame('3', $page->filter('[data-stat-card="in_progress"] b')->text());
            self::assertSame('วินัยอย่างไม่ร้ายแรง 2', trim($page->filter('[data-stat-sub="in_progress_nonserious"]')->text()));
            self::assertSame('วินัยอย่างร้ายแรง 1', trim($page->filter('[data-stat-sub="in_progress_serious"]')->text()));
            self::assertSame('จำนวนสำนวนแล้วเสร็จ', trim($page->filter('[data-stat-card="completed"] > span')->text()));
            self::assertSame('2', $page->filter('[data-stat-card="completed"] b')->text());
            self::assertSame('วินัยอย่างไม่ร้ายแรง 1', trim($page->filter('[data-stat-sub="completed_nonserious"]')->text()));
            self::assertSame('วินัยอย่างร้ายแรง 1', trim($page->filter('[data-stat-sub="completed_serious"]')->text()));

            // 2. Search & filter bar with icon buttons.
            $searchBtn = $page->filter('form.inq-filter-bar button[type="submit"]');
            self::assertCount(1, $searchBtn);
            self::assertSame('ค้นหา', $searchBtn->attr('aria-label'));
            self::assertSame('ค้นหา', $searchBtn->attr('title'));
            self::assertCount(1, $searchBtn->filter('svg'));
            $resetBtn = $page->filter('form.inq-filter-bar a[data-tooltip="ล้างตัวกรอง"]');
            self::assertCount(1, $resetBtn);
            self::assertSame('/inquiries', $resetBtn->attr('href'));
            self::assertCount(1, $resetBtn->filter('svg'));

            // 3. Table section title and exact 5 column headers.
            self::assertStringContainsString('ทะเบียนสำนวนสอบสวน', $page->filter('h2.section-title')->text());
            self::assertSame(
                ['รหัสสำนวนสอบสวน', 'ประเภทสำนวน', 'วิธีดำเนินการสอบสวน', 'ระยะเวลา', 'จัดการ'],
                $page->filter('#inq-dossiers-table thead th')->each(static fn ($th): string => trim($th->text()))
            );

            // 4. Row 11 (active blue >3d): INQ-UAT-05 + clickable UAT-11 chip, explicit View modal button in Col 3,
            //    Col 5 View eye link opens /inquiries/11/view (/inquiries/new in read-only mode), Edit+Delete visible for owner on active track.
            $row11 = $page->filter('#inq-dossiers-table tr[data-track-id="11"]');
            $cells11 = $row11->filter('td');
            self::assertSame('INQ-UAT-05', trim($cells11->eq(0)->filter('b')->text()));
            self::assertSame('UAT-11', trim($cells11->eq(0)->filter('a.dossier-code-link')->text()));
            self::assertSame('/case_intake?id=11&mode=view', $cells11->eq(0)->filter('a.dossier-code-link')->attr('href'));
            self::assertStringContainsString('สอบสวนวินัยอย่างไม่ร้ายแรง', $cells11->eq(1)->text());
            self::assertStringContainsString('จากสืบสวน INV-SRC-01', $cells11->eq(1)->text());
            $methodModalBtn11 = $cells11->eq(2)->filter('button[data-open-inquiry-modal="11"]');
            self::assertCount(1, $methodModalBtn11);
            self::assertSame('ดูรายละเอียดวิธีดำเนินการสอบสวน', $methodModalBtn11->attr('title'));
            self::assertSame('ดูรายละเอียดวิธีดำเนินการสอบสวนของ INQ-UAT-05', $methodModalBtn11->attr('aria-label'));
            self::assertStringNotContainsString('เห็นควรลงโทษภาคทัณฑ์', $cells11->eq(2)->text());
            self::assertStringContainsString('เหลือ 43 วัน', $cells11->eq(3)->filter('.pill-tone-blue')->text());
            self::assertStringContainsString('ครบกำหนด: 2027-02-04', $cells11->eq(3)->text());
            $viewLink11 = $cells11->eq(4)->filter('a[data-tooltip="ดูรายละเอียด"]');
            self::assertCount(1, $viewLink11);
            self::assertSame('/inquiries/11?mode=view', $viewLink11->attr('href'));
            self::assertSame('ดูรายละเอียด', $viewLink11->attr('title'));
            self::assertCount(1, $cells11->eq(4)->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(1, $cells11->eq(4)->filter('form[data-inquiry-delete-form] button[data-tooltip="ลบ"]'));

            // Redesigned modal panel 11 mirrors /investigations: 3 KPI cards, 2 collapsible committee blocks (1st open, 2nd collapsed), toggle-all, read-only badge, masked PII.
            self::assertSame('อ่านอย่างเดียว', trim($page->filter('#inq-method-modal .pill.readonly')->text()));
            $panel11 = $page->filter('[data-inq-method-panel="11"]');
            self::assertCount(3, $panel11->filter('.inv-modal-kpi-strip .inv-modal-kpi-card'));
            self::assertStringContainsString('2 ชุด', $panel11->filter('[data-modal-kpi="teams"]')->text());
            self::assertStringContainsString('เหลือ 43 วัน', $panel11->filter('[data-modal-kpi="duration"] .pill-tone-blue')->text());
            self::assertStringContainsString('ใช้ไปแล้ว 23 วัน', $panel11->filter('[data-modal-kpi="duration"]')->text());
            self::assertCount(1, $panel11->filter('[data-toggle-all-committees]'));
            $blocks11 = $panel11->filter('details.inv-team-accordion');
            self::assertCount(2, $blocks11);
            self::assertNotNull($blocks11->eq(0)->attr('open'));
            self::assertNull($blocks11->eq(1)->attr('open'));
            self::assertCount(1, $blocks11->eq(0)->filter('summary.inv-team-accordion-summary .inv-team-accordion-chevron'));
            self::assertCount(4, $blocks11->eq(0)->filter('dl.inv-team-meta-grid > .meta-item'));
            self::assertStringContainsString('กท 456/2569', $blocks11->eq(0)->text());
            self::assertStringContainsString('รอพยานเอกสาร', $blocks11->eq(0)->text());
            self::assertStringContainsString('SUB-011', $blocks11->eq(0)->filter('[data-team-suspects]')->text());
            self::assertStringContainsString('เห็นควรลงโทษภาคทัณฑ์', $blocks11->eq(0)->filter('[data-team-suspects]')->text());
            self::assertStringNotContainsString('สมชาย', $panel11->text());

            // 5. Row 12 (active serious <=3d amber): เหลือ 2 วัน (amber).
            $row12 = $page->filter('#inq-dossiers-table tr[data-track-id="12"]');
            self::assertSame('INQ-UAT-12', trim($row12->filter('td')->eq(0)->filter('b')->text()));
            self::assertStringContainsString('สอบสวนวินัยอย่างร้ายแรง', $row12->filter('td')->eq(1)->text());
            self::assertStringContainsString('เหลือ 2 วัน', $row12->filter('td')->eq(3)->filter('.pill-tone-amber')->text());
            self::assertStringContainsString('ครบกำหนด: 2026-12-25', $row12->filter('td')->eq(3)->text());

            // 6. Row 13 (active overdue red): เกินกำหนด 3 วัน (red).
            $row13 = $page->filter('#inq-dossiers-table tr[data-track-id="13"]');
            self::assertStringContainsString('เกินกำหนด 3 วัน', $row13->filter('td')->eq(3)->filter('.pill-tone-red')->text());
            self::assertStringContainsString('ครบกำหนด: 2026-12-20', $row13->filter('td')->eq(3)->text());

            // 7. Row 14 (completed serious green) & Row 16 (forwarded to CSC Menu 4 green): LOCKED (View link + Col 3 modal button ONLY, no Edit/Delete).
            $row14 = $page->filter('#inq-dossiers-table tr[data-track-id="14"]');
            self::assertStringContainsString('ใช้เวลาทั้งหมด 40 วัน', $row14->filter('td')->eq(3)->filter('.pill-tone-green')->text());
            self::assertStringContainsString('แล้วเสร็จ: 2026-12-10', $row14->filter('td')->eq(3)->text());
            self::assertCount(1, $row14->filter('button[data-open-inquiry-modal="14"]'));
            self::assertCount(1, $row14->filter('a[data-tooltip="ดูรายละเอียด"]'));
            self::assertCount(0, $row14->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $row14->filter('form[data-inquiry-delete-form]'));

            $row16 = $page->filter('#inq-dossiers-table tr[data-track-id="16"]');
            self::assertStringContainsString('ใช้เวลาทั้งหมด 36 วัน', $row16->filter('td')->eq(3)->filter('.pill-tone-green')->text());
            self::assertStringContainsString('ส่ง ก.ก.: 2026-12-15', $row16->filter('td')->eq(3)->text());
            self::assertCount(1, $row16->filter('button[data-open-inquiry-modal="16"]'));
            self::assertCount(1, $row16->filter('a[data-tooltip="ดูรายละเอียด"]'));
            self::assertCount(0, $row16->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $row16->filter('form[data-inquiry-delete-form]'));

            // 8. Out-of-scope track 15 does not leak.
            self::assertCount(0, $page->filter('tr[data-track-id="15"]'));
            self::assertCount(0, $page->filter('[data-inq-method-panel="15"]'));
            self::assertStringNotContainsString('INQ-SECRET', $page->html());

            // 9. Clicking KPI cards & applying search/severity/date filters keeps KPI totals stable while filtering rows.
            $completedFilter = $this->client->request('GET', '/inquiries?status=completed');
            self::assertSame(['INQ-UAT-16', 'INQ-UAT-14'], $completedFilter->filter('#inq-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));
            self::assertSame('5', $completedFilter->filter('[data-stat-card="total"] b')->text());
            self::assertSame('true', $completedFilter->filter('[data-stat-card="completed"]')->attr('aria-current'));

            $inProgSerious = $this->client->request('GET', '/inquiries?status=in_progress&severity=serious');
            self::assertSame(['INQ-UAT-12'], $inProgSerious->filter('#inq-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));

            $searchByOrder = $this->client->request('GET', '/inquiries?q=456/2569');
            self::assertSame(['INQ-UAT-05'], $searchByOrder->filter('#inq-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));

            $dateFilter = $this->client->request('GET', '/inquiries?date=completed&date_from=2026-12-01&date_to=2026-12-12');
            self::assertSame(['INQ-UAT-14'], $dateFilter->filter('#inq-dossiers-table tbody td b')->each(static fn ($b): string => trim($b->text())));

            // 10. Col 5 View link (/inquiries/11?mode=view) & alias (/inquiries/new?id=11&mode=view) render read-only view; /inquiries/11/view redirects safely.
            $this->client->request('GET', '/inquiries/11/view');
            self::assertSame(302, $this->client->getResponse()->getStatusCode());
            self::assertSame('/inquiries/11?mode=view', $this->client->getResponse()->headers->get('Location'));

            foreach (['/inquiries/11?mode=view', '/inquiries/new?id=11&mode=view'] as $viewUrl) {
                $viewPage = $this->client->request('GET', $viewUrl);
                self::assertSame(200, $this->client->getResponse()->getStatusCode());
                self::assertCount(1, $viewPage->filter('[data-inquiry-readonly-header]'));
                self::assertSame('view', $viewPage->filter('#inquiry-create-form')->attr('data-mode'));
                self::assertSame('1', $viewPage->filter('#inquiry-create-form')->attr('data-readonly'));
                self::assertGreaterThan(0, $viewPage->filter('.pill.readonly')->count());
                self::assertStringContainsString('อ่านอย่างเดียว', $viewPage->filter('.pill.readonly')->first()->text());
                self::assertCount(0, $viewPage->filter('#add-inquiry-team-btn'));
                self::assertCount(0, $viewPage->filter('[data-remove-inq-team]'));
                self::assertCount(0, $viewPage->filter('#inq-submit-btn'));
                self::assertCount(0, $viewPage->filter('#inquiry-create-form button[type="submit"]'));
                self::assertCount(2, $viewPage->filter('#inquiry-teams-list [data-inquiry-team]'));
                self::assertSame('กท 456/2569', $viewPage->filter('#inquiry-teams-list [data-inq-order-no]')->eq(0)->attr('value'));
                self::assertSame('กท 499/2569', $viewPage->filter('#inquiry-teams-list [data-inq-order-no]')->eq(1)->attr('value'));
                self::assertNotNull($viewPage->filter('#inquiry-teams-list [data-inq-order-no]')->eq(0)->attr('disabled'));
                self::assertNotNull($viewPage->filter('#agency-order-type')->attr('disabled'));
                self::assertNotNull($viewPage->filter('#milestone-sw2')->attr('disabled'));
                // Linked case, investigation dossier, committee orders, extensions, and masked suspects/results are readable.
                self::assertCount(1, $viewPage->filter('a[href="/case_intake?id=11&mode=view"]'));
                self::assertCount(1, $viewPage->filter('a[href="/investigations/11?mode=view"]'));
                self::assertStringContainsString('กท 456/2569', $viewPage->filter('[data-readonly-orders]')->text());
                self::assertStringContainsString('รอพยานเอกสาร', $viewPage->filter('[data-readonly-extensions]')->text());
                self::assertStringContainsString('SUB-011', $viewPage->filter('[data-readonly-suspects]')->text());
                self::assertStringContainsString('เห็นควรลงโทษภาคทัณฑ์', $viewPage->filter('[data-readonly-suspects]')->text());
                self::assertStringNotContainsString('สมชาย', $viewPage->text());
            }

            // Completed inquiry #14 populates Section 3 agency order fields in read-only view.
            $viewDone = $this->client->request('GET', '/inquiries/14?mode=view');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame('กท 900/2569', $viewDone->filter('#agency-order-number')->attr('value'));
            self::assertNotNull($viewDone->filter('#agency-order-number')->attr('disabled'));

            // Out-of-scope inquiry #15 & missing ID #99999 are blocked with 403 for non-executive.
            $this->client->request('GET', '/inquiries/15?mode=view');
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
            $this->client->request('GET', '/inquiries/new?id=15&mode=view');
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
            $this->client->request('GET', '/inquiries/99999?mode=view');
            self::assertSame(403, $this->client->getResponse()->getStatusCode());

            // Edit link still opens editable track form for owner on active track #11.
            $editTrack = $this->client->request('GET', (string)$cells11->eq(4)->filter('a[data-tooltip="แก้ไข"]')->attr('href'));
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertGreaterThan(0, $editTrack->filter('form[method="post"]')->count());

            // 11. Executive read-only viewer sees all 6 tracks, accurate mutually exclusive stats, modal, read-only /inquiries/{id}?mode=view, clean 404 on missing ID, and ZERO Edit/Delete buttons.
            $this->db->exec("UPDATE uat_access_assignments SET access_role='executive', active=1 WHERE bma_personal_id='3';
                DELETE FROM uat_user_roles WHERE bma_personal_id='3';
                INSERT INTO uat_user_roles(bma_personal_id, access_role) VALUES ('3', 'executive');");
            $this->login('demo-reader');
            $execPage = $this->client->request('GET', '/inquiries');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame('6', $execPage->filter('[data-stat-card="total"] b')->text());
            self::assertSame('4', $execPage->filter('[data-stat-card="in_progress"] b')->text());
            self::assertSame('วินัยอย่างไม่ร้ายแรง 2', trim($execPage->filter('[data-stat-sub="in_progress_nonserious"]')->text()));
            self::assertSame('วินัยอย่างร้ายแรง 2', trim($execPage->filter('[data-stat-sub="in_progress_serious"]')->text()));
            self::assertSame('2', $execPage->filter('[data-stat-card="completed"] b')->text());
            self::assertSame('วินัยอย่างไม่ร้ายแรง 1', trim($execPage->filter('[data-stat-sub="completed_nonserious"]')->text()));
            self::assertSame('วินัยอย่างร้ายแรง 1', trim($execPage->filter('[data-stat-sub="completed_serious"]')->text()));
            self::assertCount(6, $execPage->filter('#inq-dossiers-table tbody tr'));
            self::assertCount(6, $execPage->filter('#inq-dossiers-table button[data-open-inquiry-modal]'));
            self::assertCount(6, $execPage->filter('#inq-dossiers-table a[data-tooltip="ดูรายละเอียด"]'));
            self::assertCount(0, $execPage->filter('#inq-dossiers-table a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $execPage->filter('#inq-dossiers-table form[data-inquiry-delete-form]'));

            $execView = $this->client->request('GET', '/inquiries/15?mode=view');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame('1', $execView->filter('#inquiry-create-form')->attr('data-readonly'));
            self::assertCount(0, $execView->filter('#inq-submit-btn'));

            $this->client->request('GET', '/inquiries/99999?mode=view');
            self::assertSame(404, $this->client->getResponse()->getStatusCode());
        } finally {
            Clock::set($original);
        }
    }

    public function testDeleteInquiryTrackEnforcesCsrfOwnershipAndCompletionGuard(): void
    {
        $this->db->exec("
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (21, 'UAT-DEL-OPEN', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (22, 'UAT-DEL-DONE', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (23, 'UAT-DEL-CSC',  'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
            VALUES
                (21, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (22, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'closed'),
                (23, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline');
            INSERT INTO uat_subjects(id, case_id, sequence_no, reference_code, active)
            VALUES (22, 22, 1, 'SUB-22', 1), (23, 23, 1, 'SUB-23', 1);
            INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days)
            VALUES
                (21, 21, 'discipline_nonserious', 1, 60),
                (22, 22, 'discipline_serious', 1, 120),
                (23, 23, 'discipline_nonserious', 1, 60);
            INSERT INTO uat_track_subjects(track_id, subject_id) VALUES (22, 22), (23, 23);
            INSERT INTO uat_decisions(id, case_id, subject_id, route_type, track_id, commander_decision, finished_date, report_kk_date)
            VALUES
                (22, 22, 22, 'serious', 22, 'ภาคทัณฑ์', '2026-12-10', ''),
                (23, 23, 23, 'nonserious', 23, '', '', '2026-12-18');
            INSERT INTO uat_kk_reports(id, decision_id, sequence_no, report_date, note)
            VALUES (23, 23, 1, '2026-12-18', 'ส่งสำนักงาน ก.ก.');
        ");

        // Non-owner (group_head / admin) gets 403 Forbidden.
        foreach (['demo-reader', 'demo-admin'] as $other) {
            $this->login($other);
            $this->post([], 403, '/inquiries/21/delete');
            $this->client->request('POST', '/inquiries/21/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
            self::assertFalse(json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['ok']);
        }

        // Invalid CSRF gets 419.
        $this->login('demo-owner');
        $this->client->request('POST', '/inquiries/21/delete', ['csrf' => 'bad-token']);
        self::assertSame(419, $this->client->getResponse()->getStatusCode());

        // Owner trying to delete completed (#22) or CSC-forwarded (#23) track gets 409 Conflict.
        foreach ([22, 23] as $lockedId) {
            $this->post([], 409, '/inquiries/'.$lockedId.'/delete');
            $this->client->request('POST', '/inquiries/'.$lockedId.'/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(409, $this->client->getResponse()->getStatusCode());
            self::assertFalse(json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['ok']);
        }

        // Owner CAN delete eligible active track #21; track deleted, case stage reverts, audit recorded.
        $this->client->request('POST', '/inquiries/21/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertTrue(json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['ok']);

        self::assertSame([], $this->rows('SELECT id FROM uat_tracks WHERE id=21'));
        self::assertSame('case_info', $this->rows('SELECT stage FROM uat_case_meta WHERE case_id=21')[0]['stage']);
        self::assertCount(1, $this->rows("SELECT id FROM uat_audit_log WHERE action='delete_inquiry_track'"));
    }
}
