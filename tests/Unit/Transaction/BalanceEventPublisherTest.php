<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transaction;

use App\Dto\Message\BalanceEventDto;
use App\Entrypoint\Messenger\Handler\BalanceEventHandler;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Contract\MessagePublisherInterface;
use App\Gateway\Infrastructure\RabbitMq\BalanceEventPublisher;
use App\Tests\Unit\MessageServices;
use JsonException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Throwable;

final class BalanceEventPublisherTest extends TestCase
{
    private const string PUBLISH = 'publishAndWaitForConfirmation';
    private const string INVALID_UTF8_BYTE_FOR_JSON_ENCODING = "\xff";

    public function testUnencodableEventIsNeverPublished(): void
    {
        $messagePublisher = $this->createMock(MessagePublisherInterface::class);
        $messagePublisher->expects($this->never())->method(self::PUBLISH);
        $publisher = new BalanceEventPublisher(new NullLogger(), $messagePublisher, MessageServices::codec());
        $event = new BalanceEventDto(self::INVALID_UTF8_BYTE_FOR_JSON_ENCODING, BalanceEventFixture::credit()->command, null);
        try {
            $publisher->publishOperationResult($event);
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::MessageEncodingFailed, $exception->error);
            self::assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    /** @throws Throwable */
    public function testPublishFailureReachesMessenger(): void
    {
        $messagePublisher = $this->createStub(MessagePublisherInterface::class);
        $messagePublisher->method(self::PUBLISH)->willThrowException(new InfrastructureException(ErrorKey::PublishFailed));
        $handler = new BalanceEventHandler(new BalanceEventPublisher(new NullLogger(), $messagePublisher, MessageServices::codec()));

        $this->expectException(InfrastructureException::class);
        $handler(BalanceEventFixture::credit());
    }
}
