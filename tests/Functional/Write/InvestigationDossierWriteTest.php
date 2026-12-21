<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

use App\Domain\CaseFile\{CaseType, InvestigationOptions};
use Symfony\Component\Clock\{Clock, MockClock};

final class InvestigationDossierWriteTest extends WriteTestCase
{
    public function testCreatePageOrderingEmptyHistoryAndFirstTeamAuditLog(): void
    {
        $original = Clock::get();
        Clock::set(new MockClock('2026-11-30 03:45:00 UTC')); // 10:45 Asia/Bangkok
        try {
            $this->login('demo-owner');

            $createPage = $this->client->request('GET', '/investigations/new');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertCount(1, $createPage->filter('#investigation-create-form'));
            self::assertStringContainsString('INV-256911-00001', $createPage->filter('#inv-dossier-code')->attr('value'));

            // Verify Section 1 sequential visual order: 1.1 -> 1.2 -> 1.3
            $html = $this->client->getResponse()->getContent();
            $pos11 = strpos($html, '1.1 รหัสสำนวนสืบสวน');
            $pos12 = strpos($html, '1.2 เลือกเรื่องจากทะเบียนเรื่อง');
            $pos13 = strpos($html, '1.3 ประเภทสำนวน');
            self::assertIsInt($pos11);
            self::assertIsInt($pos12);
            self::assertIsInt($pos13);
            self::assertTrue($pos11 < $pos12 && $pos12 < $pos13, 'Section 1 fields must appear in 1.1 -> 1.2 -> 1.3 order');

            self::assertSame(
                ['', ...CaseType::CHOICES],
                $createPage->filter('#inv-dossier-type option')->each(static fn ($opt): string => (string)$opt->attr('value'))
            );

            // Section 4 has NO skeleton/preview timeline on create; starts empty.
            self::assertCount(0, $createPage->filter('.audit-timeline'));
            self::assertCount(1, $createPage->filter('#audit-empty-state'));
            self::assertStringContainsString('ยังไม่มีประวัติการดำเนินการ', $createPage->filter('#audit-empty-state')->text());

            // Section 1 Case Viewer modal & Section 2 grouped personnel + 11 statuses render accurately.
            self::assertCount(1, $createPage->filter('#case-viewer-modal'));
            self::assertCount(1, $createPage->filter('[data-view-case="1"]'));
            self::assertSame(
                array_keys(InvestigationOptions::PERSONNEL_TYPE_GROUPS),
                $createPage->filter('#suspects-list [data-suspect-personnel] optgroup')->each(static fn ($g): string => (string)$g->attr('label'))
            );
            self::assertSame(
                ['', ...InvestigationOptions::PERSONNEL_TYPES],
                $createPage->filter('#suspects-list [data-suspect-personnel] option')->each(static fn ($o): string => (string)$o->attr('value'))
            );
            self::assertSame(
                ['', ...InvestigationOptions::SUSPECT_STATUSES],
                $createPage->filter('#suspects-list [data-suspect-status] option')->each(static fn ($o): string => (string)$o->attr('value'))
            );

            // Submit Option 2.1 (unknown) + Option 3.1 with 1 team (blank optional team_definition) + Method 1
            $response = $this->post([
                'dossier_code' => 'INV-256911-00001',
                'case_ids' => ['1'],
                'dossier_type' => 'ทุจริต คอร์รัปชั่น',
                'suspect_mode' => 'unknown',
                'suspects' => [['alias_name' => '', 'personnel_type' => '', 'current_status' => '']],
                'action_type' => 'conduct',
                'teams' => [
                    0 => [
                        'team_definition' => '',
                        'investigation_method' => 'authority_direct',
                        'action_start_date' => '2026-11-30',
                        'action_remarks' => 'ผู้บังคับบัญชาดำเนินการสืบสวนเอง',
                        'order_number' => '',
                        'order_date' => 'invalid-hidden-date',
                    ],
                ],
                'skip_reason_category' => '',
                'skip_reason_detail' => '',
            ], 302, '/investigations/save');

            self::assertSame('/investigations/1?saved=1', $response->headers->get('Location'));

            $teams = $this->rows('SELECT team_no, team_definition, investigation_method, action_start_date FROM uat_investigation_teams WHERE dossier_id=1');
            self::assertSame([[
                'team_no' => 1,
                'team_definition' => '',
                'investigation_method' => 'authority_direct',
                'action_start_date' => '2026-11-30',
            ]], $teams);

            $logs = $this->rows('SELECT event_type, event_label, description, actor_name, occurred_at FROM uat_investigation_activity_logs WHERE dossier_id=1 ORDER BY id');
            self::assertCount(3, $logs);
            self::assertSame('เพิ่มชุดสืบสวนที่ 1 (ผู้มีอำนาจดำเนินการเอง)', $logs[2]['description']);
            self::assertSame('2026-11-30 10:45:00', $logs[0]['occurred_at']);

            $editPage = $this->client->request('GET', '/investigations/1');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame('ชุดสืบสวนที่ 1', trim($editPage->filter('[data-team-title]')->text()));
            self::assertCount(3, $editPage->filter('.audit-timeline .timeline-item'));
            self::assertStringContainsString('30/11/2026 10:45', $editPage->filter('.audit-timeline')->text());
        } finally {
            Clock::set($original);
        }
    }

