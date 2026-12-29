<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Dto\Message\BalanceOperationDto;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use App\Gateway\Infrastructure\Messenger\Retry\FailedMessageRequeuer;
use App\Repository\Contract\FailedMessageReaderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Throwable;

final class FailedMessageRequeuerTest extends TestCase
{
    private const string VALID_ID = '7386';
    private const string INVALID_ID = 'not-an-id';
    private const string OVERFLOW_ID = '999999999999999999999999999999';
    private const string OPERATION_ID = 'studio-refund-628';
    private const string USER_ID = 'member-3947';
    private const int FAILED_ID = 7386;
    private const string FIND_METHOD = 'find';
    private const string ACK_METHOD = 'ack';
    private const string SEND_METHOD = 'send';
    private const string FAILED_IDS_METHOD = 'findFailedIds';
    private const string NONDIGIT_CASE = 'nondigit';
    private const string OVERFLOW_CASE = 'integer overflow';

    /** @throws InfrastructureException */
    public function testRequeueOnePublishesCommandThenAcknowledgesEnvelope(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->with(self::VALID_ID)->willReturn($envelope);
        $failed->expects($this->once())->method(self::ACK_METHOD)->with($envelope);
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->with(self::equalTo(new Envelope($envelope->getMessage())))->willReturn($envelope);

        $this->failedMessageRequeuer($failed, $sender, $this->createStub(FailedMessageReaderInterface::class))
            ->requeueOne(self::VALID_ID);
    }

    #[DataProvider('invalidIds')]
    public function testRequeueOneRejectsInvalidIds(string $id): void
    {
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->never())->method(self::FIND_METHOD);

