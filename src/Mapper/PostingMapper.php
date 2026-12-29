<?php

declare(strict_types=1);

namespace App\Mapper;

use App\Entity\Account;
use App\Entity\Operation;
use App\Entity\Posting;
use App\Exception\Domain\BusinessException;
use App\ValueObject\PostingAmount;

final readonly class PostingMapper
{
    /** @throws BusinessException */
    public function toValueObject(Posting $posting): PostingAmount
    {
        return new PostingAmount($posting->amount());
    }

    public function toEntity(PostingAmount $amount, Operation $operation, Account $account): Posting
    {
        return new Posting($operation, $account, $amount->value);
    }
}
