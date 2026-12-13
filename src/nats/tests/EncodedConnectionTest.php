<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace HyperfTest\Nats;

use Hyperf\Nats\ConnectionOptions;
use Hyperf\Nats\EncodedConnection;
use Hyperf\Nats\Encoders\JSONEncoder;
use Hyperf\Nats\Message;
use Hyperf\Support\Reflection\ClassInvoker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(EncodedConnection::class)]
class EncodedConnectionTest extends TestCase
{
    public function testDecodeStoresArrayPayloadAndKeepsRawBody(): void
    {
        $message = $this->decode('{"id":"Hyperf"}');

        self::assertTrue($message->hasPayload());
        self::assertSame(['id' => 'Hyperf'], $message->getPayload());
        self::assertSame('{"id":"Hyperf"}', $message->getBody());
    }

    public function testDecodeReplacesBodyWhenPayloadIsString(): void
    {
        $message = $this->decode('"Hyperf"');

        self::assertTrue($message->hasPayload());
        self::assertSame('Hyperf', $message->getPayload());
        self::assertSame('Hyperf', $message->getBody());
    }

    public function testDecodeStoresNullPayload(): void
    {
        $message = $this->decode('null');

        self::assertTrue($message->hasPayload());
        self::assertNull($message->getPayload());
        self::assertSame('null', $message->getBody());
    }

    public function testDecodeStoresScalarPayloadWithoutReplacingBody(): void
    {
        $message = $this->decode('123');

        self::assertTrue($message->hasPayload());
        self::assertSame(123, $message->getPayload());
        self::assertSame('123', $message->getBody());
    }

    private function decode(string $body): Message
    {
        $connection = new EncodedConnection(new ConnectionOptions(), new JSONEncoder());
        $message = new Message('hyperf', $body, '1', $connection);

        (new ClassInvoker($connection))->decodeMessage($message);

        return $message;
    }
}
