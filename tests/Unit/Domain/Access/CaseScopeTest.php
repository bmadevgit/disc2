<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Access;

use App\Domain\Access\AccessAssignment;
use App\Domain\Access\AccessRole;
use App\Domain\Access\CaseScope;
use App\Domain\Access\SubjectIdentityPolicy;
use App\Domain\CaseFile\CaseAccess;
use App\Domain\CaseFile\SubjectIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CaseScopeTest extends TestCase
{
    public static function actors(): iterable
    {
        // actor, role, adminSession, superAdmin, sessionUnits[u1,u2,u3,u4], effectiveRole, readableCaseIds, writableCaseIds, create, admin
        yield 'anonymous' => [null, null, false, false, ['', '', '', ''], 'anonymous', [], [], false, false];
        yield 'admin (own only)' => ['admin', 'admin', true, false, ['U1', 'U2', 'U3', 'U4'], 'admin', [4, 5], [4, 5], true, true];
        yield 'configured super-admin (own only)' => ['chief', null, false, true, ['U1', 'U2', 'U3', 'U4'], 'admin', [4], [4], true, true];
        yield 'executive (all records, edit own only)' => ['exec', 'executive', false, false, ['U1', 'U2', 'U3', 'U4'], 'executive', [1, 2, 3, 4, 5], [4], true, false];
        yield 'agency_head (own OR unit_level_1)' => ['agency', 'agency_head', false, false, ['A', '', '', ''], 'agency_head', [1, 2, 3, 4], [4], true, false];
        yield 'division_head L1 (own OR unit_level_2)' => ['div1', 'division_head', false, false, ['A', 'D1', '', ''], 'division_head', [1, 2, 4], [4], true, false];
        yield 'division_head L2 (own OR unit_level_3)' => ['div2', 'division_head', false, false, ['A', 'D1', 'S1', ''], 'division_head', [1, 4], [4], true, false];
        yield 'group_head L4 (own OR unit_level_4)' => ['grp4', 'group_head', false, false, ['A', 'D1', 'S1', 'G1'], 'group_head', [1, 4], [4], true, false];
        yield 'group_head legacy L3 fallback (own OR unit_level_3)' => ['grp3', 'group_head', false, false, ['A', 'D1', 'S1', ''], 'group_head', [1, 4], [4], true, false];
        yield 'case_owner (own only)' => ['owner', 'case_owner', false, false, ['A', 'D1', 'S1', 'G1'], 'case_owner', [1, 4], [1, 4], true, false];
        yield 'unassigned authenticated defaults to case_owner' => ['owner', null, false, false, ['', '', '', ''], 'case_owner', [1, 4], [1, 4], true, false];
    }

    #[DataProvider('actors')]
    public function testAdditiveRoleMatrix(
        ?string $actor,
        ?string $role,
        bool $adminSession,
        bool $superAdmin,
        array $sessionUnits,
        string $effectiveRole,
        array $readable,
        array $writable,
        bool $create,
        bool $admin,
    ): void {
        $assignment = $role ? new AccessAssignment($actor, AccessRole::from($role)) : null;
        $scope = CaseScope::forActor(
            $actor,
            $adminSession,
            $superAdmin,
            $assignment,
            $sessionUnits[0],
            $sessionUnits[1],
            $sessionUnits[2],
            $sessionUnits[3],
        );

        // 5 cases covering 4-level unit hierarchy + cross-unit own case
        $cases = [
            new CaseAccess(1, 'A', 'D1', 'S1', 'owner', 'G1'),
            new CaseAccess(2, 'A', 'D1', 'S2', 'peer', 'G2'),
            new CaseAccess(3, 'A', 'D2', 'S3', 'peer', 'G3'),
            new CaseAccess(4, 'B', 'D9', 'S9', $actor ?? 'someone', 'G9'),
            new CaseAccess(5, 'C', 'D8', 'S8', 'admin', 'G8'),
        ];

        self::assertSame($effectiveRole, $scope->role->value);
        self::assertSame($create, $scope->canCreate());
        self::assertSame($admin, $scope->canAdminister());

        foreach ($cases as $case) {
            self::assertSame(in_array($case->id, $readable, true), $scope->canRead($case), "canRead {$effectiveRole}/case {$case->id}");
            self::assertSame(in_array($case->id, $writable, true), $scope->canWrite($case), "canWrite {$effectiveRole}/case {$case->id}");
        }

        // Verify SubjectIdentityPolicy respects canRead before revealing label
        $identity = new SubjectIdentity(5, 1, 2, 'REF-DEMO-5', '', 'บุคคลสมมติ', 'ก');
        $policy = new SubjectIdentityPolicy();
        $readCase5 = in_array(5, $readable, true);
        self::assertSame($admin && $readCase5 ? 'บุคคลสมมติ ก' : ($readCase5 ? 'REF-DEMO-5' : null), $policy->label($scope, $cases[4], $identity));
        self::assertSame($admin && $readCase5, $policy->matches($scope, $cases[4], $identity, 'บุคคลสมมติ ก'));
        self::assertSame($readCase5, $policy->matches($scope, $cases[4], $identity, 'ref-demo-5'));
    }

    public function testInactiveAndMismatchedAssignmentsRevertToCaseOwnerBaseline(): void
    {
        $inactive = new AccessAssignment('actor', AccessRole::Executive, active: false);
        self::assertSame(AccessRole::CaseOwner, CaseScope::forActor('actor', assignment: $inactive)->role);
        self::assertSame(AccessRole::CaseOwner, CaseScope::forActor('actor', adminSession: true, assignment: $inactive)->role);
        $other = new AccessAssignment('other', AccessRole::Executive);
        self::assertSame(AccessRole::CaseOwner, CaseScope::forActor('actor', assignment: $other)->role);
        self::assertSame(AccessRole::Anonymous, CaseScope::forActor(null, true, true, $other, 'A')->role);
    }

    public function testEmptySessionUnitsNeverMatchEmptyCaseUnits(): void
    {
        $emptyCase = new CaseAccess(1, '', '', '', 'other');
        foreach ([AccessRole::GroupHead, AccessRole::DivisionHead, AccessRole::AgencyHead] as $role) {
            $scope = CaseScope::forActor('viewer', assignment: new AccessAssignment('viewer', $role));
            self::assertFalse($scope->canRead($emptyCase), $role->value);
            self::assertFalse($scope->canWrite($emptyCase), $role->value);
        }
    }

    public function testAssignableRolesContainExactSixOptions(): void
    {
        self::assertSame([
            'admin' => 'ผู้ดูแลระบบ',
            'executive' => 'ผู้บริหารระดับสูง',
            'agency_head' => 'หัวหน้าหน่วยงาน',
            'division_head' => 'หัวหน้าส่วนราชการ',
            'group_head' => 'หัวหน้าฝ่าย/กลุ่มงาน',
            'case_owner' => 'นิติกรเจ้าของสำนวน / เจ้าของสำนวน',
        ], AccessRole::assignableLabels());
    }

    public function testAssignmentRejectsAnonymousRole(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AccessAssignment('owner', AccessRole::Anonymous);
    }

    public function testLegacySerializedSessionUserAndCaseScopeUnserializeCleanly(): void
    {
        $legacy = 'O:17:"App\\Security\\User":6:{'
            .'s:5:"scope";O:27:"App\\Domain\\Access\\CaseScope":4:{'
            .'s:4:"role";E:34:"App\\Domain\\Access\\AccessRole:Admin";'
            .'s:7:"actorId";s:1:"1";s:4:"unit";s:1:"A";s:5:"group";s:1:"G";}'
            .'s:4:"name";s:5:"Admin";s:5:"email";s:10:"demo-admin";'
            .'s:5:"local";b:1;s:11:"sessionUnit";s:1:"A";s:17:"credentialVersion";s:4:"hash";}';

        $user = unserialize($legacy);
        self::assertInstanceOf(\App\Security\User::class, $user);
        self::assertSame(AccessRole::Admin, $user->scope->role);
        self::assertSame('1', $user->scope->actorId);
        self::assertSame('A', $user->scope->unit);
        self::assertSame('G', $user->scope->unitLevel2);
        self::assertSame('', $user->scope->unitLevel3);
        self::assertSame('', $user->scope->unitLevel4);
        self::assertSame([AccessRole::Admin], $user->scope->roles);
        self::assertSame('', $user->sessionUnitLevel2);
        self::assertSame('', $user->sessionUnitLevel3);
        self::assertSame('', $user->sessionUnitLevel4);
    }

    public function testMultiRolePermanentSecretaryHasExecutiveAndAgencyHeadScopes(): void
    {
        $assignment = new AccessAssignment(
            '1040000000001',
            AccessRole::Executive,
            'สำนักปลัดกรุงเทพมหานคร',
            roles: [AccessRole::AgencyHead, AccessRole::Executive],
        );
        $scope = CaseScope::forActor('1040000000001', assignment: $assignment, sessionUnit: 'สำนักปลัดกรุงเทพมหานคร');

        self::assertSame(AccessRole::Executive, $scope->role);
        self::assertTrue($scope->hasRole(AccessRole::AgencyHead));
        self::assertTrue($scope->hasRole(AccessRole::Executive));
        self::assertTrue($scope->canViewDashboard());
        self::assertTrue($scope->canRead(new CaseAccess(1, 'สำนักการศึกษา', 'สำนักงานการเจ้าหน้าที่', 'ส่วนการสรรหาและข้อมูลบุคคล', '1010101010002', 'กลุ่มงานวินัยและเสริมสร้างจริยธรรม')));
        self::assertFalse($scope->canWrite(new CaseAccess(1, 'สำนักปลัดกรุงเทพมหานคร', '', '', '1040101010002', '')));
        self::assertTrue($scope->canWrite(new CaseAccess(2, 'สำนักปลัดกรุงเทพมหานคร', '', '', '1040000000001', '')));
    }
}
