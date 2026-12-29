<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Entity\Account;
use App\Entity\Hold;
use App\Entity\Operation;
use App\Entity\Posting;
use App\Enum\OperationStatus;
use App\Enum\OperationType;
use App\Exception\Domain\BusinessException;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Repository\Infrastructure\AccountRepository;
use App\Repository\Infrastructure\HoldRepository;
use App\Repository\Infrastructure\OperationRepository;
use App\Repository\Infrastructure\PostingRepository;
use App\ValueObject\CurrencyCode;
use App\ValueObject\Identifier;
use App\ValueObject\Money;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class BusinessRepositoryTest extends TestCase
{
    private const string ENTITY_PATH = '/src/Entity';
    private const string OWNER = '0236';
    private const string CURRENCY = 'PLN';
    private const string OPERATION_ID = 'booking-authorization-246';
    private const string HOLD_ID = 'studio-slot-246';
    private const string OPERATION_TABLE = 'business.operation';
    private const string WRITE_LOCK = 'FOR UPDATE';
    private const string ID = 'id';
    private const string HOLD_KEY = 'holdId';
    private const string DATABASE_PLATFORM = 'getDatabasePlatform';
    private const string TRANSACTION_ACTIVE = 'isTransactionActive';
    private const string MANAGER = 'getManagerForClass';
    private const string EXECUTE = 'executeQuery';
    private const string CREATE_BUILDER = 'createQueryBuilder';
    private const string FETCH = 'fetchAssociative';
    private const string CONFIGURATION = 'getConfiguration';
    private const string LAST_ID = 'lastInsertId';
    private const string CONVERT = 'convertToPHPValue';
    private const string FETCH_NUMERIC = 'fetchNumeric';
    private const string CREATED_AT = '2026-12-31 10:00:00+00';
    private const string FETCH_ONE = 'fetchOne';

    private EntityManager $entityManager;
    private ManagerRegistry $registry;
    private Result&Stub $result;

    /** @var list<array{string, array<mixed>}> */
    private array $queries = [];

    protected function setUp(): void
    {
        $this->result = $this->createStub(Result::class);
        $this->result->method(self::FETCH)->willReturn(false);
        $connection = $this->createStub(Connection::class);
        $connection->method(self::LAST_ID)->willReturn(1);
        $connection->method(self::CONVERT)->willReturn(1);
        $connection->method(self::FETCH_NUMERIC)->willReturn([self::CREATED_AT]);
        $connection->method(self::CREATE_BUILDER)->willReturn(new QueryBuilder($connection));
        $connection->method(self::DATABASE_PLATFORM)->willReturn(new PostgreSQLPlatform());
        $connection->method(self::TRANSACTION_ACTIVE)->willReturn(true);
        $connection->method(self::EXECUTE)->willReturnCallback(function (string $sql, array $parameters): Result {
            $this->queries[] = [$sql, $parameters];

            return $this->result;
        });

        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 3) . self::ENTITY_PATH], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $config->enableNativeLazyObjects(true);
        $connection->method(self::CONFIGURATION)->willReturn($config);
        $this->entityManager = new EntityManager($connection, $config);
        $this->registry = $this->createStub(ManagerRegistry::class);
        $this->registry->method(self::MANAGER)->willReturn($this->entityManager);
    }

    /** @throws InfrastructureException|UniqueConstraintViolationException */
    public function testOperationIsFlushedBeforeOtherEntitiesJoinTheUnitOfWork(): void
    {
        $account = new Account(self::OWNER, self::CURRENCY);
        $account->updateBalance(8347, 2169);
        $operation = new Operation(self::OPERATION_ID, OperationType::Reserve, self::OWNER, null, self::CURRENCY, 2169, self::HOLD_ID);
        $hold = new Hold(self::HOLD_ID, $account, 2169, $operation);
        $posting = new Posting($operation, $account, 8347);

        $operations = new OperationRepository($this->registry);
        $operations->register($operation);
        self::assertFalse($this->entityManager->getUnitOfWork()->isScheduledForInsert($operation));
        new AccountRepository($this->registry)->add($account);
        new HoldRepository($this->registry)->add($hold);
        new PostingRepository($this->registry)->add($posting);

        foreach ([$account, $operation, $hold, $posting] as $entity) {
            self::assertTrue($this->entityManager->contains($entity));
        }
        self::assertSame(1, $operation->id());
        self::assertNotNull($operation->createdAt());
    }

    /** @throws BusinessException */
    public function testAccountLockUsesOwnerAndCurrency(): void
    {
        $repository = new AccountRepository($this->registry);
        self::assertNull($repository->findForUpdate(new Identifier(self::OWNER), new CurrencyCode(self::CURRENCY)));
        self::assertCount(1, $this->queries);
        [$sql, $parameters] = $this->queries[0];
        self::assertStringContainsString(self::WRITE_LOCK, $sql);
        self::assertSame([self::OWNER, self::CURRENCY], $parameters);
    }

    /** @throws BusinessException|ORMException|ORMInvalidArgumentException */
    public function testMissingHoldDoesNotLockAnAccount(): void
    {
        $repository = new HoldRepository($this->registry);
        $id = new Identifier(self::HOLD_ID);
        self::assertFalse($repository->exists($id));
        self::assertNull($repository->findWithAccountForUpdate($id));
        self::assertCount(2, $this->queries);
        foreach ($this->queries as [$sql, $parameters]) {
            self::assertStringNotContainsString(self::WRITE_LOCK, $sql);
            self::assertSame([self::HOLD_ID], $parameters);
        }
    }

    /** @throws BusinessException|ORMException|ORMInvalidArgumentException */
    public function testHoldRefreshLocksAccountBeforeHold(): void
    {
        $currency = new CurrencyCode(self::CURRENCY);
        $account = new Account(self::OWNER, self::CURRENCY);
        $amount = new Money($currency, 2169);
        $account->updateBalance($amount->amountInMinorUnits, $amount->amountInMinorUnits);
        $id = new Identifier(self::HOLD_ID);
        $operation = new Operation(self::OPERATION_ID, OperationType::Reserve, self::OWNER, null, self::CURRENCY, 2169, self::HOLD_ID);
        $hold = new Hold($id->value, $account, $amount->amountInMinorUnits, $operation);
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->registerManaged($account, [self::ID => 7], []);
        $unitOfWork->registerManaged($hold, [self::HOLD_KEY => self::HOLD_ID], []);

        $repository = new HoldRepository($this->registry);
        self::assertTrue($repository->exists($id));
        self::assertSame($hold, $repository->findWithAccountForUpdate($id));
        self::assertCount(2, $this->queries);
        self::assertSame([7], $this->queries[0][1]);
        self::assertSame([self::HOLD_ID], $this->queries[1][1]);
        foreach ($this->queries as [$sql]) {
            self::assertStringContainsString(self::WRITE_LOCK, $sql);
        }
    }

    public function testMissingOperationRaisesInfrastructureError(): void
    {
        $repository = new OperationRepository($this->registry);
        try {
            $repository->findByOperationId(self::OPERATION_ID);
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::OperationNotFound, $exception->error);
        }
        self::assertSame([self::OPERATION_ID], $this->queries[0][1]);
    }

    public function testRejectedCountFiltersByStatus(): void
    {
        $this->result->method(self::FETCH_ONE)->willReturn(3);
        $repository = new OperationRepository($this->registry);
        self::assertSame(3, $repository->countRejected());
        self::assertStringContainsString(self::OPERATION_TABLE, $this->queries[0][0]);
        self::assertSame([OperationStatus::Rejected->value], $this->queries[0][1]);
    }
}
