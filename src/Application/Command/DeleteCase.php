<?php

declare(strict_types=1);

namespace App\Application\Command;

use App\Application\Auth\CaseAudit;
use App\Infrastructure\Persistence\Repository\CaseRepository;
use App\Infrastructure\Persistence\TransactionManager;
use App\Security\User;

final readonly class DeleteCase
{
    public function __construct(
        private WriteAccess $access,
        private TransactionManager $transaction,
        private CaseRepository $cases,
        private CaseAudit $audit,
    ) {
    }

    public function run(User $user, int $id): void
    {
        $this->transaction->run(function () use ($user, $id): void {
            $this->access->editor($user, $id);
            if ($this->cases->isLinkedToDossier($id)) {
                throw new WriteFailure('ไม่สามารถลบเรื่องนี้ได้ เนื่องจากเรื่องถูกจัดเข้าสำนวนแล้ว', 409);
            }
            if ($this->cases->isCaseClosed($id)) {
                throw new WriteFailure('ไม่สามารถลบเรื่องนี้ได้ เนื่องจากปิดเรื่องแล้ว', 409);
            }
            $case = $this->cases->find($id);
            if ($case === null) {
                throw new WriteFailure('ไม่พบเรื่องที่ต้องการลบ', 404);
            }
            $detail = json_encode([
                'case_id' => $id,
                'case_number' => (string)($case['เลขที่สำนวน'] ?? ''),
                'preliminary_allegation' => (string)($case['preliminary_allegation'] ?? ''),
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->audit->record(null, 'delete_case', $detail);
            $this->cases->delete($id);
        });
    }
}
