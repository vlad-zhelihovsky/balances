<?php

declare(strict_types=1);

namespace App\Tests\Unit\Console;

use App\Entrypoint\Command\Example\DemoActivity;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\TestCase;

final class DemoActivityTest extends TestCase
{
    private const string TEST_RUN = 'demo-test';
    private const string ACTIVITY = 'Activity by container';
    private const string INCOMPLETE = 'Incomplete activity data';

    public function testActivityCountsOnlySuccessfulMessagesFromThisRun(): void
    {
        $path = tempnam(sys_get_temp_dir(), self::TEST_RUN);
        self::assertIsString($path);
        try {
            $activity = new DemoActivity(new StreamHandler($path));
            file_put_contents($path, "old\n");
            $offset = $activity->logOffset();
            self::assertSame(4, $offset);
            $records = <<<'LOG'
            invalid
            {"extra":{},"context":{}}
            {"extra":{"hostname":"other"},"context":{"operationId":"other-1"},"level":200}
            {"extra":{"hostname":"worker"},"context":{"class":"App\\Dto\\Message\\BalanceOperationDto","message_id":"demo-test-1"},"level":200}
            {"extra":{"hostname":"publisher"},"context":{"operationId":"demo-test-1","eventId":"demo-test-1"},"level":200}
            LOG;
            file_put_contents($path, $records, FILE_APPEND);
            $report = $activity->report(self::TEST_RUN, $offset, 1, 1);
            self::assertCount(4, $report);
            self::assertSame(self::ACTIVITY, $report[1]);
            self::assertStringContainsString('worker', $report[2]);
            self::assertStringContainsString('publisher', $report[3]);
            self::assertStringContainsString(self::INCOMPLETE, implode($activity->report(self::TEST_RUN, $offset, 2, 1)));
        } finally {
            unlink($path);
        }
    }
}
