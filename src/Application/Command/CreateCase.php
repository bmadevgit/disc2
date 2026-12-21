<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Infrastructure\Persistence\Repository\CaseRepository;
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;

final readonly class CreateCase
{
    public function __construct(private WriteAccess $access, private TransactionManager $transaction,
        private CaseRepository $cases, private CaseInformation $information, private CaseAudit $audit)
    {
    }

    public function run(User $user, array $fields, string $auditDetail = ''): int
    {
        return $this->transaction->run(function () use ($user, $fields, $auditDetail) {
            $actor = $this->access->editor($user);
            $unit = $this->information->unit($actor, $fields);
            $unitLevel2 = $this->information->unitLevel2($actor, $fields);
            $unitLevel3 = $this->information->unitLevel3($actor, $fields);
            $unitLevel4 = $this->information->unitLevel4($actor, $fields);
            $id = $this->cases->create($fields['case_number'], $unit, $actor->scope->actorId, $actor->name);
            $this->information->save($id, $unit, $fields, '', $unitLevel2, $unitLevel3, $unitLevel4);
            $this->cases->addOwner($id, $actor->scope->actorId, $actor->name);
            $this->audit->record($id, 'create_case', $auditDetail);
            return $id;
        });
    }
}