        $this->expectInfrastructureError(
            ErrorKey::FailedNotFound,
            fn () => $this->failedMessageRequeuer($failed, $this->createStub(SenderInterface::class), $this->createStub(FailedMessageReaderInterface::class))->requeueOne($id),
        );
    }

    /** @return array<string, array{string}> */
    public static function invalidIds(): array
    {
        return [
            self::NONDIGIT_CASE => [self::INVALID_ID],
            self::OVERFLOW_CASE => [self::OVERFLOW_ID],
        ];
    }

    public function testRequeueOneReportsMissingEnvelope(): void
    {
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->with(self::VALID_ID)->willReturn(null);

        $this->expectInfrastructureError(
            ErrorKey::FailedNotFound,
            fn () => $this->failedMessageRequeuer($failed, $this->createStub(SenderInterface::class), $this->createStub(FailedMessageReaderInterface::class))->requeueOne(self::VALID_ID),
        );
    }

    public function testRequeueOneRejectsNonCommandMessage(): void
    {
        $envelope = new Envelope(new stdClass());
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->willReturn($envelope);
        $failed->expects($this->never())->method(self::ACK_METHOD);

        $this->expectInfrastructureError(
            ErrorKey::InvalidMessage,
            fn () => $this->failedMessageRequeuer($failed, $this->createStub(SenderInterface::class), $this->createStub(FailedMessageReaderInterface::class))->requeueOne(self::VALID_ID),
        );
    }

    public function testRequeueOneWrapsPublishFailuresAndPreservesPrevious(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->willReturn($envelope);
        $sender = $this->createMock(SenderInterface::class);
        $failed->expects($this->never())->method(self::ACK_METHOD);
        $failure = new RuntimeException();
        $sender->expects($this->once())->method(self::SEND_METHOD)->willThrowException($failure);

        try {
            $this->failedMessageRequeuer($failed, $sender, $this->createStub(FailedMessageReaderInterface::class))->requeueOne(self::VALID_ID);
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::RetryFailed, $exception->error);
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testRequeueOneWrapsAckFailures(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->willReturn($envelope);
        $failed->expects($this->once())->method(self::ACK_METHOD)->willThrowException(new RuntimeException());
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->willReturn($envelope);

        $this->expectInfrastructureError(
            ErrorKey::RetryFailed,
            fn () => $this->failedMessageRequeuer($failed, $sender, $this->createStub(FailedMessageReaderInterface::class))->requeueOne(self::VALID_ID),
        );
    }

    /** @throws InfrastructureException */
    public function testRequeueSendsCommandsAndSkipsMissingOrUnexpectedMessages(): void
    {
        $valid = $this->commandEnvelope();
        $unexpected = new Envelope(new stdClass());
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->exactly(3))->method(self::FIND_METHOD)->willReturnMap([
            [self::FAILED_ID, $valid],
            [self::FAILED_ID + 1, null],
            [self::FAILED_ID + 2, $unexpected],
        ]);
        $failed->expects($this->once())->method(self::ACK_METHOD)->with($valid);
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->with(self::callback(
            static fn (Envelope $envelope): bool => $envelope->getMessage() === $valid->getMessage(),
        ))->willReturnCallback(static fn (Envelope $envelope): Envelope => $envelope);
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willReturn([self::FAILED_ID, self::FAILED_ID + 1, self::FAILED_ID + 2]);

        self::assertSame(1, $this->failedMessageRequeuer($failed, $sender, $failedMessageReader)->requeueAllCompatibleCommands());
    }

    /** @throws InfrastructureException */
    public function testRequeueSkipsIncompatibleMessageAndContinuesToNextCommand(): void
    {
        $valid = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->exactly(2))->method(self::FIND_METHOD)->willReturnCallback(
            static function (mixed $id) use ($valid): Envelope {
                if ($id === self::FAILED_ID) {
                    throw new InfrastructureException(ErrorKey::IncompatibleMessage);
                }

                return $valid;
            },
        );
        $failed->expects($this->once())->method(self::ACK_METHOD)->with($valid);
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->with(self::callback(
            static fn (Envelope $envelope): bool => $envelope->getMessage() === $valid->getMessage(),
        ))->willReturnCallback(static fn (Envelope $envelope): Envelope => $envelope);
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willReturn([self::FAILED_ID, self::FAILED_ID + 1]);

        self::assertSame(1, $this->failedMessageRequeuer($failed, $sender, $failedMessageReader)->requeueAllCompatibleCommands());
    }

    public function testRequeueWrapsUnexpectedFindFailureAndStopsTheBatch(): void
    {
        $failure = new InfrastructureException(ErrorKey::InvalidMessage);
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->willThrowException($failure);
        $failed->expects($this->never())->method(self::ACK_METHOD);
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->never())->method(self::SEND_METHOD);
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willReturn([self::FAILED_ID, self::FAILED_ID + 1]);

        try {
            $this->failedMessageRequeuer($failed, $sender, $failedMessageReader)->requeueAllCompatibleCommands();
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::RetryFailed, $exception->error);
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testRequeueWrapsFailedMessageReaderFailure(): void
    {
        $failure = new RuntimeException();
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willThrowException($failure);

        try {
            $this->failedMessageRequeuer(
                $this->createStub(ListableReceiverInterface::class),
                $this->createStub(SenderInterface::class),
                $failedMessageReader,
            )->requeueAllCompatibleCommands();
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame(ErrorKey::RetryFailed, $exception->error);
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testRequeueWrapsSendFailureAndLeavesMessageUnacked(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->willReturn($envelope);
        $failed->expects($this->never())->method(self::ACK_METHOD);
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->willThrowException(new RuntimeException());
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willReturn([self::FAILED_ID]);

        $this->expectInfrastructureError(
            ErrorKey::RetryFailed,
            fn () => $this->failedMessageRequeuer($failed, $sender, $failedMessageReader)->requeueAllCompatibleCommands(),
        );
    }

    public function testRequeueWrapsAckFailure(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->willReturn($envelope);
        $failed->expects($this->once())->method(self::ACK_METHOD)->willThrowException(new RuntimeException());
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->willReturnCallback(static fn (Envelope $sent): Envelope => $sent);
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willReturn([self::FAILED_ID]);

        $this->expectInfrastructureError(
            ErrorKey::RetryFailed,
            fn () => $this->failedMessageRequeuer($failed, $sender, $failedMessageReader)->requeueAllCompatibleCommands(),
        );
    }

    private function commandEnvelope(): Envelope
    {
        return new Envelope(new BalanceOperationDto(self::OPERATION_ID, OperationType::Credit, self::USER_ID));
    }

    private function failedMessageRequeuer(
        ListableReceiverInterface $failed,
        SenderInterface $commands,
        FailedMessageReaderInterface $failedMessageReader,
    ): FailedMessageRequeuer {
        return new FailedMessageRequeuer($failed, $commands, $failedMessageReader);
    }

    /** @param callable():mixed $operation */
    private function expectInfrastructureError(ErrorKey $errorKey, callable $operation): void
    {
        try {
            $operation();
            self::fail();
        } catch (InfrastructureException $exception) {
            self::assertSame($errorKey, $exception->error);
        } catch (Throwable $exception) {
            self::fail($exception::class);
        }
    }
}
