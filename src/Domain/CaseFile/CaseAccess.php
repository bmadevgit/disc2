<?php

declare(strict_types=1);

namespace App\Domain\CaseFile;

final readonly class CaseAccess
{
    public function __construct(
        public int $id,
        public ?string $unitLevel1,
        public ?string $unitLevel2,
        public ?string $unitLevel3,
        public string $createdBy = '',
        public ?string $unitLevel4 = '',
    ) {
    }

    public function isCreatedBy(string $actorId): bool
    {
        return $actorId !== '' && $this->createdBy !== '' && $this->createdBy === $actorId;
    }
}
