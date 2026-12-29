<?php

declare(strict_types=1);

namespace App\Repository\Infrastructure;

use App\Entity\Account;
use App\Repository\Contract\AccountRepositoryInterface;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Account> */
final class AccountRepository extends ServiceEntityRepository implements AccountRepositoryInterface
{
    private const string ALIAS = 'a';
    private const string OWNER = 'a.userId = :owner AND a.currency = :currency';
    private const string OWNER_PARAM = 'owner';
    private const string CURRENCY_PARAM = 'currency';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Account::class);
    }

    public function add(Account $account): void
    {
        $this->getEntityManager()->persist($account);
    }

    public function findForUpdate(Identifier $userId, CurrencyCode $currency): ?Account
    {
        /** @var Account|null $account */
        $account = $this->createQueryBuilder(self::ALIAS)
            ->where(self::OWNER)
            ->setParameter(self::OWNER_PARAM, $userId->value)
            ->setParameter(self::CURRENCY_PARAM, $currency->value)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $account;
    }
}
