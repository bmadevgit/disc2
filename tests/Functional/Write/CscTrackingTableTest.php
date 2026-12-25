<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

final class CscTrackingTableTest extends WriteTestCase
{
    public function testDistinctCscTrackingAndPenaltiesStagesFiltersModalsAndRbac(): void
    {
        // Prepare 6 records owned by demo-owner ('2') spanning the entire linear CSC pipeline
        // plus 1 out-of-scope record owned by '99':
        // Case 31 (INQ-CSC-01): waiting_dispatch  -> Tracking: waiting_dispatch | Penalties: NOT shown yet
        // Case 32 (INQ-CSC-02): dispatched        -> Tracking: dispatched       | Penalties: NOT shown yet
        // Case 33 (INQ-CSC-03): received/agenda   -> Tracking: received         | Penalties: agenda (waiting_agenda)
        // Case 34 (INQ-CSC-04): pending_vote      -> Tracking: received         | Penalties: pending_vote (under review)
        // Case 35 (INQ-CSC-05): resolved          -> Tracking: received         | Penalties: resolved (has kk_resolution, no order yet)
        // Case 36 (INQ-CSC-06): finalized         -> Tracking: received         | Penalties: finalized (order + finished_date)
        // Case 37 (INQ-CSC-99): out-of-scope ('99') -> hidden from demo-owner, visible read-only to executive
        $this->db->exec("
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (31, 'UAT-31', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (32, 'UAT-32', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (33, 'UAT-33', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (34, 'UAT-34', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (35, 'UAT-35', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (36, 'UAT-36', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (37, 'UAT-OUT-37', 'หน่วยงานนอกขอบเขต', 'หน่วยงานนอกขอบเขต', '99');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
            VALUES
                (31, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (32, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (33, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (34, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (35, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (36, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'closed'),
                (37, 'หน่วยงานนอกขอบเขต', 'หน่วยงานนอกขอบเขต', 'ส่วนอื่น', 'กลุ่มงานอื่น', 'discipline');

            INSERT INTO uat_subjects(id, case_id, sequence_no, reference_code, title_th, first_name_th, last_name_th, active)
            VALUES
                (31, 31, 1, 'SUB-31', 'นาย', 'ลับหนึ่ง', 'ทดสอบ', 1),
                (32, 32, 1, 'SUB-32', 'นาง', 'ลับสอง', 'ทดสอบ', 1),
                (33, 33, 1, 'SUB-33', 'นาย', 'ลับสาม', 'ทดสอบ', 1),
                (34, 34, 1, 'SUB-34', 'นาง', 'ลับสี่', 'ทดสอบ', 1),
                (35, 35, 1, 'SUB-35', 'นาย', 'ลับห้า', 'ทดสอบ', 1),
                (36, 36, 1, 'SUB-36', 'นาง', 'ลับหก', 'ทดสอบ', 1),
                (37, 37, 1, 'SUB-37', 'นาย', 'นอกสิทธิ์', 'ทดสอบ', 1);

            INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days, team_definition)
            VALUES
                (31, 31, 'discipline_nonserious', 1, 60,  'INQ-CSC-01 · รอส่ง ก.ก.'),
                (32, 32, 'discipline_serious',    1, 120, 'INQ-CSC-02 · ส่งแล้วรอรับ'),
                (33, 33, 'discipline_serious',    1, 120, 'INQ-CSC-03 · รับแล้วรอบรรจุ'),
                (34, 34, 'discipline_serious',    1, 120, 'INQ-CSC-04 · รอมติ อ.ก.ก.'),
                (35, 35, 'discipline_serious',    1, 120, 'INQ-CSC-05 · มีมติแล้วรอคำสั่ง'),
                (36, 36, 'discipline_serious',    1, 120, 'INQ-CSC-06 · ออกคำสั่งเสร็จสิ้น'),
                (37, 37, 'discipline_serious',    1, 120, 'INQ-CSC-99 · นอกขอบเขต');

            INSERT INTO uat_track_subjects(track_id, subject_id)
            VALUES (31, 31), (32, 32), (33, 33), (34, 34), (35, 35), (36, 36), (37, 37);

            INSERT INTO uat_decisions(id, case_id, subject_id, route_type, track_id, proposal_letter_number, report_kk_date, kk_resolution_date, kk_resolution, commander_decision, order_number, order_date, finished_date)
            VALUES
                (31, 31, 31, 'nonserious', 31, '', '', '', '', '', '', '', ''),
                (32, 32, 32, 'serious',    32, 'กท 0401/100', '2026-12-05', '', '', '', '', '', ''),
                (33, 33, 33, 'serious',    33, 'กท 0401/110', '2026-12-06', '', '', '', '', '', ''),
                (34, 34, 34, 'serious',    34, 'กท 0401/120', '2026-12-07', '', '', '', '', '', ''),
                (35, 35, 35, 'serious',    35, 'กท 0401/130', '2026-12-08', '2026-12-15', 'ก.ก. มีมติเห็นชอบลงโทษปลดออก', '', '', '', ''),
                (36, 36, 36, 'serious',    36, 'กท 0401/140', '2026-12-09', '2026-12-16', 'ก.ก. มีมติเห็นชอบลงโทษไล่ออก', 'ไล่ออก', 'กท 0401/999', '2026-12-18', '2026-12-19'),
                (37, 37, 37, 'serious',    37, '',            '2026-12-10', '2026-12-17', 'มตินอกขอบเขต', 'ปลดออก', 'กท 9999/001', '2026-12-18', '2026-12-18');

            INSERT INTO uat_kk_reports(id, decision_id, sequence_no, report_date, letter_number, status, note, dispatch_letter_number, dispatch_date, delivery_channel, recorded_by_id, recorded_by_name)
            VALUES
                (33, 33, 1, '2026-12-08', 'รับ ก.ก. 201/2569', 'waiting_agenda', 'รับเรื่องเข้าระบบแล้ว', 'กท 0401/110', '2026-12-06', 'physical', '2', 'เจ้าของสำนวนสมมติ'),
                (34, 34, 1, '2026-12-09', 'รับ ก.ก. 202/2569', 'pending_vote',   'บรรจุวาระ อ.ก.ก. แล้ว', 'กท 0401/120', '2026-12-07', 'esaraban', '2', 'เจ้าของสำนวนสมมติ'),
                (35, 35, 1, '2026-12-10', 'รับ ก.ก. 203/2569', 'resolved',       'มีมติแล้ว',             'กท 0401/130', '2026-12-08', 'both',     '2', 'เจ้าของสำนวนสมมติ'),
                (36, 36, 1, '2026-12-11', 'รับ ก.ก. 204/2569', 'resolved',       '',                      '',            '',           '',         '',  '');

            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_definition, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
            VALUES
                (401, 'INV-CSC-33A', 'สืบสวนชุดที่ 1', 'การเงินและบัญชี', 'known', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (402, 'INV-CSC-33B', 'สืบสวนชุดที่ 2', 'การเงินและบัญชี', 'known', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (403, 'INV-CSC-34',  'สืบสวนกรณี 34',  'การเงินและบัญชี', 'known', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (404, 'INV-CSC-37',  'สืบสวนนอกสิทธิ์', 'การเงินและบัญชี', 'known', 'conduct', '99', 'เจ้าของนอกสิทธิ์');

            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id)
            VALUES (401, 33), (402, 33), (403, 34), (404, 37);
        ");

        $this->login('demo-owner');

        // =============================================================
        // PART 1: /csc/tracking (Agency -> CSC Dispatch, 4 cards)
        // =============================================================
        $tracking = $this->client->request('GET', '/csc/tracking');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // 4 mutually exclusive summary cards: total=6, waiting_dispatch=1, dispatched=1, received=4 (1+1+4=6).
        self::assertCount(4, $tracking->filter('.pipeline-kpi-grid [data-stat-card]'));
        self::assertSame('สำนวนวินัยทั้งหมด', trim($tracking->filter('[data-stat-card="total"] span')->text()));
        self::assertSame('6', $tracking->filter('[data-stat-card="total"] b')->text());
        self::assertSame('รอส่งสำนักงาน ก.ก.', trim($tracking->filter('[data-stat-card="waiting_dispatch"] span')->text()));
        self::assertSame('1', $tracking->filter('[data-stat-card="waiting_dispatch"] b')->text());
        self::assertSame('ส่งสำนักงาน ก.ก. แล้ว', trim($tracking->filter('[data-stat-card="dispatched"] span')->text()));
        self::assertSame('1', $tracking->filter('[data-stat-card="dispatched"] b')->text());
        self::assertSame('สำนักงาน ก.ก. รับหนังสือแล้ว', trim($tracking->filter('[data-stat-card="received"] span')->text()));
        self::assertSame('4', $tracking->filter('[data-stat-card="received"] b')->text());

        // Filter bar search input aligns with visible table columns; dropdowns & icon buttons remain intact.
        $searchInput = $tracking->filter('form.inq-filter-bar input[type="search"][name="q"]');
        self::assertCount(1, $searchInput);
        self::assertSame(
            'รหัสสำนวนสอบสวน รหัสเรื่อง รหัสสำนวนสืบสวน ประเภทสอบสวน หรือสถานะ',
            $searchInput->attr('placeholder')
        );
        self::assertStringNotContainsString('ผู้ถูกกล่าวหา', (string)$searchInput->attr('placeholder'));
        self::assertCount(1, $tracking->filter('form.inq-filter-bar select[name="status"]'));
        self::assertCount(1, $tracking->filter('form.inq-filter-bar select[name="date"]'));
        self::assertCount(1, $tracking->filter('form.inq-filter-bar input[name="date_from"]'));
        self::assertCount(1, $tracking->filter('form.inq-filter-bar input[name="date_to"]'));
        self::assertCount(1, $tracking->filter('form.inq-filter-bar button[type="submit"][aria-label="ค้นหา"] svg'));
        self::assertCount(1, $tracking->filter('form.inq-filter-bar a[href="/csc/tracking"][aria-label="ล้างตัวกรอง"] svg'));
        self::assertSame(
            ['รหัสสำนวนสอบสวน', 'ประเภทสอบสวน', 'สถานะ', 'จัดการ'],
            $tracking->filter('#csc-tracking-table thead th')->each(static fn ($th): string => trim($th->text()))
        );
        self::assertStringNotContainsString('อัปเดตสถานะ (แท็บ 4)', $tracking->filter('#csc-tracking-table')->text());
        self::assertStringNotContainsString('รอออกเลขหนังสือ', $tracking->filter('#csc-tracking-table')->text());
        self::assertCount(0, $tracking->filter('tr[data-case-id="37"]'));

        // Column 1: clickable inquiry dossier code (/inquiries/{id}?mode=view) + linked INV-... codes after case code.
        $inqLink33 = $tracking->filter('tr[data-case-id="33"] td:first-child a.csc-inquiry-code-link');
        self::assertCount(1, $inqLink33);
        self::assertSame('INQ-CSC-03', trim($inqLink33->text()));
        self::assertSame('/inquiries/33?mode=view', $inqLink33->attr('href'));

        $caseLinks33 = $tracking->filter('tr[data-case-id="33"] td:first-child .case-dossier-links a.dossier-code-link');
        self::assertSame(
            ['UAT-33', 'INV-CSC-33A', 'INV-CSC-33B'],
            $caseLinks33->each(static fn ($a): string => trim($a->text()))
        );
        self::assertSame('/investigations/401?mode=view', $caseLinks33->eq(1)->attr('href'));
        self::assertSame('/investigations/402?mode=view', $caseLinks33->eq(2)->attr('href'));
        self::assertSame('INV-CSC-33A,INV-CSC-33B', $tracking->filter('tr[data-case-id="33"]')->attr('data-investigation-codes'));
        self::assertStringContainsString('INV-CSC-33A', (string)$tracking->filter('tr[data-case-id="33"]')->attr('data-search-text'));
        self::assertStringContainsString('INV-CSC-33B', (string)$tracking->filter('tr[data-case-id="33"]')->attr('data-search-text'));

        // Search bar filters accurately across all visible column values (inquiry, case, INV, severity, status) and does not leak unshown subject names.
        self::assertSame(
            ['INQ-CSC-03'],
            $this->client->request('GET', '/csc/tracking?q=INV-CSC-33B')->filter('#csc-tracking-table tbody td b')->each(static fn ($b): string => trim($b->text()))
        );
        self::assertSame(
            ['INQ-CSC-04'],
            $this->client->request('GET', '/csc/tracking?q=UAT-34')->filter('#csc-tracking-table tbody td b')->each(static fn ($b): string => trim($b->text()))
        );
        self::assertSame(
            ['INQ-CSC-01'],
            $this->client->request('GET', '/csc/tracking?q=' . urlencode('วินัยอย่างไม่ร้ายแรง'))->filter('#csc-tracking-table tbody td b')->each(static fn ($b): string => trim($b->text()))
        );
        self::assertSame(
            ['INQ-CSC-02'],
            $this->client->request('GET', '/csc/tracking?q=' . urlencode('ส่งสำนักงาน ก.ก. แล้ว'))->filter('#csc-tracking-table tbody td b')->each(static fn ($b): string => trim($b->text()))
        );
        self::assertCount(
            0,
            $this->client->request('GET', '/csc/tracking?q=' . urlencode('ลับหนึ่ง'))->filter('#csc-tracking-table tbody tr[data-case-id]')
        );

        // Clicking inquiry code opens read-only inquiry view; out-of-scope inquiry stays 403 for owner.
        $inqView = $this->client->request('GET', '/inquiries/33?mode=view');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('อ่านอย่างเดียว', $inqView->text());
        $this->client->request('GET', '/inquiries/37?mode=view');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // Concise latest status badges in 'สถานะ' column match the 4 summary cards.
        self::assertSame('รอส่งสำนักงาน ก.ก.', trim($tracking->filter('tr[data-case-id="31"] td:nth-child(3) .pill')->text()));
        self::assertSame('ส่งสำนักงาน ก.ก. แล้ว', trim($tracking->filter('tr[data-case-id="32"] td:nth-child(3) .pill')->text()));
        self::assertSame('สำนักงาน ก.ก. รับหนังสือแล้ว', trim($tracking->filter('tr[data-case-id="33"] td:nth-child(3) .pill')->text()));

        // View (eye icon) button preserves accessible label & title 'ดูประวัติหนังสือรับ-ส่ง'.
        $viewBtn33 = $tracking->filter('tr[data-case-id="33"] button[data-open-csc-modal]');
        self::assertCount(1, $viewBtn33);
        self::assertSame('ดูประวัติหนังสือรับ-ส่ง', $viewBtn33->attr('aria-label'));
        self::assertSame('ดูประวัติหนังสือรับ-ส่ง', $viewBtn33->attr('title'));

        // History modal panel shows Timeline + Table with agency dispatch, CSC receipt, delivery channel, and note/recorder.
        $panel33Text = $tracking->filter('[data-csc-tracking-panel="33_33"]')->text();
        self::assertCount(1, $tracking->filter('[data-csc-tracking-panel="33_33"] ol.csc-history-timeline li[data-history-seq="1"]'));
        self::assertCount(1, $tracking->filter('[data-csc-tracking-panel="33_33"] table.csc-history-table tbody tr[data-history-row="1"]'));
        self::assertStringContainsString('กท 0401/110', $panel33Text);
        self::assertStringContainsString('2026-12-06', $panel33Text);
        self::assertStringContainsString('รับ ก.ก. 201/2569', $panel33Text);
        self::assertStringContainsString('2026-12-08', $panel33Text);
        self::assertStringContainsString('หนังสือและเอกสารตัวจริง', $panel33Text);
        self::assertStringContainsString('รับเรื่องเข้าระบบแล้ว', $panel33Text);
        self::assertStringContainsString('เจ้าของสำนวนสมมติ', $panel33Text);

        self::assertStringContainsString('ทางระบบอิเล็กทรอนิกส์ e-saraban bma', $tracking->filter('[data-csc-tracking-panel="34_34"]')->text());
        self::assertStringContainsString('ทั้งสองช่องทาง', $tracking->filter('[data-csc-tracking-panel="35_35"]')->text());
        // Empty delivery channel and empty note/recorder show '-' gracefully while falling back to uat_decisions dispatch fields.
        self::assertSame('-', trim($tracking->filter('[data-csc-tracking-panel="36_36"] table.csc-history-table tbody tr[data-history-row="1"] td:nth-child(4)')->text()));
        self::assertSame('-', trim($tracking->filter('[data-csc-tracking-panel="36_36"] table.csc-history-table tbody tr[data-history-row="1"] td:nth-child(5)')->text()));
        self::assertStringContainsString('กท 0401/140', $tracking->filter('[data-csc-tracking-panel="36_36"] table.csc-history-table')->text());

        // Clicking dispatch cards matches card totals 1-to-1.
        self::assertSame(
            ['INQ-CSC-01'],
            $this->client->request('GET', '/csc/tracking?status=waiting_dispatch')->filter('#csc-tracking-table tbody td b')->each(static fn ($b): string => trim($b->text()))
        );
        self::assertSame(
            ['INQ-CSC-02'],
            $this->client->request('GET', '/csc/tracking?status=dispatched')->filter('#csc-tracking-table tbody td b')->each(static fn ($b): string => trim($b->text()))
        );
        self::assertCount(
            4,
            $this->client->request('GET', '/csc/tracking?status=received')->filter('#csc-tracking-table tbody tr')
        );

        // =============================================================
        // PART 2: /csc/penalties (CSC Review -> Resolution -> Order, 4 cards)
        // =============================================================
        $penalties = $this->client->request('GET', '/csc/penalties');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // 4 mutually exclusive cards: agenda=1 (33), pending_vote=1 (34), resolved=1 (35), finalized=1 (36); Cases 31 & 32 NOT shown!
        self::assertCount(4, $penalties->filter('.pipeline-kpi-grid [data-stat-card]'));
        self::assertSame('รอบรรจุเข้า อ.ก.ก. วิสามัญฯ หรือ คกก.', trim($penalties->filter('[data-stat-card="agenda"] span')->text()));
        self::assertSame('1', $penalties->filter('[data-stat-card="agenda"] b')->text());
        self::assertSame('รอมติ อ.ก.ก. วิสามัญฯ หรือ คกก.', trim($penalties->filter('[data-stat-card="pending_vote"] span')->text()));
        self::assertSame('1', $penalties->filter('[data-stat-card="pending_vote"] b')->text());
        self::assertSame('มีมติ', trim($penalties->filter('[data-stat-card="resolved"] span')->text()));
        self::assertSame('1', $penalties->filter('[data-stat-card="resolved"] b')->text());
        self::assertSame('รายงานผลเรียบร้อย', trim($penalties->filter('[data-stat-card="finalized"] span')->text()));
        self::assertSame('1', $penalties->filter('[data-stat-card="finalized"] b')->text());
        self::assertSame('รายงานผลเรียบร้อย', trim($penalties->filter('select[name="stage"] option[value="finalized"]')->text()));
        self::assertCount(4, $penalties->filter('#csc-penalties-table tbody tr'));
        self::assertCount(0, $penalties->filter('tr[data-case-id="31"]'));
        self::assertCount(0, $penalties->filter('tr[data-case-id="32"]'));
        self::assertCount(0, $penalties->filter('tr[data-case-id="37"]'));

        // Exact 4 columns: รหัส, สถานะ, ผลการพิจารณา, จัดการ.
        self::assertSame(
            ['รหัส', 'สถานะ', 'ผลการพิจารณา', 'จัดการ'],
            $penalties->filter('#csc-penalties-table thead th')->each(static fn ($th): string => trim($th->text()))
        );

        // No disabled appeal button; text 'จัดการคำสั่ง' replaced with View (eye icon) modal button.
        self::assertStringNotContainsString('อุทธรณ์', $penalties->filter('#csc-penalties-table')->text());
        self::assertStringNotContainsString('จัดการคำสั่ง', $penalties->filter('#csc-penalties-table')->text());
        self::assertCount(4, $penalties->filter('#csc-penalties-table button.icon-action-btn[data-open-penalty-modal] svg'));
        $penViewBtn36 = $penalties->filter('tr[data-case-id="36"] button[data-open-penalty-modal]');
        self::assertSame('ดูรายละเอียดคำสั่งและผลการพิจารณา', $penViewBtn36->attr('aria-label'));
        self::assertSame('ดูรายละเอียดคำสั่งและผลการพิจารณา', $penViewBtn36->attr('title'));

        // Column 1 ('รหัส'): clickable inquiry dossier code + case code + multiple linked INV-... codes.
        $penInqLink33 = $penalties->filter('tr[data-case-id="33"] td:first-child a.csc-inquiry-code-link');
        self::assertCount(1, $penInqLink33);
        self::assertSame('INQ-CSC-03', trim($penInqLink33->text()));
        self::assertSame('/inquiries/33?mode=view', $penInqLink33->attr('href'));
        self::assertSame(
            ['UAT-33', 'INV-CSC-33A', 'INV-CSC-33B'],
            $penalties->filter('tr[data-case-id="33"] td:first-child .case-dossier-links a.dossier-code-link')->each(static fn ($a): string => trim($a->text()))
        );

        // Column 2 ('สถานะ') & Column 3 ('ผลการพิจารณา') consolidated content on Case 36 (finalized).
        $penStatus36 = $penalties->filter('tr[data-case-id="36"] td:nth-child(2)')->text();
        self::assertStringContainsString('รายงานผลเรียบร้อย', $penStatus36);
        self::assertStringContainsString('ก.ก. มีมติเห็นชอบลงโทษไล่ออก', $penStatus36);
        self::assertStringContainsString('2026-12-16', $penStatus36);

        $penOutcome36 = $penalties->filter('tr[data-case-id="36"] td:nth-child(3)')->text();
        self::assertSame('ไล่ออก', trim($penalties->filter('tr[data-case-id="36"] td:nth-child(3) .pill-tone-red')->text()));
        self::assertStringContainsString('กท 0401/999 / 2026-12-18', $penOutcome36);
        self::assertStringContainsString('รายงานผลเสร็จสิ้น', $penOutcome36);
        self::assertStringContainsString('2026-12-19', $penOutcome36);

        // Clicking each card filters table to the exact matching record while keeping card totals stable.
        foreach ([
            'agenda' => ['INQ-CSC-03'],
            'pending_vote' => ['INQ-CSC-04'],
            'resolved' => ['INQ-CSC-05'],
            'finalized' => ['INQ-CSC-06'],
        ] as $stage => $expectedCodes) {
            $filtered = $this->client->request('GET', '/csc/penalties?stage=' . $stage);
            self::assertSame($expectedCodes, $filtered->filter('#csc-penalties-table tbody td b')->each(static fn ($b): string => trim($b->text())));
            self::assertSame('true', $filtered->filter('[data-stat-card="' . $stage . '"]')->attr('aria-current'));
            self::assertSame('1', $filtered->filter('[data-stat-card="agenda"] b')->text());
        }

        // =============================================================
        // PART 3: Linear pipeline progression across both pages
        // Case 31: waiting_dispatch -> received (enters Penalties 'agenda') -> pending_vote -> resolved -> finalized
        // =============================================================
        // Step A: Record dispatch + CSC receipt + delivery channel on /csc/tracking/save -> moves Case 31 to 'received' on /csc/tracking & 'agenda' on /csc/penalties.
        $this->client->request('POST', '/csc/tracking/save', [
            'csrf' => $this->csrf,
            'case_id' => '31',
            'track_id' => '31',
            'subject_id' => '31',
            'proposal_letter_number' => 'กท 0401/310',
            'report_kk_date' => '2026-12-19',
            'csc_receipt_number' => 'รับ ก.ก. 310/2569',
            'csc_receipt_date' => '2026-12-20',
            'delivery_channel' => 'esaraban',
            'note' => 'สำนักงาน ก.ก. รับหนังสือแล้ว',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // Step A2: Append a second chronological entry on Case 31 with 'both' delivery channel.
        $this->client->request('POST', '/csc/tracking/save', [
            'csrf' => $this->csrf,
            'case_id' => '31',
            'track_id' => '31',
            'subject_id' => '31',
            'proposal_letter_number' => 'กท 0401/311',
            'report_kk_date' => '2026-12-21',
            'csc_receipt_number' => 'รับ ก.ก. 311/2569',
            'csc_receipt_date' => '2026-12-22',
            'delivery_channel' => 'both',
            'note' => 'ส่งเอกสารประกอบเพิ่มเติม',
            'entry_mode' => 'append',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $trackingAfter = $this->client->request('GET', '/csc/tracking');
        self::assertSame('0', $trackingAfter->filter('[data-stat-card="waiting_dispatch"] b')->text());
        self::assertSame('5', $trackingAfter->filter('[data-stat-card="received"] b')->text());
        self::assertCount(2, $trackingAfter->filter('[data-csc-tracking-panel="31_31"] ol.csc-history-timeline li[data-history-seq]'));
        self::assertCount(2, $trackingAfter->filter('[data-csc-tracking-panel="31_31"] table.csc-history-table tbody tr[data-history-row]'));
        self::assertStringContainsString('ทางระบบอิเล็กทรอนิกส์ e-saraban bma', $trackingAfter->filter('[data-csc-tracking-panel="31_31"]')->text());
        self::assertStringContainsString('ทั้งสองช่องทาง', $trackingAfter->filter('[data-csc-tracking-panel="31_31"]')->text());
        self::assertStringContainsString('เจ้าของสำนวนสมมติ', $trackingAfter->filter('[data-csc-tracking-panel="31_31"]')->text());

        // Invalid delivery_channel gets 422.
        $this->client->request('POST', '/csc/tracking/save', [
            'csrf' => $this->csrf,
            'case_id' => '31',
            'track_id' => '31',
            'subject_id' => '31',
            'delivery_channel' => 'pigeon',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        $penaltiesAfterReceipt = $this->client->request('GET', '/csc/penalties');
        self::assertSame('2', $penaltiesAfterReceipt->filter('[data-stat-card="agenda"] b')->text());
        self::assertCount(1, $penaltiesAfterReceipt->filter('tr[data-case-id="31"][data-penalty-stage="agenda"]'));

        // Step B: Schedule Case 31 into อ.ก.ก. review (pending_vote) via save_decision.
        $this->client->request('POST', '/save_case.php', [
            'csrf' => $this->csrf,
            'action' => 'save_decision',
            'case_id' => '31',
            'subject_id' => '31',
            'track_id' => '31',
            'csc_review_status' => 'pending_vote',
            'report_kk_date' => '2026-12-19',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $penaltiesPendingVote = $this->client->request('GET', '/csc/penalties');
        self::assertSame('1', $penaltiesPendingVote->filter('[data-stat-card="agenda"] b')->text());
        self::assertSame('2', $penaltiesPendingVote->filter('[data-stat-card="pending_vote"] b')->text());
        self::assertCount(1, $penaltiesPendingVote->filter('tr[data-case-id="31"][data-penalty-stage="pending_vote"]'));

        // Step C: Saving dispatch/receipt again on Case 35 preserves existing kk_resolution & resolution_date!
        $this->client->request('POST', '/csc/tracking/save', [
            'csrf' => $this->csrf,
            'case_id' => '35',
            'track_id' => '35',
            'subject_id' => '35',
            'proposal_letter_number' => 'กท 0401/130-REV',
            'report_kk_date' => '2026-12-08',
            'csc_receipt_number' => 'รับ ก.ก. 203/2569',
            'csc_receipt_date' => '2026-12-10',
            'note' => 'ปรับปรุงเลขหนังสือส่ง',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $dec35 = $this->rows('SELECT proposal_letter_number, kk_resolution, kk_resolution_date FROM uat_decisions WHERE id=35')[0];
        self::assertSame('กท 0401/130-REV', $dec35['proposal_letter_number']);
        self::assertSame('ก.ก. มีมติเห็นชอบลงโทษปลดออก', $dec35['kk_resolution']);
        self::assertSame('2026-12-15', $dec35['kk_resolution_date']);

        // Invalid CSRF gets 419.
        $this->client->request('POST', '/csc/tracking/save', [
            'csrf' => 'bad-token',
            'case_id' => '31',
            'track_id' => '31',
            'subject_id' => '31',
        ]);
        self::assertSame(419, $this->client->getResponse()->getStatusCode());

        // =============================================================
        // PART 4: Executive RBAC read-only checks on BOTH pages & modals
        // =============================================================
        $this->db->exec("UPDATE uat_access_assignments SET access_role='executive', active=1 WHERE bma_personal_id='3';
            DELETE FROM uat_user_roles WHERE bma_personal_id='3';
            INSERT INTO uat_user_roles(bma_personal_id, access_role) VALUES ('3', 'executive');");
        $this->login('demo-reader');

        $execTracking = $this->client->request('GET', '/csc/tracking');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('7', $execTracking->filter('[data-stat-card="total"] b')->text());
        self::assertCount(0, $execTracking->filter('form[data-csc-tracking-form]'));
        self::assertCount(0, $execTracking->filter('[data-csc-tracking-panel] form, [data-csc-tracking-panel] input, [data-csc-tracking-panel] select, [data-csc-tracking-panel] button'));
        self::assertStringContainsString('อ่านอย่างเดียว', $execTracking->filter('[data-csc-tracking-panel="36_36"] .pill.readonly')->text());
        self::assertStringContainsString('อ่านอย่างเดียว', $execTracking->filter('#csc-modal-access-badge')->text());
        self::assertSame('0', $execTracking->filter('tr[data-case-id="36"] button[data-open-csc-modal]')->attr('data-can-edit'));
        self::assertCount(1, $execTracking->filter('[data-csc-tracking-panel="36_36"] ol.csc-history-timeline'));
        self::assertCount(1, $execTracking->filter('[data-csc-tracking-panel="36_36"] table.csc-history-table'));
        // Case 37 (received via kk_resolution with empty proposal_letter_number & non-empty report_kk_date):
        // must show 'สำนักงาน ก.ก. รับหนังสือแล้ว' and never contradictory 'รอออกเลขหนังสือ (2026-12-10)'.
        self::assertSame('สำนักงาน ก.ก. รับหนังสือแล้ว', trim($execTracking->filter('tr[data-case-id="37"] td:nth-child(3) .pill')->text()));
        self::assertStringNotContainsString('รอออกเลขหนังสือ', $execTracking->filter('#csc-tracking-table')->text());
        self::assertCount(1, $execTracking->filter('[data-csc-tracking-panel="37_37"] ol.csc-history-timeline li[data-history-seq="1"]'));
        self::assertSame('INV-CSC-37', $execTracking->filter('tr[data-case-id="37"]')->attr('data-investigation-codes'));
        self::assertSame('/inquiries/37?mode=view', $execTracking->filter('tr[data-case-id="37"] td:first-child a.csc-inquiry-code-link')->attr('href'));

        // Executive can open clickable inquiry code link in read-only mode ('อ่านอย่างเดียว') with zero CSRF/write controls.
        $execInqView = $this->client->request('GET', '/inquiries/37?mode=view');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('1', $execInqView->filter('#inquiry-create-form')->attr('data-readonly'));
        self::assertStringContainsString('อ่านอย่างเดียว', $execInqView->filter('.pill.readonly')->text());
        self::assertCount(0, $execInqView->filter('input[name="csrf"]'));

        $execPenalties = $this->client->request('GET', '/csc/penalties');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('2', $execPenalties->filter('[data-stat-card="finalized"] b')->text());
        self::assertCount(6, $execPenalties->filter('#csc-penalties-table tbody tr'));
        self::assertSame(
            ['รหัส', 'สถานะ', 'ผลการพิจารณา', 'จัดการ'],
            $execPenalties->filter('#csc-penalties-table thead th')->each(static fn ($th): string => trim($th->text()))
        );
        self::assertSame('/inquiries/37?mode=view', $execPenalties->filter('tr[data-case-id="37"] td:first-child a.csc-inquiry-code-link')->attr('href'));
        self::assertSame(
            ['UAT-OUT-37', 'INV-CSC-37'],
            $execPenalties->filter('tr[data-case-id="37"] td:first-child .case-dossier-links a.dossier-code-link')->each(static fn ($a): string => trim($a->text()))
        );

        // Order modal JSON returns edit=false, full order/resolution details, and zero forms/inputs for executive.
        $this->client->request('GET', '/csc/penalties/36/order-modal', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $modalPayload = json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($modalPayload['ok']);
        self::assertFalse($modalPayload['edit']);
        $modalHtml = (string)$modalPayload['html'];
        self::assertStringNotContainsString('<form', $modalHtml);
        self::assertStringNotContainsString('<input', $modalHtml);
        self::assertStringNotContainsString('<select', $modalHtml);
        self::assertStringNotContainsString('<button', $modalHtml);
        self::assertStringContainsString('กท 0401/999', $modalHtml);
        self::assertStringContainsString('ก.ก. มีมติเห็นชอบลงโทษไล่ออก', $modalHtml);
        self::assertStringContainsString('ไล่ออก', $modalHtml);

        // Executive gets 403 on POST /csc/tracking/save.
        $this->client->request('POST', '/csc/tracking/save', [
            'csrf' => $this->csrf,
            'case_id' => '31',
            'track_id' => '31',
            'subject_id' => '31',
            'proposal_letter_number' => 'HACK-1',
        ], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }
}
