<?php

declare(strict_types=1);

namespace App\Tests\Functional\Write;

final class RoleWriteTest extends WriteTestCase
{
    public function testRolesPageRendersSixOptionsMinimalFormHelperNoteAndFilter(): void
    {
        $this->login('demo-admin');
        $page = $this->client->request('GET', '/roles.php');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $expectedOptions = [
            'admin' => 'ผู้ดูแลระบบ',
            'executive' => 'ผู้บริหารระดับสูง',
            'agency_head' => 'หัวหน้าหน่วยงาน',
            'division_head' => 'หัวหน้าส่วนราชการ',
            'group_head' => 'หัวหน้าฝ่าย/กลุ่มงาน',
            'case_owner' => 'นิติกรเจ้าของสำนวน / เจ้าของสำนวน',
        ];

        $formOptions = [];
        foreach ($page->filter('select[name="access_role"]')->first()->filter('option') as $opt) {
            $formOptions[$opt->getAttribute('value')] = trim($opt->textContent);
        }
        self::assertSame($expectedOptions, $formOptions);

        $filterOptions = [];
        foreach ($page->filter('#roles-filter-role option') as $opt) {
            $filterOptions[$opt->getAttribute('value')] = trim($opt->textContent);
        }
        self::assertSame(['' => 'ทุก Role'] + $expectedOptions, $filterOptions);

        // Minimal form: NO manual unit inputs in add/update form or inline edit rows
        self::assertCount(0, $page->filter('input[name="unit_level1"], input[name="unit_level2"], input[name="unit_level3"]'));

        // Helper note below the Role dropdown
        self::assertStringContainsString(
            'ผู้ใช้ทุกคนมีสิทธิ์สร้างและแก้ไขสำนวนของตนเอง (case_owner) บทบาทที่เลือกจะกำหนดสิทธิ์การดูข้อมูลเพิ่มเติมหรือการจัดการระบบ',
            $page->filter('#role-additive-help')->text()
        );

        // Last active admin (demo-admin, id=1) has disabled toggle & delete buttons in UI
        $adminRow = $page->filter('tr[data-role-row][data-personal-id="1"]');
        self::assertCount(1, $adminRow);
        self::assertTrue($adminRow->filter('form[data-role-toggle-form] button')->getNode(0)->hasAttribute('disabled'));
        self::assertTrue($adminRow->filter('form[data-role-delete-form] button')->getNode(0)->hasAttribute('disabled'));
    }

    public function testAdminUpsertsAndDeactivatesWithScopedAudit(): void
    {
        $this->login('demo-admin');
        $fields = ['personal_id'=>' synthetic ','display_name'=>'Role user','access_role'=>'agency_head'];
        $target = '/roles.php?saved=1';
        self::assertSame($target, $this->post($fields + ['active'=>'on'], 302, '/roles.php')->headers->get('Location'));
        self::assertSame(['Role user','agency_head',1], array_values($this->rows("SELECT display_name,access_role,active FROM uat_access_assignments WHERE bma_personal_id='synthetic'")[0]));
        self::assertSame($target, $this->post(['access_role'=>'division_head'] + $fields, 302, '/roles.php')->headers->get('Location'));
        self::assertSame([['access_role'=>'division_head','active'=>0]], $this->rows("SELECT access_role,active FROM uat_access_assignments WHERE bma_personal_id='synthetic'"));
        $details = array_map(static fn (array $row) => json_decode($row['detail'], true, flags: JSON_THROW_ON_ERROR),
            $this->rows('SELECT detail FROM uat_audit_log ORDER BY id'));
        self::assertSame([
            ['personal_id'=>'synthetic', 'role'=>'agency_head', 'active'=>true],
            ['personal_id'=>'synthetic', 'role'=>'division_head', 'active'=>false],
        ], $details);
        self::assertSame([[null,'1','assign_role'],[null,'1','assign_role']], array_map('array_values', $this->rows('SELECT case_id,actor_id,action FROM uat_audit_log ORDER BY id')));
    }

