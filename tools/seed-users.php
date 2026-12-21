<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use App\Command\MigrateCommand;
use App\Domain\Access\AccessRole;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

require dirname(__DIR__).'/vendor/autoload.php';

date_default_timezone_set('Asia/Bangkok');

$dbPath = $argv[1] ?? dirname(__DIR__).'/runtime/disc2-dev.sqlite';
if (!is_file($dbPath)) {
    fwrite(STDERR, "Database file not found: {$dbPath}\nRun `php tools/init.php` first to initialize the synthetic database.\n");
    exit(1);
}
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "Enable the PHP pdo_sqlite extension.\n");
    exit(1);
}

/**
 * Resolve highest-priority primary role for uat_access_assignments.access_role while preserving
 * all roles in uat_user_roles (e.g. User #23 holds both agency_head and executive).
 *
 * @param list<string> $roles
 */
function resolvePrimaryRole(array $roles): string
{
    foreach ([
        AccessRole::Admin->value,
        AccessRole::Executive->value,
        AccessRole::AgencyHead->value,
        AccessRole::DivisionHead->value,
        AccessRole::GroupHead->value,
        AccessRole::CaseOwner->value,
    ] as $priority) {
        if (in_array($priority, $roles, true)) {
            return $priority;
        }
    }
    return AccessRole::CaseOwner->value;
}

