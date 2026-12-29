<?php

declare(strict_types=1);

namespace App\Gateway\Infrastructure\RabbitMq;

use App\Exception\ErrorKey;
use App\Exception\Infrastructure\InfrastructureException;
use Exception;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use SensitiveParameter;
use function in_array;
use function parse_url;
use function rawurldecode;
use function stream_context_create;
use function substr;
use const STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
use const STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

class AmqpConnectionFactory
{
    private const string SCHEME = 'scheme';
    private const string AMQP = 'amqp';
    private const string AMQPS = 'amqps';
    private const string SSL = 'ssl';
    private const string PEER_NAME = 'peer_name';
    private const array TLS_OPTIONS = [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
    ];
    private const string HOST = 'host';
    private const string PORT = 'port';
    private const string USER = 'user';
    private const string PASS = 'pass';
    private const string PATH = 'path';

    /**
     * @throws InfrastructureException If the connection URL is invalid.
     * @throws Exception If php-amqplib cannot initialize the connection.
     */
    public function open(#[SensitiveParameter] string $url): AMQPStreamConnection
    {
        $parts = $this->parseConnectionUrl($url);
        $tls = $parts[self::SCHEME] === self::AMQPS;
        $context = $tls ? stream_context_create([
            self::SSL => self::TLS_OPTIONS + [self::PEER_NAME => $parts[self::HOST]],
        ]) : null;
        $config = new AMQPConnectionConfig();
        $config->setIsLazy(true);

        return new AMQPStreamConnection(
            $parts[self::HOST],
            $parts[self::PORT] ?? ($tls ? 5671 : 5672),
            rawurldecode($parts[self::USER]),
            rawurldecode($parts[self::PASS]),
            rawurldecode(substr($parts[self::PATH], 1)),
            read_write_timeout: 10.0,
            context: $context,
            heartbeat: 4,
            config: $config,
        );
    }

    /** @return array{scheme: string, host: string, user: string, pass: string, path: string, port?: int}
     * @throws InfrastructureException
     */
    private function parseConnectionUrl(#[SensitiveParameter] string $url): array
    {
        $parts = parse_url($url);
        if (!isset($parts[self::HOST], $parts[self::USER], $parts[self::PASS], $parts[self::PATH])
            || !in_array($parts[self::SCHEME] ?? null, [self::AMQP, self::AMQPS], true)
        ) {
            throw new InfrastructureException(ErrorKey::BrokerUnavailable);
        }
        return $parts;
    }
}