    public function testSafetyGuardBlocksDisablingDemotingOrDeletingLastActiveAdmin(): void
    {
        $this->login('demo-admin');
        $state = $this->state();

        // Attempt to disable the last active admin (personal_id=1)
        $res = $this->post([
            'action' => 'toggle_active',
            'personal_id' => '1',
            'display_name' => 'ผู้ดูแลระบบสมมติ',
            'access_role' => 'admin',
        ], 302, '/roles.php');
        self::assertSame('/roles.php?error=last_admin', $res->headers->get('Location'));
        self::assertSame($state, $this->state());

        // Attempt to demote the last active admin to case_owner
        $res = $this->post([
            'personal_id' => '1',
            'display_name' => 'ผู้ดูแลระบบสมมติ',
            'access_role' => 'case_owner',
            'active' => '1',
        ], 302, '/roles.php');
        self::assertSame('/roles.php?error=last_admin', $res->headers->get('Location'));
        self::assertSame($state, $this->state());

        // Attempt to delete the last active admin
        $res = $this->post([
            'action' => 'delete',
            'personal_id' => '1',
        ], 302, '/roles.php');
        self::assertSame('/roles.php?error=last_admin', $res->headers->get('Location'));
        self::assertSame($state, $this->state());

        // Verify error notice renders cleanly
        $errorPage = $this->client->request('GET', '/roles.php?error=last_admin');
        self::assertStringContainsString('ไม่สามารถปิดใช้งาน ปรับลดบทบาท หรือลบผู้ดูแลระบบ (admin) ที่ใช้งานอยู่คนสุดท้ายของระบบได้', $errorPage->text());

        // Once a second active admin exists, disabling or deleting the second admin IS allowed
        $this->post([
            'personal_id' => 'second-admin',
            'display_name' => 'ผู้ดูแลระบบคนที่สอง',
            'access_role' => 'admin',
            'active' => '1',
        ], 302, '/roles.php');
        self::assertSame('/roles.php?saved=1', $this->post([
            'action' => 'toggle_active',
            'personal_id' => 'second-admin',
            'display_name' => 'ผู้ดูแลระบบคนที่สอง',
            'access_role' => 'admin',
        ], 302, '/roles.php')->headers->get('Location'));
        self::assertSame(0, (int)$this->rows("SELECT active FROM uat_access_assignments WHERE bma_personal_id='second-admin'")[0]['active']);

        // Deleting the inactive second admin succeeds, while deleting the remaining active admin is still blocked
        self::assertSame('/roles.php?deleted=1', $this->post(['action' => 'delete', 'personal_id' => 'second-admin'], 302, '/roles.php')->headers->get('Location'));
        self::assertSame('/roles.php?error=last_admin', $this->post(['action' => 'delete', 'personal_id' => '1'], 302, '/roles.php')->headers->get('Location'));
    }

    public function testRoleWritesCheckAdministratorBeforeCsrf(): void
    {
        $fields = ['personal_id'=>'synthetic', 'access_role'=>'agency_head'];
        $state = $this->state();
        foreach (['demo-owner'=>403, 'demo-admin'=>419] as $actor=>$expected) {
            $this->login($actor);
            foreach ([[], ['csrf'=>'expired']] as $token) {
                $this->client->request('POST', '/roles.php', $fields + $token);
                self::assertSame($expected, $this->client->getResponse()->getStatusCode(), $actor);
                self::assertSame($state, $this->state());
            }
        }
    }

    public function testInvalidForbiddenExpiredAndFailedAuditKeepAssignment(): void
    {
        $fields = ['personal_id'=>'synthetic','access_role'=>'agency_head'];
        $this->login('demo-admin');
        $state = $this->state();
        foreach ([['access_role'=>'unit_head'],['access_role'=>' agency_head '],['personal_id'=>' ']] as $invalid) {
            self::assertSame('/roles.php?saved=1', $this->post($invalid + $fields, 302, '/roles.php')->headers->get('Location'));
        }
        $this->post($fields + ['csrf'=>'expired'], 419, '/roles.php');
        $this->failAudit();
        $this->post($fields, 500, '/roles.php');
        $this->login('demo-owner');
        $this->post($fields, 403, '/roles.php');
        self::assertSame($state, $this->state());
    }

    public function testTableInlineEditToggleAndDeleteManageAssignmentsWithAudit(): void
    {
        $this->login('demo-admin');
        $page = $this->client->request('GET', '/roles.php?edit=2');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $page->filter('#roles-table th:contains("จัดการ")'));
        $displayRow = $page->filter('tr[data-role-row][data-personal-id="2"]');
        $rowKey = $displayRow->attr('data-role-row');
        self::assertTrue($displayRow->getNode(0)->hasAttribute('hidden'));
        $editRow = $page->filter('tr[data-role-edit-row="'.$rowKey.'"]');
        self::assertFalse($editRow->getNode(0)->hasAttribute('hidden'));
        self::assertCount(1, $displayRow->filter('button.icon-action-btn[data-role-view="'.$rowKey.'"] svg'));
        self::assertCount(1, $displayRow->filter('a.icon-action-btn[data-role-edit="'.$rowKey.'"] svg'));
        $modal = $page->filter('#role-viewer-modal');
        self::assertCount(1, $modal);
        $modalDetails = json_decode((string)$modal->attr('data-role-details'), true, flags: JSON_THROW_ON_ERROR);
        $byRowKey = array_column($modalDetails, null, 'row_key');
        self::assertSame('2', $byRowKey[$rowKey]['personal_id']);
        self::assertSame('นิติกรเจ้าของสำนวน / เจ้าของสำนวน', $byRowKey[$rowKey]['role_label']);

