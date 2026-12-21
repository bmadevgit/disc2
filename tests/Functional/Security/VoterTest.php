<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Domain\Access\AccessAssignment;
use App\Domain\Access\AccessRole;
use App\Domain\Access\CaseScope;
use App\Kernel;
use App\Security\User;
use App\Tests\Integration\SyntheticDatabaseTestCase;
use PDO;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class VoterTest extends SyntheticDatabaseTestCase
{
    public function testSymfonyDecisionsForEveryAdditiveRoleAndCase(): void
    {
        $this->copiedFixture();
        $db = new PDO('sqlite:'.$this->path, options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec("UPDATE cases SET submitted_by_id='owner' WHERE id=1;
            UPDATE uat_case_meta SET unit_level1='A',unit_level2='D1',unit_level3='S1',unit_level4='G1' WHERE case_id=1;
            INSERT INTO cases(id,submitted_by_id) VALUES(2,'other'),(3,'other'),(4,'admin');
            INSERT INTO uat_case_meta(case_id,unit_level1,unit_level2,unit_level3,unit_level4) VALUES
            (2,'A','D1','S2','G2'),(3,'A','D2','S3','G3'),(4,'B','D9','S9','G9')");
        $kernel = new Kernel('test', true);
        $kernel->boot();
        try {
            $services = $kernel->getContainer()->get('test.service_container');
            $services->set(PDO::class, $db);
            $tokens = $services->get('security.token_storage');
            $checker = $services->get('security.authorization_checker');

            // id, roles, session[u1,u2,u3,u4], readable, writable, create, dashboard, admin
            $rows = [
                [null, [], ['', '', '', ''], [], [], false, false, false],
                ['admin', ['admin'], ['A', 'D1', 'S1', 'G1'], [4], [4], true, true, true],
                ['super', [], ['A', 'D1', 'S1', 'G1'], [], [], true, true, true],
                ['exec', ['executive'], ['A', 'D1', 'S1', 'G1'], [1, 2, 3, 4], [], true, true, false],
                ['perm_sec', ['agency_head', 'executive'], ['A', '', '', ''], [1, 2, 3, 4], [], true, true, false],
                ['agency', ['agency_head'], ['A', '', '', ''], [1, 2, 3], [], true, true, false],
                ['div1', ['division_head'], ['A', 'D1', '', ''], [1, 2], [], true, true, false],
                ['div2', ['division_head'], ['A', 'D1', 'S1', ''], [1], [], true, true, false],
                ['grp', ['group_head'], ['A', 'D1', 'S1', 'G1'], [1], [], true, true, false],
                ['owner', ['case_owner'], ['B', 'D9', 'S9', 'G9'], [1], [1], true, false, false],
                ['other', ['case_owner'], ['A', 'D1', 'S1', 'G1'], [2, 3], [2, 3], true, false, false],
                ['unassigned', [], ['', '', '', ''], [], [], true, false, false],
            ];

            foreach ($rows as [$id, $roles, $units, $readable, $writable, $create, $dashboard, $admin]) {
                $roleEnums = array_map(static fn (string $r): AccessRole => AccessRole::from($r), $roles);
                $assignment = $roleEnums !== [] ? new AccessAssignment($id, $roleEnums[0], roles: $roleEnums) : null;
                $scope = CaseScope::forActor($id, $id === 'admin', $id === 'super', $assignment, $units[0], $units[1], $units[2], $units[3]);
                $user = new User($scope, 'Synthetic actor', 'demo', true, $units[0], '', $units[1], $units[2], $units[3]);
                $tokens->setToken($id ? new UsernamePasswordToken($user, 'main', $user->getRoles()) : null);

                self::assertSame($admin, $checker->isGranted('DISC_ADMIN'), (string)$id);
                self::assertSame($create, $checker->isGranted('CASE_CREATE'), (string)$id);
                self::assertSame($dashboard, $checker->isGranted('DASHBOARD_VIEW'), (string)$id);
                foreach ([1, 2, 3, 4] as $case) {
                    self::assertSame(in_array($case, $readable, true), $checker->isGranted('CASE_READ', $case), "$id/read/$case");
                    self::assertSame(in_array($case, $writable, true), $checker->isGranted('CASE_WRITE', $case), "$id/write/$case");
                    self::assertSame($admin, $checker->isGranted('SUBJECT_IDENTITY_VIEW', $case), "$id/id/$case");
                }
                self::assertFalse($checker->isGranted('CASE_READ', 0));
                self::assertFalse($checker->isGranted('CASE_WRITE', -1));
                self::assertFalse($checker->isGranted('SUBJECT_IDENTITY_VIEW', null));
            }
        } finally {
            $kernel->shutdown();
        }
    }
}
