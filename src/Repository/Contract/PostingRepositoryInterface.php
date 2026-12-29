<?php

declare(strict_types=1);

namespace App\Repository\Contract;

use App\Entity\Posting;

interface PostingRepositoryInterface
{
    public function add(Posting $posting): void;
}