        // Inline edit form submission updates fields directly from the table without manual unit inputs.
        $editForm = $page->filter('button[form="role-edit-form-'.$rowKey.'"]')->form([
            'display_name' => 'Updated Owner',
            'access_role' => 'agency_head',
            'active' => '1',
        ]);
        $this->client->submit($editForm);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('/roles.php?saved=1', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(
            ['Updated Owner', 'agency_head', 1],
            array_values($this->rows("SELECT display_name,access_role,active FROM uat_access_assignments WHERE bma_personal_id='2'")[0]),
        );

        // Quick toggle in the table deactivates and preserves all other fields.
        $afterEdit = $this->client->request('GET', '/roles.php?saved=1');
        self::assertStringContainsString('บันทึกสิทธิ์ผู้ใช้งานเรียบร้อยแล้ว', $afterEdit->text());
        $toggleButton = $afterEdit->filter('tr[data-role-row][data-personal-id="2"] form[data-role-toggle-form] button.icon-action-btn');
        self::assertSame('ปิดใช้งานสิทธิ์นี้', $toggleButton->attr('title'));
        $this->client->submit($toggleButton->form());
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            ['Updated Owner', 'agency_head', 0],
            array_values($this->rows("SELECT display_name,access_role,active FROM uat_access_assignments WHERE bma_personal_id='2'")[0]),
        );

        // Quick toggle re-activates from the table.
        $afterDisable = $this->client->request('GET', '/roles.php');
        $enableButton = $afterDisable->filter('tr[data-role-row][data-personal-id="2"] form[data-role-toggle-form] button.icon-action-btn');
        self::assertSame('เปิดใช้งานสิทธิ์นี้', $enableButton->attr('title'));
        $this->client->submit($enableButton->form());
        self::assertSame(1, (int)$this->rows("SELECT active FROM uat_access_assignments WHERE bma_personal_id='2'")[0]['active']);

        // Delete button in the table removes the assignment and records delete_role audit.
        $beforeDelete = $this->client->request('GET', '/roles.php');
        $deleteButton = $beforeDelete->filter('tr[data-role-row][data-personal-id="2"] form[data-role-delete-form] button.icon-action-btn');
        self::assertSame('ลบสิทธิ์ผู้ใช้นี้', $deleteButton->attr('title'));
        $this->client->submit($deleteButton->form());
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('/roles.php?deleted=1', $this->client->getResponse()->headers->get('Location'));
        self::assertSame([], $this->rows("SELECT * FROM uat_access_assignments WHERE bma_personal_id='2'"));

        $afterDelete = $this->client->request('GET', '/roles.php?deleted=1');
        self::assertStringContainsString('ลบรายการสิทธิ์ผู้ใช้งานเรียบร้อยแล้ว', $afterDelete->text());

        $audits = $this->rows('SELECT case_id,actor_id,action,detail FROM uat_audit_log ORDER BY id');
        $last = end($audits);
        self::assertSame([null, '1', 'delete_role'], [$last['case_id'], $last['actor_id'], $last['action']]);
        self::assertSame(
            ['personal_id' => '2', 'role' => 'agency_head', 'active' => true],
            json_decode($last['detail'], true, flags: JSON_THROW_ON_ERROR),
        );

        // Verify immutable role_audit_logs recorded UPDATE, TOGGLE_ACTIVE (off & on), and DELETE with actor snapshot.
        $roleLogs = $this->rows('SELECT target_citizen_id,target_display_name,action,old_role,new_role,old_is_active,new_is_active,actor_citizen_id,actor_name FROM role_audit_logs ORDER BY id');
        self::assertSame([
            [
                'target_citizen_id' => '2',
                'target_display_name' => 'Updated Owner',
                'action' => 'UPDATE',
                'old_role' => 'case_owner',
                'new_role' => 'agency_head',
                'old_is_active' => 1,
                'new_is_active' => 1,
                'actor_citizen_id' => '1',
                'actor_name' => 'ผู้ดูแลระบบสมมติ',
            ],
            [
                'target_citizen_id' => '2',
                'target_display_name' => 'Updated Owner',
                'action' => 'TOGGLE_ACTIVE',
                'old_role' => 'agency_head',
                'new_role' => 'agency_head',
                'old_is_active' => 1,
                'new_is_active' => 0,
                'actor_citizen_id' => '1',
                'actor_name' => 'ผู้ดูแลระบบสมมติ',
            ],
            [
                'target_citizen_id' => '2',
                'target_display_name' => 'Updated Owner',
                'action' => 'TOGGLE_ACTIVE',
                'old_role' => 'agency_head',
                'new_role' => 'agency_head',
                'old_is_active' => 0,
                'new_is_active' => 1,
                'actor_citizen_id' => '1',
                'actor_name' => 'ผู้ดูแลระบบสมมติ',
            ],
            [
                'target_citizen_id' => '2',
                'target_display_name' => 'Updated Owner',
                'action' => 'DELETE',
                'old_role' => 'agency_head',
                'new_role' => null,
                'old_is_active' => 1,
                'new_is_active' => null,
                'actor_citizen_id' => '1',
                'actor_name' => 'ผู้ดูแลระบบสมมติ',
            ],
        ], $roleLogs);