/** @var list<array{citizen_id:string,username:string,display_name:string,roles:list<string>,unit_level_1:string,unit_level_2:?string,unit_level_3:?string,unit_level_4:?string}> $users */
$users = [
    // --- ส่วนกลาง / ผู้ดูแลระบบและผู้บริหารระดับสูง (Users #1-#3) ---
    [
        'citizen_id' => '1000000000001',
        'username' => 'admin',
        'display_name' => 'ผู้ดูแลระบบ',
        'roles' => ['admin'],
        'unit_level_1' => 'ส่วนกลาง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1000000000002',
        'username' => 'exec_sec_gov',
        'display_name' => 'เลขานุการผู้ว่าราชการกรุงเทพมหานคร',
        'roles' => ['executive'],
        'unit_level_1' => 'ผู้บริหารระดับสูง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1000000000003',
        'username' => 'exec_asst_perm',
        'display_name' => 'ผู้ช่วยปลัดกรุงเทพมหานคร',
        'roles' => ['executive'],
        'unit_level_1' => 'ผู้บริหารระดับสูง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],

    // --- สำนักการศึกษา (Users #4-#10) ---
    [
        'citizen_id' => '1010000000001',
        'username' => 'edu_dir',
        'display_name' => 'ผู้อำนวยการสำนักการศึกษา',
        'roles' => ['agency_head'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1010000000002',
        'username' => 'edu_dep_dir',
        'display_name' => 'รองผู้อำนวยการสำนักการศึกษา',
        'roles' => ['agency_head'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1010100000001',
        'username' => 'edu_hr_dir',
        'display_name' => 'ผู้อำนวยการสำนักงานการเจ้าหน้าที่ (สำนักการศึกษา)',
        'roles' => ['division_head'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1010101000001',
        'username' => 'edu_rec_dir',
        'display_name' => 'ผู้อำนวยการส่วนการสรรหาและข้อมูลบุคคล',
        'roles' => ['division_head'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนการสรรหาและข้อมูลบุคคล',
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1010101010001',
        'username' => 'edu_disc_head',
        'display_name' => 'หัวหน้ากลุ่มงานวินัยและเสริมสร้างจริยธรรม',
        'roles' => ['group_head'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนการสรรหาและข้อมูลบุคคล',
        'unit_level_4' => 'กลุ่มงานวินัยและเสริมสร้างจริยธรรม',
    ],
    [
        'citizen_id' => '1010101010002',
        'username' => 'edu_law_1',
        'display_name' => 'นิติกร คนที่ 1 (สำนักการศึกษา)',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนการสรรหาและข้อมูลบุคคล',
        'unit_level_4' => 'กลุ่มงานวินัยและเสริมสร้างจริยธรรม',
    ],
    [
        'citizen_id' => '1010101010003',
        'username' => 'edu_law_2',
        'display_name' => 'นิติกร คนที่ 2 (สำนักการศึกษา)',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักการศึกษา',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนการสรรหาและข้อมูลบุคคล',
        'unit_level_4' => 'กลุ่มงานวินัยและเสริมสร้างจริยธรรม',
    ],

    // --- สำนักงานเขตลาดกระบัง (Users #11-#15) ---
    [
        'citizen_id' => '1020000000001',
        'username' => 'lkb_dir',
        'display_name' => 'ผู้อำนวยการเขตลาดกระบัง',
        'roles' => ['agency_head'],
        'unit_level_1' => 'สำนักงานเขตลาดกระบัง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1020000000002',
        'username' => 'lkb_asst_dir',
        'display_name' => 'ผู้ช่วยผู้อำนวยการเขตลาดกระบัง',
        'roles' => ['agency_head'],
        'unit_level_1' => 'สำนักงานเขตลาดกระบัง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1020100000001',
        'username' => 'lkb_admin_head',
        'display_name' => 'หัวหน้าฝ่ายปกครอง (ลาดกระบัง)',
        'roles' => ['group_head'],
        'unit_level_1' => 'สำนักงานเขตลาดกระบัง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => 'ฝ่ายปกครอง',
    ],
    [
        'citizen_id' => '1020100000002',
        'username' => 'lkb_gen_1',
        'display_name' => 'นักจัดการงานทั่วไป (ลาดกระบัง)',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักงานเขตลาดกระบัง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => 'ฝ่ายปกครอง',
    ],
    [
        'citizen_id' => '1020100000003',
        'username' => 'lkb_hr_1',
        'display_name' => 'นักทรัพยากรบุคคล (ลาดกระบัง)',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักงานเขตลาดกระบัง',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => 'ฝ่ายปกครอง',
    ],

    // --- สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร (สำนักงาน ก.ก.) (Users #16-#22) ---
    [
        'citizen_id' => '1030000000001',
        'username' => 'csc_head',
        'display_name' => 'หัวหน้าสำนักงาน ก.ก.',
        'roles' => ['agency_head'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1030000000002',
        'username' => 'csc_asst_head',
        'display_name' => 'ผู้ช่วยหัวหน้าสำนักงาน ก.ก.',
        'roles' => ['agency_head'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1030100000001',
        'username' => 'csc_disc_dir',
        'display_name' => 'ผู้อำนวยการกองวินัยและเสริมสร้างจริยธรรม',
        'roles' => ['division_head'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => 'กองวินัยและเสริมสร้างจริยธรรม',
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1030101000001',
        'username' => 'csc_disc_sec',
        'display_name' => 'ผู้อำนวยการส่วนวินัยและเสริมสร้างจริยธรรม',
        'roles' => ['division_head'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => 'กองวินัยและเสริมสร้างจริยธรรม',
        'unit_level_3' => 'ส่วนวินัยและเสริมสร้างจริยธรรม',
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1030101010001',
        'username' => 'csc_std_head',
        'display_name' => 'หัวหน้ากลุ่มงานมาตรฐานวินัย',
        'roles' => ['group_head'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => 'กองวินัยและเสริมสร้างจริยธรรม',
        'unit_level_3' => 'ส่วนวินัยและเสริมสร้างจริยธรรม',
        'unit_level_4' => 'กลุ่มงานมาตรฐานวินัย',
    ],
    [
        'citizen_id' => '1030101010002',
        'username' => 'csc_law_1',
        'display_name' => 'นิติกร คนที่ 1 (สำนักงาน ก.ก.)',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => 'กองวินัยและเสริมสร้างจริยธรรม',
        'unit_level_3' => 'ส่วนวินัยและเสริมสร้างจริยธรรม',
        'unit_level_4' => 'กลุ่มงานมาตรฐานวินัย',
    ],
    [
        'citizen_id' => '1030101010003',
        'username' => 'csc_law_2',
        'display_name' => 'นิติกร คนที่ 2 (สำนักงาน ก.ก.)',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักงานคณะกรรมการข้าราชการกรุงเทพมหานคร',
        'unit_level_2' => 'กองวินัยและเสริมสร้างจริยธรรม',
        'unit_level_3' => 'ส่วนวินัยและเสริมสร้างจริยธรรม',
        'unit_level_4' => 'กลุ่มงานมาตรฐานวินัย',
    ],

    // --- สำนักปลัดกรุงเทพมหานคร และสำนักงานการเจ้าหน้าที่ (Users #23-#34) ---
    [
        'citizen_id' => '1040000000001',
        'username' => 'ops_perm_sec',
        'display_name' => 'ปลัดกรุงเทพมหานคร',
        'roles' => ['agency_head', 'executive'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => null,
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1040100000001',
        'username' => 'ops_hr_dir',
        'display_name' => 'ผู้อำนวยการสำนักงานการเจ้าหน้าที่ (สำนักปลัดฯ)',
        'roles' => ['division_head'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => null,
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1040101000001',
        'username' => 'ops_disc_sec',
        'display_name' => 'ผู้อำนวยการส่วนวินัยและคดี',
        'roles' => ['division_head'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => null,
    ],
    [
        'citizen_id' => '1040101010001',
        'username' => 'ops_d1_head',
        'display_name' => 'หัวหน้ากลุ่มงานวินัย 1',
        'roles' => ['group_head'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานวินัย 1',
    ],
    [
        'citizen_id' => '1040101010002',
        'username' => 'ops_d1_law_1',
        'display_name' => 'นิติกร (กลุ่มงานวินัย 1) คนที่ 1',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานวินัย 1',
    ],
    [
        'citizen_id' => '1040101010003',
        'username' => 'ops_d1_law_2',
        'display_name' => 'นิติกร (กลุ่มงานวินัย 1) คนที่ 2',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานวินัย 1',
    ],
    [
        'citizen_id' => '1040101020001',
        'username' => 'ops_d2_head',
        'display_name' => 'หัวหน้ากลุ่มงานวินัย 2',
        'roles' => ['group_head'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานวินัย 2',
    ],
    [
        'citizen_id' => '1040101020002',
        'username' => 'ops_d2_law_1',
        'display_name' => 'นิติกร (กลุ่มงานวินัย 2) คนที่ 1',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานวินัย 2',
    ],
    [
        'citizen_id' => '1040101020003',
        'username' => 'ops_d2_law_2',
        'display_name' => 'นิติกร (กลุ่มงานวินัย 2) คนที่ 2',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานวินัย 2',
    ],
    [
        'citizen_id' => '1040101030001',
        'username' => 'ops_case_head',
        'display_name' => 'หัวหน้ากลุ่มงานคดี',
        'roles' => ['group_head'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานคดี',
    ],
    [
        'citizen_id' => '1040101030002',
        'username' => 'ops_case_law_1',
        'display_name' => 'นิติกร (กลุ่มงานคดี) คนที่ 1',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานคดี',
    ],
    [
        'citizen_id' => '1040101030003',
        'username' => 'ops_case_law_2',
        'display_name' => 'นิติกร (กลุ่มงานคดี) คนที่ 2',
        'roles' => ['case_owner'],
        'unit_level_1' => 'สำนักปลัดกรุงเทพมหานคร',
        'unit_level_2' => 'สำนักงานการเจ้าหน้าที่',
        'unit_level_3' => 'ส่วนวินัยและคดี',
        'unit_level_4' => 'กลุ่มงานคดี',
    ],
];

try {
    $pdo = new PDO('sqlite:'.$dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec('PRAGMA foreign_keys=ON');

    // Ensure all pending migrations (including 012_rbac_multirole_and_unit_level4) are applied first.
    $migrationOutput = new BufferedOutput();
    $migration = new MigrateCommand($pdo, dirname(__DIR__).'/migrations');
    if ($migration->run(new ArrayInput([]), $migrationOutput) !== 0) {
        throw new RuntimeException("Migration failed:\n".$migrationOutput->fetch());
    }
    unset($migration);

    $defaultPasswordHash = password_hash('Bma@2569', PASSWORD_DEFAULT);

    $findUser = $pdo->prepare('SELECT id FROM users WHERE citizen_id = ? OR username = ? LIMIT 1');
    $insertUser = $pdo->prepare('INSERT INTO users(citizen_id, username, name, password_hash, role) VALUES(?,?,?,?,?)');
    $updateUser = $pdo->prepare('UPDATE users SET citizen_id = ?, username = ?, name = ?, password_hash = ?, role = ? WHERE id = ?');

    $upsertAssignment = $pdo->prepare(
        'INSERT INTO uat_access_assignments(
            bma_personal_id, display_name, access_role,
            unit_level1, unit_level2, unit_level3, unit_level4, active, updated_at
         ) VALUES(?,?,?,?,?,?,?,1,CURRENT_TIMESTAMP)
         ON CONFLICT(bma_personal_id) DO UPDATE SET
            display_name = excluded.display_name,
            access_role  = excluded.access_role,
            unit_level1  = excluded.unit_level1,
            unit_level2  = excluded.unit_level2,
            unit_level3  = excluded.unit_level3,
            unit_level4  = excluded.unit_level4,
            active       = 1,
            updated_at   = CURRENT_TIMESTAMP'
    );

    $clearUserRoles = $pdo->prepare('DELETE FROM uat_user_roles WHERE bma_personal_id = ?');
    $insertUserRole = $pdo->prepare('INSERT OR IGNORE INTO uat_user_roles(bma_personal_id, access_role) VALUES(?,?)');

    $upsertUnits = $pdo->prepare(
        'INSERT INTO user_unit_assignments(
            bma_personal_id, bma_email, unit_level1, unit_level2, unit_level3, unit_level4
         ) VALUES(?,?,?,?,?,?)
         ON CONFLICT(bma_personal_id) DO UPDATE SET
            bma_email   = excluded.bma_email,
            unit_level1 = excluded.unit_level1,
            unit_level2 = excluded.unit_level2,
            unit_level3 = excluded.unit_level3,
            unit_level4 = excluded.unit_level4'
    );

    $inserted = 0;
    $updated = 0;

    $pdo->exec('BEGIN IMMEDIATE');
    try {
        foreach ($users as $u) {
            $citizenId = $u['citizen_id'];
            $username = $u['username'];
            $displayName = $u['display_name'];
            $roles = $u['roles'];
            $primaryRole = resolvePrimaryRole($roles);
            $localRole = in_array(AccessRole::Admin->value, $roles, true) ? 'admin' : 'user';
            $u1 = (string)($u['unit_level_1'] ?? '');
            $u2 = (string)($u['unit_level_2'] ?? '');
            $u3 = (string)($u['unit_level_3'] ?? '');
            $u4 = (string)($u['unit_level_4'] ?? '');

            $findUser->execute([$citizenId, $username]);
            $existingId = $findUser->fetchColumn();
            if ($existingId !== false) {
                $updateUser->execute([$citizenId, $username, $displayName, $defaultPasswordHash, $localRole, (int)$existingId]);
                ++$updated;
            } else {
                $insertUser->execute([$citizenId, $username, $displayName, $defaultPasswordHash, $localRole]);
                ++$inserted;
            }

            $upsertAssignment->execute([$citizenId, $displayName, $primaryRole, $u1, $u2, $u3, $u4]);

            $clearUserRoles->execute([$citizenId]);
            foreach ($roles as $roleCode) {
                $insertUserRole->execute([$citizenId, $roleCode]);
            }

            $upsertUnits->execute([$citizenId, $username.'@bangkok.go.th', $u1, $u2, $u3, $u4]);
        }

        if ($pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('SQLite foreign-key check failed after seeding.');
        }
        if ($pdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException('SQLite integrity check failed after seeding.');
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
        }
        throw $e;
    }

    echo sprintf(
        "Seeded %d mock users (%d inserted, %d updated) in %s (default password: Bma@2569).\n",
        count($users),
        $inserted,
        $updated,
        $dbPath,
    );
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: '.$e->getMessage().PHP_EOL);
    exit(1);
}
