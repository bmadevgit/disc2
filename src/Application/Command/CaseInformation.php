<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Domain\CaseFile\CaseType;
use App\Infrastructure\Persistence\Repository\CaseRepository;
use App\Security\User;

final readonly class CaseInformation
{
    public function __construct(private CaseRepository $cases)
    {
    }

    public function unit(User $actor, array $fields): string
    {
        $sessionUnit = $actor->scope->unit !== '' ? $actor->scope->unit : $actor->sessionUnit;
        return $sessionUnit !== '' ? $sessionUnit : ($fields['responsible_unit'] ?? '');
    }

    public function unitLevel2(User $actor, array $fields): string
    {
        $provided = $fields['unit_level2'] ?? '';
        if ($provided !== '') {
            return $provided;
        }
        return $actor->scope->unitLevel2 !== '' ? $actor->scope->unitLevel2 : $actor->sessionUnitLevel2;
    }

    public function unitLevel3(User $actor, array $fields): string
    {
        $provided = $fields['unit_level3'] ?? '';
        if ($provided !== '') {
            return $provided;
        }
        return $actor->scope->unitLevel3 !== '' ? $actor->scope->unitLevel3 : $actor->sessionUnitLevel3;
    }

    public function unitLevel4(User $actor, array $fields): string
    {
        $provided = $fields['unit_level4'] ?? '';
        if ($provided !== '') {
            return $provided;
        }
        return $actor->scope->unitLevel4 !== '' ? $actor->scope->unitLevel4 : $actor->sessionUnitLevel4;
    }

    public function save(int $id, string $unit, array $fields, string $storedType, string $unitLevel2 = '', string $unitLevel3 = '', string $unitLevel4 = ''): void
    {
        $this->cases->saveMetadata(
            $id,
            $unit,
            $unitLevel2 !== '' ? $unitLevel2 : ($fields['unit_level2'] ?? ''),
            $fields['source_type'] ?? '',
            $fields['source_other'] ?? '',
            $fields['received_date'],
            $fields['preliminary_allegation'],
            $unitLevel3 !== '' ? $unitLevel3 : ($fields['unit_level3'] ?? ''),
            $unitLevel4 !== '' ? $unitLevel4 : ($fields['unit_level4'] ?? ''),
        );
        if (isset($fields['case_type'])) {
            $type = $fields['case_type'];
            if ($type !== '' && $type !== $storedType && !CaseType::isValid($type)) {
                throw new WriteFailure('ประเภทสำนวนไม่ถูกต้อง');
            }
            $this->cases->setType($id, $type, CaseType::isOther($type) ? $fields['case_type_other'] : '');
        }
    }
}
