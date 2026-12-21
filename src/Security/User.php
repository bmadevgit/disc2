<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\Access\CaseScope;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class User implements UserInterface, EquatableInterface
{
    public function __construct(
        public CaseScope $scope,
        public string $name,
        public string $email,
        public bool $local,
        public string $sessionUnit,
        public string $credentialVersion = '',
        public string $sessionUnitLevel2 = '',
        public string $sessionUnitLevel3 = '',
        public string $sessionUnitLevel4 = '',
    ) {
    }

    /** Backwards-compatible session unserialization for pre-upgrade User payloads missing UnitLevel2-4. */
    public function __unserialize(array $data): void
    {
        $this->scope = $data['scope'];
        $this->name = (string)($data['name'] ?? '');
        $this->email = (string)($data['email'] ?? '');
        $this->local = (bool)($data['local'] ?? false);
        $this->sessionUnit = (string)($data['sessionUnit'] ?? '');
        $this->credentialVersion = (string)($data['credentialVersion'] ?? '');
        $this->sessionUnitLevel2 = (string)($data['sessionUnitLevel2'] ?? '');
        $this->sessionUnitLevel3 = (string)($data['sessionUnitLevel3'] ?? '');
        $this->sessionUnitLevel4 = (string)($data['sessionUnitLevel4'] ?? '');
    }

    public function getRoles(): array
    {
        return $this->scope->canAdminister() ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    public function getUserIdentifier(): string
    {
        return ($this->local ? 'local:' : 'bma:').$this->scope->actorId;
    }

    public function eraseCredentials(): void
    {
    }

    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self && $this->getUserIdentifier() === $user->getUserIdentifier()
            && $this->credentialVersion === $user->credentialVersion && $this->getRoles() === $user->getRoles();
    }
}
