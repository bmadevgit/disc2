<?php

declare(strict_types=1);

namespace App\Security;

use App\Application\Auth\AuthSettings;
use App\Domain\Access\CaseScope;
use App\Infrastructure\Persistence\Repository\AccessAssignmentRepository;
use App\Infrastructure\Persistence\Repository\UserRepository;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/** @implements UserProviderInterface<User> */
final readonly class UserProvider implements UserProviderInterface
{
    public function __construct(private UserRepository $users, private AccessAssignmentRepository $assignments, private AuthSettings $settings)
    {
    }

    public static function localActorId(array $row): string
    {
        $citizenId = trim((string)($row['citizen_id'] ?? ''));
        return $citizenId !== '' ? $citizenId : (string)$row['id'];
    }

    public function fromLocal(array $row): User
    {
        $id = self::localActorId($row);
        $units = $this->users->unitsFor($id);
        $u1 = $units['unit_level1'] ?? '';
        $u2 = $units['unit_level2'] ?? '';
        $u3 = $units['unit_level3'] ?? '';
        $u4 = $units['unit_level4'] ?? '';
        return new User(
            $this->scope($id, $row['role'] === 'admin', $u1, $u2, $u3, $u4),
            $row['name'],
            $row['username'],
            true,
            $u1,
            hash('sha256', $row['password_hash']),
            $u2,
            $u3,
            $u4,
        );
    }

    public function fromBma(
        string $id,
        string $name,
        string $email,
        string $unit,
        string $unitLevel2 = '',
        string $unitLevel3 = '',
        string $unitLevel4 = '',
    ): User {
        return new User(
            $this->scope($id, false, $unit, $unitLevel2, $unitLevel3, $unitLevel4),
            $name,
            $email,
            false,
            $unit,
            '',
            $unitLevel2,
            $unitLevel3,
            $unitLevel4,
        );
    }

    private function scope(
        string $id,
        bool $admin,
        string $unit,
        string $unitLevel2 = '',
        string $unitLevel3 = '',
        string $unitLevel4 = '',
    ): CaseScope {
        return CaseScope::forActor(
            $id,
            $admin,
            $this->settings->isSuperAdmin($id),
            $this->assignments->findAsDomain($id),
            $unit,
            $unitLevel2,
            $unitLevel3,
            $unitLevel4,
        );
    }

    public function refreshUser(UserInterface $user): User
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException();
        }
        if ($user->local) {
            $row = $this->users->byUsername($user->email, !$this->settings->isDemo());
            if ($row === null || self::localActorId($row) !== $user->scope->actorId) {
                throw new UserNotFoundException();
            }
            return $this->fromLocal($row);
        }
        $units = $this->users->unitsFor($user->scope->actorId);
        if ($units === null || $units['unit_level1'] === '' || $this->settings->isDemo()) {
            throw new UserNotFoundException();
        }
        return $this->fromBma(
            $user->scope->actorId,
            $user->name,
            $user->email,
            $units['unit_level1'],
            $units['unit_level2'],
            $units['unit_level3'],
            $units['unit_level4'],
        );
    }

    public function loadUserByIdentifier(string $identifier): User
    {
        if (str_starts_with($identifier, 'local:')) {
            $row = $this->users->byId(substr($identifier, 6), !$this->settings->isDemo());
            if ($row !== null) {
                return $this->fromLocal($row);
            }
        } elseif (str_starts_with($identifier, 'bma:') && !$this->settings->isDemo()) {
            $id = substr($identifier, 4);
            $account = $this->users->bmaAccount($id);
            if ($account !== null) {
                return $this->fromBma(
                    $id,
                    $account['name'] ?: $account['bma_email'],
                    $account['bma_email'],
                    (string)$account['unit_level1'],
                    (string)($account['unit_level2'] ?? ''),
                    (string)($account['unit_level3'] ?? ''),
                    (string)($account['unit_level4'] ?? ''),
                );
            }
        }
        throw new UserNotFoundException();
    }

    public function supportsClass(string $class): bool
    {
        return $class === User::class;
    }
}
