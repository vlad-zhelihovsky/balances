<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Dto\Message\BalanceOperationDto;
use App\Entrypoint\Command\RetryCommand;
use App\Enum\OperationType;
use App\Exception\ErrorKey;
use App\Gateway\Infrastructure\Messenger\Retry\FailedMessageRequeuer;
use App\Repository\Contract\FailedMessageReaderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RetryCommandTest extends TestCase
{
    private const string NO_OUTPUT = '';
    private const string ID_ARGUMENT = 'id';
    private const string MESSAGE_ID = '7386';
    private const string OPERATION_ID = 'studio-refund-628';
    private const string USER_ID = 'member-3947';
    private const string REQUEUED_OUTPUT = 'Requeued 1 command(s).';
    private const string TRANSLATED_ERROR = 'translated error';
    private const string TRANSLATION_DOMAIN = 'errors';
    private const string FIND_METHOD = 'find';
    private const string ACK_METHOD = 'ack';
    private const string SEND_METHOD = 'send';
    private const string FAILED_IDS_METHOD = 'findFailedIds';
    private const string TRANS_METHOD = 'trans';

    public function testRetryCommandRunsSingleRequeueWhenIdIsPresent(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->with(self::MESSAGE_ID)->willReturn($envelope);
        $failed->expects($this->once())->method(self::ACK_METHOD)->with($envelope);
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method(self::SEND_METHOD)->with(self::equalTo(new Envelope($envelope->getMessage())))->willReturn($envelope);
        $translator = $this->createStub(TranslatorInterface::class);
        $command = new RetryCommand($this->failedMessageRequeuer($failed, $sender, $this->createStub(FailedMessageReaderInterface::class)), $translator);
        $tester = new CommandTester($command);

        self::assertSame(Command::SUCCESS, $tester->execute([self::ID_ARGUMENT => self::MESSAGE_ID]));
        self::assertSame(self::NO_OUTPUT, $tester->getDisplay());
    }

    public function testRetryCommandReportsBatchRequeueCountWithoutId(): void
    {
        $envelope = $this->commandEnvelope();
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->with(self::MESSAGE_ID)->willReturn($envelope);
        $failed->expects($this->once())->method(self::ACK_METHOD)->with($envelope);
        $commands = $this->createMock(SenderInterface::class);
        $commands->expects($this->once())->method(self::SEND_METHOD)->willReturnCallback(static fn (Envelope $sent): Envelope => $sent);
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willReturn([(int) self::MESSAGE_ID]);
        $translator = $this->createStub(TranslatorInterface::class);
        $tester = new CommandTester(new RetryCommand(
            $this->failedMessageRequeuer($failed, $commands, $failedMessageReader),
            $translator,
        ));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(self::REQUEUED_OUTPUT . PHP_EOL, $tester->getDisplay());
    }

    public function testRetryCommandTranslatesSingleRequeueFailure(): void
    {
        $failed = $this->createMock(ListableReceiverInterface::class);
        $failed->expects($this->once())->method(self::FIND_METHOD)->with(self::MESSAGE_ID)->willReturn(null);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects($this->once())->method(self::TRANS_METHOD)->with(
            ErrorKey::FailedNotFound->value,
            [],
            self::TRANSLATION_DOMAIN,
        )->willReturn(self::TRANSLATED_ERROR);
        $tester = new CommandTester(new RetryCommand(
            $this->failedMessageRequeuer($failed, $this->createStub(SenderInterface::class), $this->createStub(FailedMessageReaderInterface::class)),
            $translator,
        ));

        self::assertSame(Command::FAILURE, $tester->execute([self::ID_ARGUMENT => self::MESSAGE_ID]));
        self::assertSame(self::TRANSLATED_ERROR . PHP_EOL, $tester->getDisplay());
    }

    public function testRetryCommandTranslatesBatchRequeueFailure(): void
    {
        $failedMessageReader = $this->createMock(FailedMessageReaderInterface::class);
        $failedMessageReader->expects($this->once())->method(self::FAILED_IDS_METHOD)->willThrowException(new RuntimeException());
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->expects($this->once())->method(self::TRANS_METHOD)->with(
            ErrorKey::RetryFailed->value,
            [],
            self::TRANSLATION_DOMAIN,
        )->willReturn(self::TRANSLATED_ERROR);
        $tester = new CommandTester(new RetryCommand(
            $this->failedMessageRequeuer(
                $this->createStub(ListableReceiverInterface::class),
                $this->createStub(SenderInterface::class),
                $failedMessageReader,
            ),
            $translator,
        ));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(self::TRANSLATED_ERROR . PHP_EOL, $tester->getDisplay());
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
}