    public function testMultipleParallelTeamsExtensionsDefinitionsAndIncrementalAuditLogs(): void
    {
        $original = Clock::get();
        $clock = new MockClock('2026-11-30 04:00:00 UTC'); // 11:00 Bangkok
        Clock::set($clock);
        try {
            $this->login('demo-owner');
            $this->post(['action' => 'create_case', 'case_number' => 'DEMO-002', 'responsible_unit' => 'ignored'], 302, '/save_case.php');

            // Create dossier with 2 suspects, 2 parallel investigation teams (1 with definition + 1 extension, 1 without definition)
            $this->client->request('POST', '/investigations/save', [
                'csrf' => $this->csrf,
                'dossier_code' => 'INV-256911-00099',
                'case_ids' => ['1', '2'],
                'dossier_type' => 'การจัดซื้อจัดจ้าง การควบคุมงาน การตรวจรับพัสดุ',
                'suspect_mode' => 'known',
                'suspects' => [
                    0 => [
                        'client_key' => 'row_0',
                        'alias_name' => 'นาย ก.',
                        'personnel_type' => 'ข้าราชการกรุงเทพมหานครสามัญ',
                        'current_status' => 'ปฏิบัติงานอยู่',
                        'remarks' => '',
                    ],
                    1 => [
                        'client_key' => 'row_1',
                        'alias_name' => 'นาง ข.',
                        'personnel_type' => 'ลูกจ้างประจำ',
                        'current_status' => 'ลาออก',
                        'remarks' => '',
                    ],
                ],
                'action_type' => 'conduct',
                'teams' => [
                    0 => [
                        'client_key' => 'team_0',
                        'team_definition' => 'สืบสวนประเด็นทุจริตพัสดุ',
                        'investigation_method' => 'fact_finding_committee',
                        'order_number' => 'คำสั่ง กทม. ที่ 45/2569',
                        'order_date' => '2026-11-25',
                        'chair_acknowledged_date' => '2026-11-26',
                        'first_meeting_date' => '2026-11-28',
                        'duration_days' => '30',
                        'count_start_date' => '',
                        'due_date' => '',
                        'target_suspect_keys_submitted' => '1',
                        'target_suspect_keys' => ['row_0'],
                        'extensions' => [
                            0 => [
                                'approval_doc_number' => 'ที่ กท 0402/101',
                                'approval_date' => '2026-12-20',
                                'additional_days' => '30',
                                'new_due_date' => '',
                                'reason' => 'รอพยานเอกสารจากหน่วยงานภายนอก',
                            ],
                        ],
                    ],
                    1 => [
                        'client_key' => 'team_1',
                        'team_definition' => '',
                        'investigation_method' => 'assigned_officer',
                        'action_start_date' => '2026-11-27',
                        'action_remarks' => 'มอบหมายนิติกรตรวจสอบประเด็นย่อย',
                        'target_suspect_keys_submitted' => '1',
                        'target_suspect_keys' => ['row_1'],
                    ],
                ],
            ], [], ['HTTP_ACCEPT' => 'application/json']);

            $res = $this->client->getResponse();
            self::assertSame(201, $res->getStatusCode());
            $payload = json_decode($res->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($payload['ok']);
            self::assertCount(2, $payload['teams']);

            // Team 1: ack 2026-11-26 != meeting 2026-11-28 => start 2026-11-27, initial 30d => due 2026-12-26; +30d ext => 2027-01-25 (total 60d)
            $t1 = $payload['teams'][0];
            self::assertSame('ชุดสืบสวนที่ 1 : สืบสวนประเด็นทุจริตพัสดุ', $t1['display_title']);
            self::assertSame('2026-11-27', $t1['count_start_date']);
            self::assertSame('2026-12-26', $t1['due_date']);
            self::assertSame('2027-01-25', $t1['effective_due_date']);
            self::assertSame(60, (int)$t1['total_cumulative_days']);
            self::assertCount(1, $t1['extensions']);
            self::assertSame([(int)$payload['suspects'][0]['id']], $t1['assigned_suspect_ids']);

            // Team 2: no definition, assigned only to suspect 2
            $t2 = $payload['teams'][1];
            self::assertSame('ชุดสืบสวนที่ 2', $t2['display_title']);
            self::assertSame([(int)$payload['suspects'][1]['id']], $t2['assigned_suspect_ids']);

            // Verify Section 4 audit log descriptions on create (5 entries: created, suspect, team1, team1 ext1, team2)
            $logs = array_column($payload['activity_logs'], 'description');
            self::assertCount(5, $logs);
            self::assertSame('เพิ่มชุดสืบสวนที่ 1 "สืบสวนประเด็นทุจริตพัสดุ" (แต่งตั้งคณะกรรมการสืบสวนข้อเท็จจริง)', $logs[2]);
            self::assertSame('บันทึกขยายระยะเวลา ชุดสืบสวนที่ 1 (ครั้งที่ 1) เพิ่ม 30 วัน (ครบกำหนดใหม่: 2027-01-25)', $logs[3]);
            self::assertSame('เพิ่มชุดสืบสวนที่ 2 (มอบหมายเจ้าหน้าที่ดำเนินการ)', $logs[4]);

            // Edit: keep Team 1 & Team 2 unchanged, add Extension 2 (+15 days) to Team 1 & update Team 2 definition
            $clock->sleep(900);
            $s1Id = $payload['suspects'][0]['id'];
            $s2Id = $payload['suspects'][1]['id'];
            $t1Id = $t1['id'];
            $t2Id = $t2['id'];
            $ext1Id = $t1['extensions'][0]['id'];

            $this->post([
                'dossier_id' => '1',
                'dossier_code' => 'INV-256911-00099',
                'case_ids' => ['1', '2'],
                'dossier_type' => 'การจัดซื้อจัดจ้าง การควบคุมงาน การตรวจรับพัสดุ',
                'suspect_mode' => 'known',
                'suspects' => [
                    0 => ['id' => $s1Id, 'client_key' => 'id_' . $s1Id, 'alias_name' => 'นาย ก.', 'personnel_type' => 'ข้าราชการกรุงเทพมหานครสามัญ', 'current_status' => 'ปฏิบัติงานอยู่', 'remarks' => ''],
                    1 => ['id' => $s2Id, 'client_key' => 'id_' . $s2Id, 'alias_name' => 'นาง ข.', 'personnel_type' => 'ลูกจ้างประจำ', 'current_status' => 'ลาออก', 'remarks' => ''],
                ],
                'action_type' => 'conduct',
                'teams' => [
                    0 => [
                        'id' => $t1Id,
                        'team_definition' => 'สืบสวนประเด็นทุจริตพัสดุ',
                        'investigation_method' => 'fact_finding_committee',
                        'order_number' => 'คำสั่ง กทม. ที่ 45/2569',
                        'order_date' => '2026-11-25',
                        'chair_acknowledged_date' => '2026-11-26',
                        'first_meeting_date' => '2026-11-28',
                        'duration_days' => '30',
                        'count_start_date' => '2026-11-27',
                        'due_date' => '2026-12-26',
                        'target_suspect_keys_submitted' => '1',
                        'target_suspect_keys' => ['id_' . $s1Id],
                        'extensions' => [
                            0 => [
                                'id' => $ext1Id,
                                'approval_doc_number' => 'ที่ กท 0402/101',
                                'approval_date' => '2026-12-20',
                                'additional_days' => '30',
                                'new_due_date' => '2027-01-25',
                                'reason' => 'รอพยานเอกสารจากหน่วยงานภายนอก',
                            ],
                            1 => [
                                'approval_doc_number' => 'ที่ กท 0402/205',
                                'approval_date' => '2027-01-20',
                                'additional_days' => '15',
                                'new_due_date' => '',
                                'reason' => 'สรุปสำนวนเพิ่มเติม',
                            ],
                        ],
                    ],
                    1 => [
                        'id' => $t2Id,
                        'team_definition' => 'สืบสวนเฉพาะกลุ่มข้าราชการสายปฏิบัติการ',
                        'investigation_method' => 'assigned_officer',
                        'action_start_date' => '2026-11-27',
                        'action_remarks' => 'มอบหมายนิติกรตรวจสอบประเด็นย่อย',
                        'target_suspect_keys_submitted' => '1',
                        'target_suspect_keys' => ['id_' . $s2Id],
                    ],
                ],
            ], 302, '/investigations/save');

            // Verify Extension 2 auto-calculated 2027-01-25 + 15 = 2027-02-09 (total 75 days)
            $exts = $this->rows('SELECT extension_no, additional_days, new_due_date FROM uat_investigation_team_extensions WHERE team_id=' . (int)$t1Id . ' ORDER BY extension_no');
            self::assertSame([
                ['extension_no' => 1, 'additional_days' => 30, 'new_due_date' => '2027-01-25'],
                ['extension_no' => 2, 'additional_days' => 15, 'new_due_date' => '2027-02-09'],
            ], $exts);

            // Incremental logs appended: ONLY ext 2 on team 1 + edit on team 2 (total 7 logs; NO duplicate team 1 or ext 1!)
            $allLogs = array_column($this->rows('SELECT description FROM uat_investigation_activity_logs WHERE dossier_id=1 ORDER BY id'), 'description');
            self::assertCount(7, $allLogs);
            self::assertSame('บันทึกขยายระยะเวลา ชุดสืบสวนที่ 1 (ครั้งที่ 2) เพิ่ม 15 วัน (ครบกำหนดใหม่: 2027-02-09)', $allLogs[5]);
            self::assertSame('แก้ไขชุดสืบสวนที่ 2 "สืบสวนเฉพาะกลุ่มข้าราชการสายปฏิบัติการ" (มอบหมายเจ้าหน้าที่ดำเนินการ)', $allLogs[6]);

            // Edit view renders dynamic card titles & summary badges
            $editPage = $this->client->request('GET', '/investigations/1');
            self::assertSame(
                ['ชุดสืบสวนที่ 1 : สืบสวนประเด็นทุจริตพัสดุ', 'ชุดสืบสวนที่ 2 : สืบสวนเฉพาะกลุ่มข้าราชการสายปฏิบัติการ'],
                $editPage->filter('#teams-list [data-team-title]')->each(static fn ($el): string => trim($el->text()))
            );
            self::assertStringContainsString('75', $editPage->filter('#teams-list [data-team-total-days]')->first()->text());

            // Menu 2.1 index displays both team definitions
            $indexPage = $this->client->request('GET', '/investigations');
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertStringContainsString('ชุดสืบสวนที่ 1 : สืบสวนประเด็นทุจริตพัสดุ', $indexPage->text());
            self::assertStringContainsString('ชุดสืบสวนที่ 2 : สืบสวนเฉพาะกลุ่มข้าราชการสายปฏิบัติการ', $indexPage->text());
        } finally {
            Clock::set($original);
        }
    }

    public function testConditionalValidationExtensionsSecurityAndInquiryTeamDefinition(): void
    {
        $this->login('demo-owner');

        // Invalid nested extension fields & over-length team_definition return 422
        $err = $this->post([
            'dossier_code' => 'INV-ERR-1',
            'case_ids' => ['1'],
            'dossier_type' => 'ทุจริต คอร์รัปชั่น',
            'suspect_mode' => 'unknown',
            'action_type' => 'conduct',
            'teams' => [
                0 => [
                    'team_definition' => str_repeat('ก', 260),
                    'investigation_method' => 'fact_checking_committee',
                    'order_number' => '',
                    'order_date' => '',
                    'extensions' => [
                        0 => [
                            'approval_doc_number' => '',
                            'approval_date' => '',
                            'additional_days' => '0',
                        ],
                    ],
                ],
            ],
        ], 422, '/investigations/save');
        self::assertStringContainsString('นิยาม / ขอบเขตของชุดต้องไม่เกิน 255 ตัวอักษร', $err->getContent());
        self::assertStringContainsString('ชุดสืบสวนที่ 1: กรุณาระบุเลขที่คำสั่งแต่งตั้ง', $err->getContent());
        self::assertStringContainsString('ชุดสืบสวนที่ 1 ขยายเวลาครั้งที่ 1: กรุณาระบุเลขที่หนังสือ/คำสั่งอนุมัติขยายเวลา', $err->getContent());
        self::assertStringContainsString('ชุดสืบสวนที่ 1 ขยายเวลาครั้งที่ 1: กรุณาระบุวันที่อนุมัติขยายเวลา', $err->getContent());
        self::assertStringContainsString('ชุดสืบสวนที่ 1 ขยายเวลาครั้งที่ 1: กรุณาระบุจำนวนวันที่ขยายเพิ่มเป็นจำนวนเต็มบวก', $err->getContent());

        // Skip mode ignores hidden team fields and validates skip fields only
        $skipErr = $this->post([
            'dossier_code' => 'INV-SKIP-1',
            'case_ids' => ['1'],
            'dossier_type' => 'ไม่ปฏิบัติตามระเบียบแบบแผนทางราชการ',
            'suspect_mode' => 'unknown',
            'action_type' => 'skip',
            'skip_reason_category' => '',
            'skip_reason_detail' => '',
        ], 422, '/investigations/save');
        self::assertStringContainsString('กรุณาเลือกประเภทเหตุผลตามระเบียบ', $skipErr->getContent());
        self::assertStringNotContainsString('ชุดสืบสวน', $skipErr->getContent());

        // CSRF check (419) & out-of-scope case check (403)
        $this->post(['csrf' => 'invalid', 'dossier_code' => 'INV-X'], 419, '/investigations/save');
        $this->db->exec("INSERT INTO cases(id,เลขที่สำนวน) VALUES(2,'OUTSIDE-CASE');
            INSERT INTO uat_case_meta(case_id,unit_level1,unit_level2) VALUES(2,'OtherUnit','OtherGroup')");
        $this->post([
            'dossier_code' => 'INV-OUTSIDE',
            'case_ids' => ['2'],
            'dossier_type' => 'ทุจริต คอร์รัปชั่น',
            'suspect_mode' => 'unknown',
            'action_type' => 'conduct',
            'teams' => [0 => ['investigation_method' => 'authority_direct', 'action_start_date' => '2026-11-30']],
        ], 403, '/investigations/save');

        // Atomic rollback on audit failure
        $state = $this->state();
        $this->failAudit();
        $this->post([
            'dossier_code' => 'INV-ROLLBACK',
            'case_ids' => ['1'],
            'dossier_type' => 'ทุจริต คอร์รัปชั่น',
            'suspect_mode' => 'unknown',
            'action_type' => 'conduct',
            'teams' => [0 => ['investigation_method' => 'authority_direct', 'action_start_date' => '2026-11-30']],
        ], 500, '/investigations/save');
        self::assertSame($state, $this->state());
        $this->db->exec('DROP TRIGGER fail_audit');

        // Inquiry Dossier (3.2 สร้างสำนวนสอบสวน) renders optional team_definition field & repeatable inquiry teams
        $inqPage = $this->client->request('GET', '/inquiries/new');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $inqPage->filter('#inquiry-teams-list [data-inq-team-definition]'));
        self::assertSame('255', $inqPage->filter('#inquiry-teams-list [data-inq-team-definition]')->attr('maxlength'));

        // Disciplinary Inquiry Track (/track.php + save_track) persists optional team_definition and displays in title
        $this->db->exec("INSERT INTO uat_tracks(id,case_id,track_type,set_no,duration_days) VALUES(10,1,'discipline_serious',1,120)");
        $this->post([
            'action' => 'save_track',
            'case_id' => '1',
            'track_id' => '10',
            'track_type' => 'discipline_serious',
            'team_definition' => 'สอบสวนประเด็นการจัดซื้อจัดจ้าง',
            'first_meeting_date' => '2026-11-01',
        ], 302, '/save_case.php');
        self::assertSame('สอบสวนประเด็นการจัดซื้อจัดจ้าง', $this->rows('SELECT team_definition FROM uat_tracks WHERE id=10')[0]['team_definition']);
        $trackPage = $this->client->request('GET', '/track.php?case_id=1&type=discipline_serious&track_id=10');
        self::assertStringContainsString('ชุดที่ 1 : สอบสวนประเด็นการจัดซื้อจัดจ้าง', $trackPage->text());

        // GroupHead (demo-reader) CAN open /investigations/new under the additive model (Create allowed for all authenticated users),
        // but gets 403 when trying to save an investigation dossier linked to a case created by another user.
        $this->login('demo-reader');
        $this->client->request('GET', '/investigations/new');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->post([
            'dossier_code' => 'INV-READER-FORBIDDEN',
            'case_ids' => ['1'],
            'dossier_type' => 'ทุจริต คอร์รัปชั่น',
            'suspect_mode' => 'unknown',
            'action_type' => 'conduct',
            'teams' => [0 => ['investigation_method' => 'authority_direct', 'action_start_date' => '2026-11-30']],
        ], 403, '/investigations/save');
    }

    public function testCaseViewerModalDataAndConditionalSuspectFieldsValidation(): void
    {
        $this->login('demo-owner');

        $this->post([
            'action' => 'create_case',
            'case_number' => 'BMA-256911-00077',
            'preliminary_allegation' => 'เรื่องร้องเรียนการจัดซื้อจัดจ้างไม่โปร่งใส',
            'responsible_unit' => 'สำนักการโยธา / กองควบคุมอาคาร',
            'unit_level2' => 'ส่วนตรวจการ · ฝ่ายนิติการ',
            'agency_level1' => 'สำนักการโยธา',
            'agency_bureau' => 'กองควบคุมอาคาร',
            'agency_division' => 'ส่วนตรวจการ',
            'agency_section' => 'ฝ่ายนิติการ',
            'received_date' => '2026-11-15',
            'bma_received_date' => '2026-11-12',
            'source_type' => 'ป.ป.ช.',
            'sources' => [
                0 => [
                    'source_type' => 'ป.ป.ช.',
                    'source_other' => '',
                    'doc_number' => 'ปช 001/2569',
                    'doc_date' => '2026-11-10',
                    'urgency_level' => 'ด่วนมาก',
                    'confidentiality_level' => 'ลับมาก',
                ],
            ],
        ], 302, '/save_case.php');

        $newPage = $this->client->request('GET', '/investigations/new');
        $detailsList = json_decode((string)$newPage->filter('#case-viewer-modal')->attr('data-case-details'), true, flags: JSON_THROW_ON_ERROR);
        $detailsById = [];
        foreach ($detailsList as $entry) {
            $detailsById[(string)$entry['id']] = $entry;
        }
        self::assertArrayHasKey('2', $detailsById);
        self::assertSame('ปช 001/2569', $detailsById['2']['sources'][0]['doc_number']);

        // Group 2.4 without other_personnel_type AND status 'อื่น ๆ' without remarks fail with 422
        $invalid = $this->post([
            'dossier_code' => 'INV-COND-001',
            'case_ids' => ['2'],
            'dossier_type' => 'ทุจริต คอร์รัปชั่น',
            'suspect_mode' => 'known',
            'suspects' => [
                0 => [
                    'client_key' => 'row_0',
                    'alias_name' => 'นาย ท.',
                    'personnel_type' => 'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
                    'other_personnel_type' => '',
                    'other_agency_name' => 'กรมบัญชีกลาง',
                    'current_status' => 'อื่น ๆ',
                    'remarks' => '',
                ],
            ],
            'action_type' => 'conduct',
            'teams' => [0 => ['investigation_method' => 'authority_direct', 'action_start_date' => '2026-11-20']],
        ], 422, '/investigations/save');
        self::assertStringContainsString('กรุณาระบุประเภทข้าราชการ/บุคลากรเพิ่มเติม รายที่ 1', $invalid->getContent());
        self::assertStringContainsString('กรุณาระบุรายละเอียดสถานภาพปัจจุบันเพิ่มเติมในช่องหมายเหตุ รายที่ 1', $invalid->getContent());

        // Valid Group 2.4 + status 'อื่น ๆ' persists cleanly
        $this->post([
            'dossier_code' => 'INV-COND-001',
            'case_ids' => ['2'],
            'dossier_type' => 'ทุจริต คอร์รัปชั่น',
            'suspect_mode' => 'known',
            'suspects' => [
                0 => [
                    'client_key' => 'row_0',
                    'alias_name' => 'นาย ท.',
                    'personnel_type' => 'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
                    'other_personnel_type' => 'ข้าราชการพลเรือนสามัญ',
                    'other_agency_name' => 'กรมบัญชีกลาง',
                    'current_status' => 'อื่น ๆ',
                    'remarks' => 'อยู่ระหว่างช่วยราชการต่างกระทรวง',
                ],
            ],
            'action_type' => 'conduct',
            'teams' => [0 => ['investigation_method' => 'authority_direct', 'action_start_date' => '2026-11-20']],
        ], 302, '/investigations/save');

        $saved = $this->rows('SELECT personnel_type, other_personnel_type, other_agency_name, current_status, remarks FROM uat_investigation_suspects WHERE dossier_id=1')[0];
        self::assertSame([
            'ข้าราชการสังกัดหน่วยงานอื่น (โปรดระบุ)',
            'ข้าราชการพลเรือนสามัญ',
            'กรมบัญชีกลาง',
            'อื่น ๆ',
            'อยู่ระหว่างช่วยราชการต่างกระทรวง',
        ], array_values($saved));
    }
}