        // Verify UI renders the แก้ไขล่าสุด column and read-only ประวัติการกำหนดสิทธิ์ table.
        self::assertCount(1, $afterEdit->filter('#roles-table th:contains("แก้ไขล่าสุด")'));
        $lastModCell = $afterEdit->filter('tr[data-role-row][data-personal-id="2"] td.role-last-modified');
        self::assertMatchesRegularExpression('/\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/', $lastModCell->text());
        self::assertStringContainsString('โดย ผู้ดูแลระบบสมมติ', $lastModCell->text());

        $auditCard = $afterDelete->filter('#role-audit-logs-card');
        self::assertCount(1, $auditCard);
        self::assertCount(0, $auditCard->filter('form, button, input, select'));
        self::assertCount(4, $auditCard->filter('#role-audit-logs-table tbody tr'));
        self::assertStringContainsString('case_owner → agency_head', $auditCard->text());
        self::assertStringContainsString('ใช้งาน → ปิด', $auditCard->text());
        self::assertStringContainsString('ปิด → ใช้งาน', $auditCard->text());
        self::assertStringContainsString('ผู้ดูแลระบบสมมติ', $auditCard->text());
    }

    public function testRoleAuditLogsTrackCreateAndEnforceImmutability(): void
    {
        $this->login('demo-admin');
        $this->post([
            'personal_id' => '1100200300405',
            'display_name' => 'เจ้าหน้าที่ใหม่',
            'access_role' => 'group_head',
            'active' => 'on',
        ], 302, '/roles.php');

        $rows = $this->rows("SELECT target_citizen_id,target_display_name,action,old_role,new_role,old_is_active,new_is_active,actor_citizen_id,actor_name FROM role_audit_logs WHERE target_citizen_id='1100200300405'");
        self::assertSame([[
            'target_citizen_id' => '1100200300405',
            'target_display_name' => 'เจ้าหน้าที่ใหม่',
            'action' => 'CREATE',
            'old_role' => null,
            'new_role' => 'group_head',
            'old_is_active' => null,
            'new_is_active' => 1,
            'actor_citizen_id' => '1',
            'actor_name' => 'ผู้ดูแลระบบสมมติ',
        ]], $rows);

        $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        foreach ([
            "UPDATE role_audit_logs SET action='UPDATE' WHERE target_citizen_id='1100200300405'",
            "DELETE FROM role_audit_logs WHERE target_citizen_id='1100200300405'",
        ] as $sql) {
            $blocked = false;
            try {
                $this->db->exec($sql);
            } catch (\PDOException $e) {
                $blocked = str_contains($e->getMessage(), 'role_audit_logs is immutable');
            }
            self::assertTrue($blocked, $sql);
        }
    }

    public function testDeleteGuardsInvalidForbiddenExpiredAndFailedAudit(): void
    {
        $this->login('demo-admin');
        $state = $this->state();
        foreach ([' ', 'missing-id'] as $id) {
            self::assertSame('/roles.php', $this->post(['action' => 'delete', 'personal_id' => $id], 302, '/roles.php')->headers->get('Location'));
        }
        $this->post(['action' => 'delete', 'personal_id' => '2', 'csrf' => 'expired'], 419, '/roles.php');
        $this->failAudit();
        $this->post(['action' => 'delete', 'personal_id' => '2'], 500, '/roles.php');
        $this->login('demo-owner');
        foreach ([[], ['csrf' => 'expired']] as $token) {
            $this->client->request('POST', '/roles.php', ['action' => 'delete', 'personal_id' => '2'] + $token);
            self::assertSame(403, $this->client->getResponse()->getStatusCode());
        }
        self::assertSame($state, $this->state());
    }
}
