<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

final class CaseIndexActionsTest extends WriteTestCase
{
    public function testKpiStatsCardsFilterButtonsAndConditionalActionsRespectRbac(): void
    {
        // Case 1 (from init fixture): owned by demo-owner ('2'), unlinked => waiting.
        // Add Case 2 (owned by demo-owner, linked via uat_investigation_dossier_cases => linked).
        // Add Case 3 (owned by demo-owner, linked via uat_tracks & stage='closed' => closed ONLY, excluded from linked).
        // Add Case 4 (owned by demo-admin '1', outside demo-owner & demo-reader scope => hidden from them).
        $this->db->exec("
            UPDATE uat_case_meta SET unit_level1='สำนักงานตัวอย่าง', unit_level2='ส่วนตัวอย่าง', unit_level3='กลุ่มงานวินัยตัวอย่าง', stage='case_info' WHERE case_id=1;
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (2, 'CASE-LINKED', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (3, 'CASE-CLOSED', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (4, 'CASE-ADMIN-ONLY', 'หน่วยงานอื่น', 'หน่วยงานอื่น', '1');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage, preliminary_allegation)
            VALUES
                (2, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding', 'เรื่องเข้าสำนวนสืบสวนแล้ว'),
                (3, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'closed', 'เรื่องปิดแล้ว'),
                (4, 'หน่วยงานอื่น', 'หน่วยงานอื่น', '', '', 'case_info', 'เรื่องของผู้ดูแลระบบ');
            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
            VALUES (1, 'INV-2569-001', 'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ');
            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES (1, 2);
            INSERT INTO uat_tracks(id, case_id, track_type, duration_days) VALUES (10, 3, 'fact', 30);
        ");

        // 1. Owner (case_owner) sees only their 3 cases, accurate KPI stats, filter icon buttons, and edit/delete ONLY on Case 1.
        $this->login('demo-owner');
        $index = $this->client->request('GET', '/index.php');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        self::assertSame('3', $index->filter('[data-stat-card="total"] b')->text());
        self::assertSame('1', $index->filter('[data-stat-card="waiting"] b')->text());
        self::assertSame('1', $index->filter('[data-stat-card="linked"] b')->text());
        self::assertSame('1', $index->filter('[data-stat-card="closed"] b')->text());

        // Filter bar uses icon buttons with accessible labels & tooltips.
        $searchBtn = $index->filter('form.case-filter-bar button[type="submit"]');
        self::assertCount(1, $searchBtn);
        self::assertSame('ค้นหา', $searchBtn->attr('aria-label'));
        self::assertSame('ค้นหา', $searchBtn->attr('title'));
        self::assertSame('ค้นหา', $searchBtn->attr('data-tooltip'));
        self::assertCount(1, $searchBtn->filter('svg'));

        $resetBtn = $index->filter('form.case-filter-bar a[data-tooltip="ล้างตัวกรอง"]');
        self::assertCount(1, $resetBtn);
        self::assertSame('ล้างตัวกรอง', $resetBtn->attr('aria-label'));
        self::assertSame('ล้างตัวกรอง', $resetBtn->attr('title'));
        self::assertSame('/index.php', $resetBtn->attr('href'));
        self::assertCount(1, $resetBtn->filter('svg'));

        // Row 1 (waiting + owner): view, edit, and delete are rendered.
        $row1 = $index->filter('tr[data-case-id="1"]');
        self::assertCount(1, $row1->filter('a[data-tooltip="ดูรายละเอียด"]'));
        self::assertStringContainsString('mode=view', (string)$row1->filter('a[data-tooltip="ดูรายละเอียด"]')->attr('href'));
        self::assertCount(1, $row1->filter('a[data-tooltip="แก้ไข"]'));
        self::assertCount(1, $row1->filter('form[data-case-delete-form] button[data-tooltip="ลบ"]'));

        // Row 2 (linked to dossier) & Row 3 (closed/track): ONLY view icon is rendered.
        foreach (['2', '3'] as $lockedId) {
            $row = $index->filter('tr[data-case-id="'.$lockedId.'"]');
            self::assertCount(1, $row->filter('a[data-tooltip="ดูรายละเอียด"]'));
            self::assertCount(0, $row->filter('a[data-tooltip="แก้ไข"]'));
            self::assertCount(0, $row->filter('form[data-case-delete-form]'));
        }

        // Clicking stat cards filters table while keeping KPI totals intact.
        $waitingPage = $this->client->request('GET', '/index.php?dossier_status=waiting');
        self::assertSame(['DEMO-001'], $waitingPage->filter('td b')->each(fn ($c) => $c->text()));
        self::assertSame('3', $waitingPage->filter('[data-stat-card="total"] b')->text());

        $linkedPage = $this->client->request('GET', '/index.php?dossier_status=linked');
        self::assertSame(['CASE-LINKED'], $linkedPage->filter('td b')->each(fn ($c) => $c->text()));

        $closedPage = $this->client->request('GET', '/index.php?dossier_status=closed');
        self::assertSame(['CASE-CLOSED'], $closedPage->filter('td b')->each(fn ($c) => $c->text()));

        // /case_intake respects view mode and blocks edit mode for linked cases.
        $viewOnly = $this->client->request('GET', '/case_intake?id=1&mode=view');
        self::assertTrue($viewOnly->filter('#case-title-input')->getNode(0)->hasAttribute('disabled'));
        $editable = $this->client->request('GET', '/case_intake?id=1');
        self::assertFalse($editable->filter('#case-title-input')->getNode(0)->hasAttribute('disabled'));
        $linkedIntake = $this->client->request('GET', '/case_intake?id=2');
        self::assertTrue($linkedIntake->filter('#case-title-input')->getNode(0)->hasAttribute('disabled'));

        // 2. Read-only viewer (group_head in same unit) sees same 3 cases & KPI counts, but ZERO edit/delete actions.
        $this->login('demo-reader');
        $readerIndex = $this->client->request('GET', '/index.php');
        self::assertSame('3', $readerIndex->filter('[data-stat-card="total"] b')->text());
        self::assertSame('1', $readerIndex->filter('[data-stat-card="waiting"] b')->text());
        self::assertSame('1', $readerIndex->filter('[data-stat-card="linked"] b')->text());
        self::assertSame('1', $readerIndex->filter('[data-stat-card="closed"] b')->text());
        self::assertCount(3, $readerIndex->filter('a[data-tooltip="ดูรายละเอียด"]'));
        self::assertCount(0, $readerIndex->filter('a[data-tooltip="แก้ไข"]'));
        self::assertCount(0, $readerIndex->filter('form[data-case-delete-form]'));
        self::assertCount(0, $readerIndex->filter('form[method="post"]'));
    }

    public function testDeleteCaseEnforcesCsrfOwnershipAndDossierLock(): void
    {
        $this->db->exec("
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (2, 'CASE-IN-DOSSIER', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (3, 'CASE-IN-TRACK', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
            VALUES
                (2, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (3, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline');
            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
            VALUES (1, 'INV-2569-002', 'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ');
            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES (1, 2);
            INSERT INTO uat_tracks(id, case_id, track_type, duration_days) VALUES (11, 3, 'discipline_nonserious', 60);
        ");

        // Non-owner (group_head & admin) gets 403 Forbidden (both HTML & JSON) when trying to delete Case 1.
        $before = $this->state();
        foreach (['demo-reader', 'demo-admin'] as $other) {
            $this->login($other);
            $this->post([], 403, '/cases/1/delete');
            $this->client->request('POST', '/cases/1/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
            self::assertFalse(json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['ok']);
            $this->post(['action' => 'delete_case', 'case_id' => '1'], 403, '/save_case.php');
        }
        self::assertSame($before, $this->state());

        // Owner with invalid CSRF gets 419.
        $this->login('demo-owner');
        $this->client->request('POST', '/cases/1/delete', ['csrf' => 'invalid-token']);
        self::assertSame(419, $this->client->getResponse()->getStatusCode());
        self::assertSame($before, $this->state());

        // Owner trying to delete Case 2 (linked to dossier) or Case 3 (linked to track) gets 409 Conflict.
        foreach ([2, 3] as $linkedId) {
            $this->post([], 409, '/cases/'.$linkedId.'/delete');
            $this->client->request('POST', '/cases/'.$linkedId.'/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
            self::assertSame(409, $this->client->getResponse()->getStatusCode());
            $json = json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertFalse($json['ok']);
            self::assertStringContainsString('จัดเข้าสำนวนแล้ว', $json['message']);
        }
        self::assertSame($before, $this->state());

        // Owner CAN delete unlinked Case 1 via JSON endpoint; case + children are removed and audit logged.
        $this->client->request('POST', '/cases/1/delete', ['csrf' => $this->csrf], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $deletedJson = json_decode((string)$this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($deletedJson['ok']);

        self::assertSame([], $this->rows('SELECT id FROM cases WHERE id=1'));
        self::assertSame([], $this->rows('SELECT case_id FROM uat_case_meta WHERE case_id=1'));
        self::assertSame([], $this->rows('SELECT id FROM uat_subjects WHERE case_id=1'));
        $audit = $this->rows("SELECT action, detail FROM uat_audit_log WHERE action='delete_case'");
        self::assertCount(1, $audit);
        self::assertStringContainsString('DEMO-001', (string)$audit[0]['detail']);

        // Stats cards refresh accurately after deletion.
        $after = $this->client->request('GET', '/index.php');
        self::assertSame('2', $after->filter('[data-stat-card="total"] b')->text());
        self::assertSame('0', $after->filter('[data-stat-card="waiting"] b')->text());
        self::assertSame('2', $after->filter('[data-stat-card="linked"] b')->text());
        self::assertSame('0', $after->filter('[data-stat-card="closed"] b')->text());
    }

    public function testDossierCodeLinksInCaseCodeColumnAndExecutiveReadOnlySafety(): void
    {
        // Case 1: unlinked (owned by demo-owner '2') -> must render nothing below case code.
        // Case 2: linked to TWO investigation dossiers (INV-2569-001, INV-2569-002) AND ONE inquiry track (INQ-2569-001).
        $this->db->exec("
            UPDATE uat_case_meta SET stage='case_info' WHERE case_id=1;
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES (2, 'CASE-MULTI-DOSSIER', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
            VALUES (2, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline');
            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_definition, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
            VALUES
                (1, 'INV-2569-001', 'สำนวนสืบสวนชุดแรก', 'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (2, 'INV-2569-002', 'สำนวนสืบสวนเพิ่มเติม', 'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ');
            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id) VALUES (1, 2), (2, 2);
            INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days, team_definition)
            VALUES (12, 2, 'discipline_serious', 1, 120, 'INQ-2569-001 · คณะกรรมการสอบสวนร้ายแรง ชุดที่ 1');
        ");

        $this->login('demo-owner');
        $index = $this->client->request('GET', '/index.php');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // Static badges "รอเข้าสำนวน" / "จัดเข้าสำนวนแล้ว" are NOT rendered in table rows.
        $tableText = $index->filter('#case-index-table tbody')->text();
        self::assertStringNotContainsString('รอเข้าสำนวน', $tableText);
        self::assertStringNotContainsString('จัดเข้าสำนวนแล้ว', $tableText);

        // Unlinked Case 1: nothing below case code.
        $row1CodeCell = $index->filter('tr[data-case-id="1"] td')->first();
        self::assertSame('DEMO-001', trim($row1CodeCell->text()));
        self::assertCount(0, $row1CodeCell->filter('.case-dossier-links'));
        self::assertCount(0, $row1CodeCell->filter('.dossier-code-link'));

        // Multi-dossier Case 2: clickable links for all 3 dossiers (2 investigation + 1 inquiry).
        $row2Links = $index->filter('tr[data-case-id="2"] td')->first()->filter('a.dossier-code-link');
        self::assertCount(3, $row2Links);
        self::assertSame(['INV-2569-001', 'INV-2569-002', 'INQ-2569-001'], $row2Links->each(fn ($a) => trim($a->text())));
        self::assertSame(['investigation', 'investigation', 'inquiry'], $row2Links->each(fn ($a) => $a->attr('data-dossier-type')));
        self::assertSame('/investigations/1', $row2Links->eq(0)->attr('href'));
        self::assertSame('/investigations/2', $row2Links->eq(1)->attr('href'));
        self::assertSame('/track.php?case_id=2&type=discipline_serious&track_id=12', $row2Links->eq(2)->attr('href'));

        // Searching by dossier code finds the linked case.
        $searchInv = $this->client->request('GET', '/index.php?q=INV-2569-002');
        self::assertSame(['CASE-MULTI-DOSSIER'], $searchInv->filter('td b')->each(fn ($c) => $c->text()));
        $searchInq = $this->client->request('GET', '/index.php?q=INQ-2569-001');
        self::assertSame(['CASE-MULTI-DOSSIER'], $searchInq->filter('td b')->each(fn ($c) => $c->text()));

        // Executive role sees all dossier links on /index.php, remains read-only on /index.php, /investigations/{id}, and /track.php.
        $this->db->exec("UPDATE uat_access_assignments SET access_role='executive', active=1 WHERE bma_personal_id='3';
            DELETE FROM uat_user_roles WHERE bma_personal_id='3';
            INSERT INTO uat_user_roles(bma_personal_id, access_role) VALUES ('3', 'executive');");
        $this->login('demo-reader');

        $execIndex = $this->client->request('GET', '/index.php');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $execIndex->filter('a[data-tooltip="แก้ไข"]'));
        self::assertCount(0, $execIndex->filter('form[data-case-delete-form]'));
        $execLinks = $execIndex->filter('tr[data-case-id="2"] a.dossier-code-link');
        self::assertCount(3, $execLinks);

        $invView = $this->client->request('GET', (string)$execLinks->eq(0)->attr('href'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('1', $invView->filter('#investigation-create-form')->attr('data-readonly'));

        $inqView = $this->client->request('GET', (string)$execLinks->eq(2)->attr('href'));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $inqView->filter('form[method="post"]'));

        // Unauthorized non-owner (demo-admin, not executive and not creator) gets 403 on linked dossier routes.
        $this->login('demo-admin');
        $this->client->request('GET', '/investigations/1');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('GET', '/track.php?case_id=2&type=discipline_serious&track_id=12');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testCanonicalClosureMultiTeamGuardWritePropagationAndInquiryEligibility(): void
    {
        // Case 1 (fixture): unlinked, stage='case_info' -> waiting.
        // Case 20: Menu 2 single team 'ยุติเรื่อง' (stage still 'fact_finding' in DB) -> canonical closed (Rule C).
        // Case 21: Menu 2 single team Part 2 'ไม่อาจดำเนินการทางวินัยต่อไปได้' (stage still 'fact_finding') -> canonical closed (Rule C).
        // Case 22: Menu 2 MULTI-TEAM (Team 1 'ยุติเรื่อง', Team 2 'มีมูล'/active) -> stays linked (NOT closed!), AND eligible for /inquiries/new!
        // Case 23: Menu 2 skip dossier -> stays linked (NOT closed!).
        // Case 24: Menu 3/4 discipline track with ONLY report_kk_date (no finished_date / no terminal decision) -> stays linked (NOT closed!).
        // Case 25: Menu 3/4 discipline track with finished_date (stage still 'discipline' in DB) -> canonical closed (Rule B).
        // Case 26: Unlinked case with explicit stage='closed' -> closed (Rule A), locked from edit/delete!
        $this->db->exec("
            UPDATE uat_case_meta SET unit_level1='สำนักงานตัวอย่าง', unit_level2='ส่วนตัวอย่าง', unit_level3='กลุ่มงานวินัยตัวอย่าง', stage='case_info' WHERE case_id=1;
            INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id)
            VALUES
                (20, 'C-INV-TERM',   'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (21, 'C-INV-UNABLE', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (22, 'C-INV-MULTI',  'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (23, 'C-INV-SKIP',   'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (24, 'C-INQ-KKONLY', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (25, 'C-INQ-DONE',   'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2'),
                (26, 'C-CLOSED-RAW', 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', '2');
            INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, stage)
            VALUES
                (20, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (21, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (22, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (23, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'fact_finding'),
                (24, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (25, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'discipline'),
                (26, 'สำนักงานตัวอย่าง', 'สำนักงานตัวอย่าง', 'ส่วนตัวอย่าง', 'กลุ่มงานวินัยตัวอย่าง', 'closed');

            INSERT INTO uat_investigation_dossiers(id, dossier_code, dossier_type, suspect_mode, action_type, created_by_id, created_by_name)
            VALUES
                (20, 'INV-TERM-20',   'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (21, 'INV-UNABLE-21', 'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (22, 'INV-MULTI-22',  'วินัย', 'unknown', 'conduct', '2', 'เจ้าของสำนวนสมมติ'),
                (23, 'INV-SKIP-23',   'วินัย', 'unknown', 'skip',    '2', 'เจ้าของสำนวนสมมติ');
            INSERT INTO uat_investigation_dossier_cases(dossier_id, case_id)
            VALUES (20,20),(21,21),(22,22),(23,23);

            INSERT INTO uat_investigation_teams(id, dossier_id, team_no, investigation_method)
            VALUES
                (20, 20, 1, 'fact_finding_committee'),
                (21, 21, 1, 'fact_finding_committee'),
                (22, 22, 1, 'fact_finding_committee'),
                (23, 22, 2, 'fact_finding_committee');

            INSERT INTO uat_investigation_team_results(id, team_id, report_outcome, directive_date, commander_decision)
            VALUES
                (20, 20, 'ไม่มีมูล', '2026-12-10', 'ยุติเรื่อง'),
                (21, 21, 'อื่นๆ',   '2026-12-11', ''),
                (22, 22, 'ไม่มีมูล', '2026-12-12', 'ยุติเรื่อง'),
                (23, 23, 'มีมูล',   '2026-12-13', '');
            INSERT INTO uat_investigation_team_result_items(id, team_id, item_no, report_outcome, commander_decision)
            VALUES
                (21, 21, 1, 'อื่นๆ', 'ไม่อาจดำเนินการทางวินัยต่อไปได้'),
                (23, 23, 1, 'มีมูล', 'ดำเนินการทางวินัย');

            INSERT INTO uat_tracks(id, case_id, track_type, set_no, duration_days, process_mode)
            VALUES
                (220, 22, 'fact', 1, 30, 'fact_finding_committee'),
                (230, 23, 'fact', 1, 0,  'skip'),
                (240, 24, 'discipline_nonserious', 1, 60, 'committee'),
                (250, 25, 'discipline_nonserious', 1, 60, 'committee');

            INSERT INTO uat_subjects(id, case_id, sequence_no, reference_code, active)
            VALUES
                (240, 24, 1, 'SUB-24', 1),
                (250, 25, 1, 'SUB-25', 1);
            INSERT INTO uat_track_subjects(track_id, subject_id) VALUES (240, 240), (250, 250);
            INSERT INTO uat_decisions(id, case_id, subject_id, route_type, track_id, report_kk_date, commander_decision, order_number, order_date, finished_date)
            VALUES
                (240, 24, 240, 'nonserious', 240, '2026-12-15', '', '', '', ''),
                (250, 25, 250, 'nonserious', 250, '', 'ภาคทัณฑ์', 'กท 500/2569', '2026-12-18', '2026-12-18');
        ");

        $this->login('demo-owner');

        // 1. Mutually exclusive /index.php cards: total=8, waiting=1 (DEMO-001), linked=3 (MULTI, SKIP, KKONLY), closed=4 (TERM, UNABLE, DONE, CLOSED-RAW).
        $index = $this->client->request('GET', '/index.php');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('8', $index->filter('[data-stat-card="total"] b')->text());
        self::assertSame('1', $index->filter('[data-stat-card="waiting"] b')->text());
        self::assertSame('3', $index->filter('[data-stat-card="linked"] b')->text());
        self::assertSame('4', $index->filter('[data-stat-card="closed"] b')->text());

        $linkedCases = $this->client->request('GET', '/index.php?dossier_status=linked')
            ->filter('#case-index-table tbody td b')->each(static fn ($b): string => trim($b->text()));
        self::assertSame(['C-INQ-KKONLY', 'C-INV-SKIP', 'C-INV-MULTI'], $linkedCases);

        $closedCases = $this->client->request('GET', '/index.php?dossier_status=closed')
            ->filter('#case-index-table tbody td b')->each(static fn ($b): string => trim($b->text()));
        self::assertSame(['C-CLOSED-RAW', 'C-INQ-DONE', 'C-INV-UNABLE', 'C-INV-TERM'], $closedCases);

        // Unlinked closed case (26) cannot be edited or deleted.
        $row26 = $index->filter('tr[data-case-id="26"]');
        self::assertCount(0, $row26->filter('a[data-tooltip="แก้ไข"]'));
        self::assertCount(0, $row26->filter('form[data-case-delete-form]'));
        $this->post([], 409, '/cases/26/delete');

        // 2. /investigations: INV-TERM-20 & INV-UNABLE-21 are closed; INV-MULTI-22 (only 1 of 2 teams closed) stays in_progress!
        $invPage = $this->client->request('GET', '/investigations');
        self::assertSame('2', $invPage->filter('[data-stat-card="closed"] b')->text());
        self::assertSame('1', $invPage->filter('[data-stat-card="in_progress"] b')->text());
        self::assertSame('in_progress', $invPage->filter('tr[data-dossier-id="22"]')->attr('data-dossier-status'));
        self::assertSame('closed', $invPage->filter('tr[data-dossier-id="21"]')->attr('data-dossier-status'));

        // 3. /inquiries/new picks up Menu 2 'มีมูล'/'ดำเนินการทางวินัย' (C-INV-MULTI) and skip (C-INV-SKIP) as qualified!
        $inqCreate = $this->client->request('GET', '/inquiries/new');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('C-INV-MULTI', $inqCreate->filter('#qualified-dossier-list')->text());
        self::assertStringContainsString('C-INV-SKIP', $inqCreate->filter('#qualified-dossier-list')->text());

        // 4. Write-time propagation on SaveDisciplineResult::decision() + reopen revert!
        // Finalizing Case 24 via save_decision sets uat_case_meta.stage='closed' & closed_at='2026-12-20'.
        $this->post([
            'action' => 'save_decision',
            'case_id' => '24',
            'subject_id' => '240',
            'track_id' => '240',
            'report_kk_date' => '2026-12-15',
            'commander_decision' => 'ภาคทัณฑ์',
            'order_number' => 'กท 600/2569',
            'order_date' => '2026-12-20',
            'finished_date' => '2026-12-20',
        ], 302, '/save_case.php');
        $meta24 = $this->rows('SELECT stage, closed_at FROM uat_case_meta WHERE case_id=24')[0];
        self::assertSame('closed', $meta24['stage']);
        self::assertSame('2026-12-20', $meta24['closed_at']);

        // Clearing finished_date on Case 24 (non-terminal decision) reverts stage back to 'discipline' and closed_at to null!
        $this->post([
            'action' => 'save_decision',
            'case_id' => '24',
            'subject_id' => '240',
            'track_id' => '240',
            'report_kk_date' => '2026-12-15',
            'commander_decision' => 'ภาคทัณฑ์',
            'order_number' => 'กท 600/2569',
            'order_date' => '2026-12-20',
            'finished_date' => '',
        ], 302, '/save_case.php');
        $meta24Reopened = $this->rows('SELECT stage, closed_at FROM uat_case_meta WHERE case_id=24')[0];
        self::assertSame('discipline', $meta24Reopened['stage']);
        self::assertNull($meta24Reopened['closed_at']);

        // 5. Write-time propagation on SaveInvestigationDossier: saving a dossier on Case 1 with commander_decision='ยุติเรื่อง' sets stage='closed'.
        $this->post([
            'dossier_code' => 'INV-SAVE-CLOSED-1',
            'dossier_definition' => 'ทดสอบปิดเรื่องอัตโนมัติ',
            'case_ids' => ['1'],
            'suspect_mode' => 'unknown',
            'action_type' => 'conduct',
            'teams' => [[
                'team_definition' => 'ชุดที่ 1',
                'dossier_type' => 'ทุจริต คอร์รัปชั่น',
                'investigation_method' => 'assigned_officer',
                'action_start_date' => '2026-12-01',
                'result' => [
                    'has_result' => '1',
                    'report_outcome' => 'ไม่มีมูล',
                    'commander_decision' => 'ยุติเรื่อง',
                    'directive_date' => '2026-12-19',
                ],
            ]],
        ], 302, '/investigations/save');
        $meta1 = $this->rows('SELECT stage, closed_at FROM uat_case_meta WHERE case_id=1')[0];
        self::assertSame('closed', $meta1['stage']);
        self::assertSame('2026-12-19', $meta1['closed_at']);
    }
}
