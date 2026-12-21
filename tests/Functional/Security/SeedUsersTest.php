<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Domain\Access\AccessRole;
use App\Infrastructure\Persistence\Repository\CaseRepository;
use App\Kernel;
use App\Security\UserProvider;
use App\Tests\Integration\SyntheticDatabaseTestCase;
use PDO;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class SeedUsersTest extends SyntheticDatabaseTestCase
{
    public function testSeedScriptIsIdempotentAndEnforcesMultiRoleAndFourLevelRbac(): void
    {
        $this->copiedFixture();

        // Run seed script twice to prove idempotency.
        $first = $this->runSeedScript();
        self::assertSame(0, $first['code'], $first['output']);
        self::assertStringContainsString('Seeded 34 mock users (34 inserted, 0 updated)', $first['output']);

        $second = $this->runSeedScript();
        self::assertSame(0, $second['code'], $second['output']);
        self::assertStringContainsString('Seeded 34 mock users (0 inserted, 34 updated)', $second['output']);

        $db = new PDO('sqlite:'.$this->path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $db->exec('PRAGMA foreign_keys=ON');

        // 34 seeded users + 3 legacy demo accounts = 37 total users; zero duplicate citizen_ids or usernames.
        self::assertSame(34, (int)$db->query("SELECT COUNT(*) FROM users WHERE citizen_id <> ''")->fetchColumn());
        self::assertSame(37, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        self::assertSame(34, (int)$db->query('SELECT COUNT(*) FROM user_unit_assignments')->fetchColumn());
        self::assertSame(37, (int)$db->query('SELECT COUNT(*) FROM uat_access_assignments')->fetchColumn());

        // Every seeded user password verifies against Bma@2569.
        foreach ($db->query("SELECT username, password_hash FROM users WHERE citizen_id <> ''") as $row) {
            self::assertTrue(password_verify('Bma@2569', (string)$row['password_hash']), (string)$row['username']);
        }

        // User #23 (ปลัดกรุงเทพมหานคร) holds both agency_head and executive roles under สำนักปลัดกรุงเทพมหานคร.
        $permRoles = $db->query("SELECT access_role FROM uat_user_roles WHERE bma_personal_id='1040000000001' ORDER BY access_role")
            ->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['agency_head', 'executive'], $permRoles);

        // Seed 6 synthetic cases across agencies, divisions, sections, and groups (including colliding division/group names).
        $db->exec("DELETE FROM cases");
        $insertCase = $db->prepare('INSERT INTO cases(id, เลขที่สำนวน, หน่วยงานต้นเรื่อง, unit_level1, submitted_by_id) VALUES(?,?,?,?,?)');
        $insertMeta = $db->prepare('INSERT INTO uat_case_meta(case_id, responsible_unit, unit_level1, unit_level2, unit_level3, unit_level4) VALUES(?,?,?,?,?,?)');

        $fixtureCases = [
            [101, 'OPS-D1-01', 'สำนักปลัดกรุงเทพมหานคร', 'สำนักงานการเจ้าหน้าที่', 'ส่วนวินัยและคดี', 'กลุ่มงานวินัย 1', '1040101010002'],
            [102, 'OPS-D2-01', 'สำนักปลัดกรุงเทพมหานคร', 'สำนักงานการเจ้าหน้าที่', 'ส่วนวินัยและคดี', 'กลุ่มงานวินัย 2', '1040101020002'],
            [103, 'OPS-OTHER-SEC', 'สำนักปลัดกรุงเทพมหานคร', 'สำนักงานการเจ้าหน้าที่', 'ส่วนบริหารงานบุคคล', 'กลุ่มงานทะเบียนประวัติ', '1040101030002'],
            [104, 'EDU-DISC-01', 'สำนักการศึกษา', 'สำนักงานการเจ้าหน้าที่', 'ส่วนการสรรหาและข้อมูลบุคคล', 'กลุ่มงานวินัยและเสริมสร้างจริยธรรม', '1010101010002'],
            [105, 'LKB-ADMIN-01', 'สำนักงานเขตลาดกระบัง', '', '', 'ฝ่ายปกครอง', '1020100000002'],
            [106, 'DUSIT-ADMIN-01', 'สำนักงานเขตดุสิต', '', '', 'ฝ่ายปกครอง', '9999999999999'],
            [107, 'CSC-STD-01', 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร', 'กองวินัยและเสริมสร้างจริยธรรม', 'ส่วนวินัยและเสริมสร้างจริยธรรม', 'กลุ่มงานมาตรฐานวินัย', '1030101010002'],
        ];
        foreach ($fixtureCases as [$id, $code, $u1, $u2, $u3, $u4, $owner]) {
            $insertCase->execute([$id, $code, $u1, $u1, $owner]);
            $insertMeta->execute([$id, $u1, $u1, $u2, $u3, $u4]);
        }

        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $services = $kernel->getContainer()->get('test.service_container');
            $services->set(PDO::class, $db);
            /** @var UserProvider $provider */
            $provider = $services->get(UserProvider::class);
            /** @var CaseRepository $cases */
            $cases = $services->get(CaseRepository::class);

            $visibleCodesFor = static function (string $username) use ($db, $provider, $cases): array {
                $stmt = $db->prepare("SELECT id,username,name,role,password_hash,COALESCE(citizen_id,'') AS citizen_id FROM users WHERE username=?");
                $stmt->execute([$username]);
                $user = $provider->fromLocal($stmt->fetch());
                $rows = $cases->visibleTo($user->scope);
                $codes = array_column($rows, 'เลขที่สำนวน');
                sort($codes);
                return [$user, $codes];
            };

            // User #23 (ปลัดกรุงเทพมหานคร): multi-role agency_head + executive -> sees ALL 7 cases system-wide.
            [$permSec, $permVisible] = $visibleCodesFor('ops_perm_sec');
            self::assertTrue($permSec->scope->hasRole(AccessRole::AgencyHead));
            self::assertTrue($permSec->scope->hasRole(AccessRole::Executive));
            self::assertSame('สำนักปลัดกรุงเทพมหานคร', $permSec->scope->unit);
            self::assertSame(['CSC-STD-01', 'DUSIT-ADMIN-01', 'EDU-DISC-01', 'LKB-ADMIN-01', 'OPS-D1-01', 'OPS-D2-01', 'OPS-OTHER-SEC'], $permVisible);

            // Executive sees all 7 cases.
            [, $execVisible] = $visibleCodesFor('exec_sec_gov');
            self::assertSame(['CSC-STD-01', 'DUSIT-ADMIN-01', 'EDU-DISC-01', 'LKB-ADMIN-01', 'OPS-D1-01', 'OPS-D2-01', 'OPS-OTHER-SEC'], $execVisible);

            // Admin sees own cases only (none here), and canAdminister().
            [$adminUser, $adminVisible] = $visibleCodesFor('admin');
            self::assertTrue($adminUser->scope->canAdminister());
            self::assertSame([], $adminVisible);

            // Agency heads see only their own agency (UnitLevel1).
            self::assertSame(['EDU-DISC-01'], $visibleCodesFor('edu_dir')[1]);
            self::assertSame(['LKB-ADMIN-01'], $visibleCodesFor('lkb_dir')[1]);
            self::assertSame(['CSC-STD-01'], $visibleCodesFor('csc_head')[1]);

            // Division Head L1 (สำนักงาน/กอง) filters by unit_level2 within unit_level1 — no cross-agency leakage on 'สำนักงานการเจ้าหน้าที่'.
            self::assertSame(['OPS-D1-01', 'OPS-D2-01', 'OPS-OTHER-SEC'], $visibleCodesFor('ops_hr_dir')[1]);
            self::assertSame(['EDU-DISC-01'], $visibleCodesFor('edu_hr_dir')[1]);
            self::assertSame(['CSC-STD-01'], $visibleCodesFor('csc_disc_dir')[1]);

            // Division Head L2 (ส่วน) filters by unit_level3 — excludes OPS-OTHER-SEC from another section.
            self::assertSame(['OPS-D1-01', 'OPS-D2-01'], $visibleCodesFor('ops_disc_sec')[1]);
            self::assertSame(['EDU-DISC-01'], $visibleCodesFor('edu_rec_dir')[1]);
            self::assertSame(['CSC-STD-01'], $visibleCodesFor('csc_disc_sec')[1]);

            // Group Head (ฝ่าย/กลุ่มงาน) filters by unit_level4 — isolates groups within same section & district groups across districts.
            self::assertSame(['OPS-D1-01'], $visibleCodesFor('ops_d1_head')[1]);
            self::assertSame(['OPS-D2-01'], $visibleCodesFor('ops_d2_head')[1]);
            self::assertSame(['LKB-ADMIN-01'], $visibleCodesFor('lkb_admin_head')[1]);
            self::assertSame(['CSC-STD-01'], $visibleCodesFor('csc_std_head')[1]);

            // Case owners see only their own created cases.
            self::assertSame(['OPS-D1-01'], $visibleCodesFor('ops_d1_law_1')[1]);
            self::assertSame([], $visibleCodesFor('ops_d1_law_2')[1]);
            self::assertSame(['LKB-ADMIN-01'], $visibleCodesFor('lkb_gen_1')[1]);
            self::assertSame([], $visibleCodesFor('lkb_hr_1')[1]);

            // End-to-end HTTP login test for User #23 (ops_perm_sec) and admin via /login.php with Bma@2569.
            $client = new KernelBrowser($kernel, ['HTTP_USER_AGENT' => 'SeedUsersTest', 'REMOTE_ADDR' => '192.0.2.50']);
            $client->disableReboot();

            $loginPage = $client->request('GET', '/login.php');
            self::assertSame(200, $client->getResponse()->getStatusCode());
            $csrf = $loginPage->filter('input[name="csrf"]')->first()->attr('value');
            $client->request('POST', '/login.php', [
                'csrf' => $csrf,
                'username' => 'ops_perm_sec',
                'password' => 'Bma@2569',
            ]);
            self::assertSame(302, $client->getResponse()->getStatusCode());

            $index = $client->request('GET', '/index.php');
            self::assertSame(200, $client->getResponse()->getStatusCode());
            foreach (['OPS-D1-01', 'EDU-DISC-01', 'LKB-ADMIN-01', 'CSC-STD-01', 'DUSIT-ADMIN-01'] as $caseCode) {
                self::assertStringContainsString($caseCode, $index->text());
            }

            // Admin can log in and view /roles.php showing User #23 with both roles.
            $logoutCsrf = $client->request('GET', '/logout.php')->filter('input[name="csrf"]')->attr('value');
            $client->request('POST', '/logout.php', ['csrf' => $logoutCsrf]);

            $adminLoginCsrf = $client->request('GET', '/login.php')->filter('input[name="csrf"]')->first()->attr('value');
            $client->request('POST', '/login.php', [
                'csrf' => $adminLoginCsrf,
                'username' => 'admin',
                'password' => 'Bma@2569',
            ]);
            self::assertSame(302, $client->getResponse()->getStatusCode());

            $rolesPage = $client->request('GET', '/roles.php');
            self::assertSame(200, $client->getResponse()->getStatusCode());
            $permRow = $rolesPage->filter('tr[data-role-row][data-personal-id="1040000000001"]');
            self::assertCount(1, $permRow);
            self::assertStringContainsString('ปลัดกรุงเทพมหานคร', $permRow->text());
            self::assertStringContainsString('agency_head', $permRow->text());
            self::assertStringContainsString('executive', $permRow->text());
        } finally {
            $kernel->shutdown();
        }
    }

    /** @return array{code: int, output: string} */
    private function runSeedScript(): array
    {
        $process = proc_open(
            [PHP_BINARY, $this->root.'/tools/seed-users.php', $this->path],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->root,
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        return ['code' => $code, 'output' => (string)$output];
    }
}
