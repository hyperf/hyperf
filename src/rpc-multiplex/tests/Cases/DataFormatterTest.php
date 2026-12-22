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

namespace HyperfTest\RpcMultiplex\Cases;

use Hyperf\Codec\Json;
use Hyperf\Rpc\Context;
use Hyperf\Rpc\ErrorResponse;
use Hyperf\RpcClient\Exception\RequestException;
use Hyperf\RpcMultiplex\DataFormatter;
use PHPUnit\Framework\Attributes\CoversNothing;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[CoversNothing]
class DataFormatterTest extends AbstractTestCase
{
    public function testFetchErrorResponseWithoutThrowable()
    {
        $formatter = new DataFormatter(new Context());
        $data = Json::decode(Json::encode($formatter->formatErrorResponse(new ErrorResponse('1', 404, 'Not Found.', null))));

        try {
            $formatter->fetch($data);
            $this->fail('RequestException was not thrown.');
        } catch (RequestException $exception) {
            $this->assertSame('Not Found.', $exception->getMessage());
            $this->assertSame(404, $exception->getCode());
            $this->assertSame([], $exception->getThrowable());
            $this->assertSame('', $exception->getThrowableClassName());
        }
    }

    public function testFetchErrorResponseWithThrowable()
    {
        $formatter = new DataFormatter(new Context());
        $data = Json::decode(Json::encode($formatter->formatErrorResponse(new ErrorResponse('1', 500, 'Server Error.', new RuntimeException('Oops', 9)))));

        try {
            $formatter->fetch($data);
            $this->fail('RequestException was not thrown.');
        } catch (RequestException $exception) {
            $this->assertSame('Server Error.', $exception->getMessage());
            $this->assertSame(500, $exception->getCode());
            $this->assertSame(RuntimeException::class, $exception->getThrowableClassName());
            $this->assertSame('Oops', $exception->getThrowableMessage());
            $this->assertSame(9, $exception->getThrowableCode());
        }
    }
}
