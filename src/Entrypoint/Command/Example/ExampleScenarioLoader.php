<?php

declare(strict_types=1);

namespace App\Entrypoint\Command\Example;

use JsonException;
use Random\RandomException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use UnexpectedValueException;
use function bin2hex;
use function file_get_contents;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function random_bytes;
use function random_int;
use function sprintf;
use function str_pad;
use function str_replace;
use function strlen;
use function substr;
use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

final readonly class ExampleScenarioLoader
{
    public const string ID = 'id';
    public const string EXPECTED = 'expected';
    public const string MESSAGES = 'messages';
    private const string PATH = '/examples/scenarios.json';
    private const string INVALID = 'Invalid example scenario file.';
    private const string RUN_ID = '{runId}';
    private const string PADDING_PATTERN = '/\{padTo:(\d+)}$/';
    private const string SPACE = ' ';
    private const string NUMBER_ID = '{numberId}';
    private const string UUID = '{uuid}';
    private const string UUID_FORMAT = '%s-%s-4%s-a%s-%s';

    public function __construct(#[Autowire('%kernel.project_dir%')] private string $projectDir)
    {
    }

    /** @return array<string, array{id: string, expected: string, messages: list<string>}>
     * @throws JsonException|RandomException|UnexpectedValueException
     */
    public function load(): array
    {
        $file = file_get_contents($this->projectDir . self::PATH);
        if ($file === false) {
            throw new UnexpectedValueException(self::INVALID);
        }
        $data = json_decode($file, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new UnexpectedValueException(self::INVALID);
        }
        $scenarios = [];
        foreach ($data as $name => $scenario) {
            if (!is_string($name) || !is_array($scenario) || !is_string($scenario[self::EXPECTED] ?? null)
                || !is_array($scenario[self::MESSAGES] ?? null)
            ) {
                throw new UnexpectedValueException(self::INVALID);
            }
            $messages = [];
            foreach ($scenario[self::MESSAGES] as $body) {
                if (!is_string($body)) {
                    throw new UnexpectedValueException(self::INVALID);
                }
                $messages[] = $body;
            }
            $runId = bin2hex(random_bytes(8));
            $scenarios[$name] = [
                self::ID => $runId,
                self::EXPECTED => $scenario[self::EXPECTED],
                self::MESSAGES => $this->render($messages, $runId),
            ];
        }

        return $scenarios;
    }

    /**
     * @param list<string> $messages
     * @return list<string>
     * @throws RandomException
     */
    private function render(array $messages, string $runId): array
    {
        $numberId = (string) random_int(1000000000, PHP_INT_MAX);
        $uuid = sprintf(
            self::UUID_FORMAT,
            substr($runId, 0, 8),
            substr($runId, 8, 4),
            substr($runId, 12, 3),
            $runId[15] . bin2hex(random_bytes(1)),
            bin2hex(random_bytes(6)),
        );
        $rendered = [];
        foreach ($messages as $body) {
            $body = str_replace([self::RUN_ID, self::NUMBER_ID, self::UUID], [$runId, $numberId, $uuid], $body);
            if (preg_match(self::PADDING_PATTERN, $body, $matches) === 1) {
                $body = substr($body, 0, -strlen($matches[0]));
                $body = str_pad($body, (int) $matches[1], self::SPACE);
            }
            $rendered[] = $body;
        }

        return $rendered;
    }
}
