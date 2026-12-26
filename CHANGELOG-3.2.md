# v3.2.10 - TBD

# v3.2.9 - 2026-12-22

## Added

- [#7798](https://github.com/hyperf/hyperf/pull/7798) Added option `session.options.cookie_secure` to configure the `Secure` attribute of session cookies. When it is `null` or not configured, the attribute is still detected from the request scheme.
- [#7849](https://github.com/hyperf/hyperf/pull/7849) Added support for streaming large file request bodies in `hyperf/guzzle`: file-backed PSR-7 bodies of at least 1 MB are passed to `Swoole\Coroutine\Http\Client::setData()` with an explicit length by `CoroutineHandler` and `PoolHandler`, instead of being loaded into memory. Streaming requires Swoole 6.3 or later; Swoole < 6.3 and the Swow engine fall back to sending the body as a string.

## Fixed

- [#7766](https://github.com/hyperf/hyperf/pull/7766) Fixed bug that `hyperf/nats` subscribers could not consume messages whose decoded payload is not a string, because `EncodedConnection` passed the decoded value to `Message::setBody()` and a `TypeError` was thrown. The decoded payload is now stored separately and can be read via `Message::getPayload()` and `Message::hasPayload()`; `getBody()` keeps the raw body for non-string payloads, while string payloads are still written back to the body for backward compatibility.
- [#7856](https://github.com/hyperf/hyperf/pull/7856) Fixed bug that `hyperf/redis` could return a connection to the pool while it was unauthenticated or still selecting a wrong database, by validating the results of `auth()` and `select()` on reconnect, tracking `select(0)` correctly and restoring the configured database on release. Connections which fail to restore their database are marked as invalid.
- [#7862](https://github.com/hyperf/hyperf/pull/7862) Fixed bug that gRPC clients with different `client_count` in the same coroutine share the selected connection index, which caused `Undefined array key` and `Call to a member function isRunning() on null` errors, by keeping the selection per client instance.
- [#7863](https://github.com/hyperf/hyperf/pull/7863) Fixed operator confusion in database query helpers and quadratic validation paths.
- [#7870](https://github.com/hyperf/hyperf/pull/7870) Fixed bug that `hyperf/rpc-multiplex` clients threw a `TypeError` instead of `Hyperf\RpcClient\Exception\RequestException` when the server returned an error without exception data, such as `Not Found.` for an unknown path. Note that `RequestException::getThrowableClassName()` now returns an empty string instead of triggering an undefined array key warning when no throwable data is available.
- [#7873](https://github.com/hyperf/hyperf/pull/7873) Fixed bug that `Hyperf\Engine\Channel` and `Swoole\Coroutine\Channel` consumers could misread a stale `errCode` left by a previous timed-out or closed `pop()`/`push()`, because newer Swoole versions no longer reset it after success. `Mutex`, `Coordinator`, `Caller`, `Waiter`, `http2-client`, `amqp`, `kafka`, `tracer`, `grpc-client` and `config-apollo` now check the return value of `pop()`/`push()` first and only inspect `isClosing()`/`isTimeout()` right after a failure. `Caller` and `Waiter` treat a `false` return that is neither closed nor timed out as valid data, because their channels may legitimately carry `false`; the other consumers report an unknown channel error instead of silently treating it as success or timeout.

# v3.2.8 - 2026-12-10

## Added

- [#7818](https://github.com/hyperf/hyperf/pull/7818) Added `yaml_dir` config for `hyperf/swagger`, which generates a `<server>.yaml` document for each server when configured.

## Optimized

- [#7818](https://github.com/hyperf/hyperf/pull/7818) Supported PHP 8.5 by upgrading `zircote/swagger-php` to `^4.6 || ^6.0` (6.x is used by default, as 4.x does not support PHP 8.5), and added a compatibility test matrix for PHP 8.2, 8.4 and 8.5. Note that `Property`, `QueryParameter` and `RequestBody` now forward their arguments by name, so vendor extensions (`x`) and attachables stay correct across swagger-php versions.

## Fixed

- [#7800](https://github.com/hyperf/hyperf/pull/7800) Fixed bug that `Hyperf\WebSocketServer\Sender::push()` and `disconnect()` always returned `true` even when the frame was not sent in async server mode. `Sender::__call()` now returns `false` when the connection is not active in `SWOOLE_PROCESS` mode; in `SWOOLE_BASE` mode it still falls back to a pipe message and returns `true`, because the fd may be owned by another worker. Test coverage for both modes was added in [#7801](https://github.com/hyperf/hyperf/pull/7801).
- [#7818](https://github.com/hyperf/hyperf/pull/7818) Fixed the PHPStan error `function.resultUnused` reported by PHPStan 2.0 for `Hyperf\ViewEngine\Concern\ManagesComponents::endSlot()`, by removing an unused `last()` call that had no effect.
- [#7858](https://github.com/hyperf/hyperf/pull/7858) Fixed an unauthenticated path traversal vulnerability in the Swagger server, which was introduced in [#5404](https://github.com/hyperf/hyperf/pull/5404) and first released in v3.0.7, by resolving the requested metadata path with `realpath()` and only serving regular files located inside the configured `json_dir`. Note that the Swagger server now binds to `127.0.0.1` by default via `swagger.host`, and it is disabled by default in the published config.

# v3.2.7 - 2026-12-04

## Fixed

- [#7832](https://github.com/hyperf/hyperf/pull/7832) Fixed `insertGetId` failing with `TypeError` for the ODBC connection of `database-sqlserver`.
- [#7834](https://github.com/hyperf/hyperf/pull/7834) Fixed bug that the `ascii` validation rule treats arrays as valid and crashes on objects, by rejecting non-string and non-numeric values defensively. Note that `null`, boolean values, arrays and objects (including `Stringable` instances) now fail the rule, instead of being accepted or throwing a `TypeError`.
- [#7837](https://github.com/hyperf/hyperf/pull/7837) Fixed bug that `Model::toArray()` triggers a PHP 8.5 deprecation warning when `UPDATED_AT` is set to `null`, by filtering null timestamp columns in `Model::getDates()`.
- [#7840](https://github.com/hyperf/hyperf/pull/7840) Fixed bug that `SwowServer` cannot start an HTTP server when using Swow 2.x, because the HTTP server no longer extends `Swow\Socket`.
- [#7847](https://github.com/hyperf/hyperf/pull/7847) Fixed SQLite schema commands validation which never worked due to a non-existent connection class, by comparing the connection driver name instead. Note that `dropForeign()` and multiple `dropColumn`/`renameColumn` calls in a single modification now throw a `BadMethodCallException` on SQLite instead of silently succeeding without effect.

## Added

- [#7806](https://github.com/hyperf/hyperf/pull/7806) Added support for repeatable `CacheEvict` annotations, so a method can evict multiple cache rules in declaration order. Note that the value stored in `AnnotationCollector` is now always a `MultipleAnnotation`, even when only one `CacheEvict` is declared.
- [#7843](https://github.com/hyperf/hyperf/pull/7843) Added the `cloud_name` option to the factories of `nacos` and `config-nacos`, which is used to enable aliyun mse signature for grpc clients.

## Optimized

- [#7848](https://github.com/hyperf/hyperf/pull/7848) Added return types to `Hyperf\Serializer\Serializer::normalize()` and `denormalize()` to align with the Symfony serializer interfaces. Note that subclasses overriding these methods must now declare compatible return types, and empty countable traversables other than `ArrayObject` are normalized to `[]` instead of being returned as-is.

# v3.2.6 - 2026-11-14

## Fixed

- [#7805](https://github.com/hyperf/hyperf/pull/7805) Fixed an issue where second-level scheduled tasks could begin their cycle at a non-aligned offset instead of the start of the minute.
- [#7820](https://github.com/hyperf/hyperf/pull/7820) Fixed bug that command cannot work for `PHP 8.5`.
- [#7821](https://github.com/hyperf/hyperf/pull/7821) Fixed PHP 8.1 deprecation warnings caused by null array offsets in `BelongsTo` and `MorphTo` relationships.
- [#7829](https://github.com/hyperf/hyperf/pull/7829) Fixed bug that `Hyperf\Crontab\Strategy\Executor` triggers a deprecation warning by calling `Carbon::floatDiffInRealSeconds()`.
- [#7830](https://github.com/hyperf/hyperf/pull/7830) Fixed crontab command tasks closing worker-exit coordinator and failing other tasks.

## Optimized

- [#7824](https://github.com/hyperf/hyperf/pull/7824) Avoid broadcasting configuration to the current process when using `config-center`.
- [#7833](https://github.com/hyperf/hyperf/pull/7833) Optimized the constraint of `egulias/email-validator` to `^3.0 || ^4.0` for `hyperf/validation`.

## Added

- [#7819](https://github.com/hyperf/hyperf/pull/7819) Added `databases.{name}.lazy` for delayed pool acquisition in `hyperf/db-connection`. Built-in drivers provide IO-free query metadata; custom drivers can register metadata through `Connection::resolverFor()` or fall back to a pinned real connection.
- [#7819](https://github.com/hyperf/hyperf/pull/7819) Added `databases.{name}.release_after_use` (implies `lazy`). Connections are returned after complete operations, including `insertGetId()`, while transactions, active cursors, nested calls and sticky writes keep their lease. Query logs belong to the logical session. Raw handles and unknown driver APIs pin the lease and invalidate the physical connection before reuse.
- [#7819](https://github.com/hyperf/hyperf/pull/7819) Added `Db::withConnection()` for bounded session commands and `Db::withReleaseAfterUse()` for nested coroutine-local policies with exception-safe restoration. `Db::enableReleaseAfterUse()`, `disableReleaseAfterUse()` and `resetReleaseAfterUse()` change the default in the current worker; existing eager handles retain their original lifecycle. Closed sessions reject reuse. See `src/db-connection/README.md` for lifecycle and driver extension contracts.
- [#7819](https://github.com/hyperf/hyperf/pull/7819) Pooled connections now restore query grammar, processor, table prefix, database name and Schema initialization state on return, including eager connections. Per-coroutine compilation changes no longer carry into the next borrower. Query compilation does not initialize optional Schema support.

# v3.2.5 - 2026-09-15

## Optimized

- [#7779](https://github.com/hyperf/hyperf/pull/7779) Remove useless `$filename` for `Hyperf\Memory\LockManager`.
- [#7779](https://github.com/hyperf/hyperf/pull/7779) Enhance `validateStartsWith` `validateUppercase` and `validateEndsWith` to be type-safe and defensive.
- [#7803](https://github.com/hyperf/hyperf/pull/7803) Use explicit variadic params instead of `func_get_args()` in `HasAttributes::isDirty/isClean/wasChanged`.
- [#7808](https://github.com/hyperf/hyperf/pull/7808) Optimized AMQP consumer to log an error and automatically expand `concurrent.limit` when it is less than `qos.prefetch_count`, to avoid `AMQPInvalidFrameException`.

# v3.2.4 - 2026-08-10

## Added

- [#7792](https://github.com/hyperf/hyperf/pull/7792) Added function `Hyperf\Support\assert_instanceof()`.

## Optimized

- [#7790](https://github.com/hyperf/hyperf/pull/7790) Support nacos v1 v2 and v3 for reading hosts from instance list.
- [#7796](https://github.com/hyperf/hyperf/pull/7796) Optimized race condition in StreamHandler when creating log directory under coroutine concurrency.

# v3.2.3 - 2026-07-29

## Added

- [#7783](https://github.com/hyperf/hyperf/pull/7783) Added function `Hyperf\Support\existent`.

## Fixed

- [#7782](https://github.com/hyperf/hyperf/pull/7782) Fixed incorrect @property type in generated models, such as `@property int $id` -> `@property ?int $id`.
- [#7784](https://github.com/hyperf/hyperf/pull/7784) [#7785](https://github.com/hyperf/hyperf/pull/7785) Fixed phpdoc for `Hyperf\ModelCache\Cacheable`.
- [#7786](https://github.com/hyperf/hyperf/pull/7786) Fixed phpdocs for `Hyperf\Database\Model\Builder`.
- [#7788](https://github.com/hyperf/hyperf/pull/7788) Fixed bug that `MorphTo` relationships eager loading specific columns.

# v3.2.2 - 2026-07-26

## Removed

- [#7778](https://github.com/hyperf/hyperf/pull/7778) Removed deprecated code, including `ConsumerProcess::$queue` backward compatibility, `forceIndexes()` (use `forceIndex()`), `str_replace_once()` (use `strReplaceOnce()`), `ClassLoader::loadDotenv()`, `GrpcClient::hanldeNaming()`, the watcher legacy config fallback, and the deprecated `RuleCollector`, `Tracer\Adapter\HttpClientFactory`, `Tracer\Aspect\JsonRpcAspect`, and `ViewEngine\Contract\Enumerable` aliases.

## Fixed

- [#7768](https://github.com/hyperf/hyperf/pull/7768) Fixed bug that `Hyperf\Validation\Concerns\ValidatesAttributes::validateMultipleOf` cannot support `float`.
- [#7771](https://github.com/hyperf/hyperf/pull/7771) Fixed bug that `gen:migration-from-database` cannot work.
- [#7774](https://github.com/hyperf/hyperf/pull/7774) Fixed bug that `Hyperf\Di\ScanHandler\ProcScanHandler` cannot work.

# v3.2.1 - 2026-06-15

## Fixed

- [#7760](https://github.com/hyperf/hyperf/pull/7760) Fixed bug that `ModelRewriteInheritanceVisitor` cannot work for command `gen:model`.

## Added

- [#7759](https://github.com/hyperf/hyperf/pull/7759) Added `Hyperf\Logger\Handler\StreamHandler` which don't contain `set_error_handler`.

## Optimized

- [#7761](https://github.com/hyperf/hyperf/pull/7761) Optimized `Hyperf\Coordinator\Timer::tick()` to run the callback inside `Hyperf\Coroutine\wait()` so it executes in a properly managed coroutine context.
- [#7761](https://github.com/hyperf/hyperf/pull/7761) Optimize the `wait()` method to check whether `Hyperf\Coroutine\Waiter` exists in the `Container`.

# v3.2.0 - 2026-06-07

## Break Changes

1. The BC of Carbon component
   - `Carbon::createFromTimestamp()` don't read the default timezone by `date_default_timezone_get()` for `v3.0`.
   - `Carbon::diffInDays()` no longer returns an absolute value by default. Use the `$absolute` parameter to control whether the result is absolute.

2. [#7625](https://github.com/hyperf/hyperf/pull/7625) Renamed `JobInterface::getQueueName()` to `getPoolName()` in async-queue component for terminology consistency.

```php
<?php
// Before
class CustomJob extends \Hyperf\AsyncQueue\Job
{
    public function getQueueName(): string
    {
        return 'custom';
    }
}

// After
class CustomJob extends \Hyperf\AsyncQueue\Job
{
    public function getPoolName(): string
    {
        return 'custom';
    }
}
```

```php
<?php

use Carbon\Carbon;

$t = time();

# The break usage
Carbon::createFromTimestamp($t, date_default_timezone_get());

# The correct usage
Carbon::createFromTimestamp($t, date_default_timezone_get());
```

3. The `logger` configuration structure has been changed. Please refer to [#7563](https://github.com/hyperf/hyperf/pull/7563).

```php
<?php

// Before
return [
    'default' => [
        'driver' => 'daily',
        'path' => BASE_PATH . '/runtime/logs/hyperf.log',
        'level' => env('LOG_LEVEL', 'debug'),
        'days' => 7,
    ],
];

// After
return [
    'default' => 'default',
    'channels' => [
        'default' => [
            'driver' => 'daily',
            'path' => BASE_PATH . '/runtime/logs/hyperf.log',
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 7,
        ],
        // Add your custom channels here
    ],
];
```

4. The `cache` configuration structure has been changed. Please refer to [#7594](https://github.com/hyperf/hyperf/pull/7594).

```php
<?php
// Before
return [
    'default' => [
        'driver' => RedisDriver::class,
        'packer' => PhpSerializerPacker::class,
        'prefix' => 'c:',
    ],
];

// After
return [
    'default' => env('CACHE_DRIVER', 'default'),
    'stores' => [
        'default' => [
            'driver' => RedisDriver::class,
            'packer' => PhpSerializerPacker::class,
            'prefix' => 'c:',
        ],
    ],
];
```

5. Added dependencies when using `swow`.

`config/autoload/dependencies.php`

```php
<?php
use Hyperf\Contract\ResponseEmitterInterface;
use Hyperf\Engine\ResponseEmitter;

return [
    ResponseEmitterInterface::class => ResponseEmitter::class,
];
```

## Warn

1. If you have upgraded to PHP 8.4, please note that both the `fgetcsv` and `fputcsv` methods now require providing a default value for the `escape` parameter.

```
fputcsv($fp, $fields) must be changed to fputcsv($fp, $fields, escape: '')
fgetcsv($fp) must be changed to fgetcsv($fp, escape: '')
```

## Dependencies Upgrade

- Upgrade the php version to `>=8.2`
- Upgrade the `elasticsearch/elasticsearch` version to `^8.0 || ^9.0`
- Upgrade the `nikic/php-parser` version to `5.6`
- Upgrade the `symfony/*` components to `^6.0 || ^7.0`
- Upgrade the `phpunit/phpunit` version to `^11.0`
- Upgrade the version of `google/protobuf` to `^3.6.1 || ^4.2`.
- Upgrade the version of `guzzlehttp/guzzle` to `^7.0`.

## Removed

- [#7278](https://github.com/hyperf/hyperf/pull/7278) Removed abandoned `laminas/laminas-mime` package.
- [#7573](https://github.com/hyperf/hyperf/pull/7573) Removed deprecated `Hyperf\Serializer\Contract\CacheableSupportsMethodInterface` interface.
- [#7609](https://github.com/hyperf/hyperf/pull/7609) Removed backward compatibility code from `Hyperf\AsyncQueue\JobMessage` serialization.
- [#7610](https://github.com/hyperf/hyperf/pull/7610) Removed deprecated code scheduled for v3.2 removal, including Collection backward compatibility, ProxyTrait parameter mapping, `ResumeExitCoordinatorListener`, SocketIO Future `flag` parameter, and WebSocket `HandeShakeException` typo alias.

## Optimized

- [#6804](https://github.com/hyperf/hyperf/pull/6804) Optimized the code for reading contents from file when using `Hyperf\Di\ReflectionManager::getAllClassesByFinder()`.
- [#7142](https://github.com/hyperf/hyperf/pull/7142) Enhance array shuffle method to support custom random engines.
- [#7431](https://github.com/hyperf/hyperf/pull/7431) Optimized the `toCssClasses` and `toCssStyles` methods by directly using the input array to simplify the code logic.
- [#7523](https://github.com/hyperf/hyperf/pull/7523) Modernize array utilities and JSON validation using PHP 8.4+ functions with polyfills.
- [#7620](https://github.com/hyperf/hyperf/pull/7620) Added Symfony 7.4 compatibility with batch command registration.
- [#7653](https://github.com/hyperf/hyperf/pull/7653) Improved `Parser::parseResponse` return value format by replacing `Grpc\StringifyAble` with `Google\Rpc\Status` objects for better standardization and code readability.
- [#7658](https://github.com/hyperf/hyperf/pull/7658) Optimized event listener provider by adding cache for non-anonymous event classes to avoid repeated listener resolution.

## Added

- [#6538](https://github.com/hyperf/hyperf/pull/6538) Support to specify the queue name based on the `job`.
- [#6591](https://github.com/hyperf/hyperf/pull/6591) Support `v3.0` for `nesbot/carbon`.
- [#6761](https://github.com/hyperf/hyperf/pull/6761) Added `toJson` method to `Hyperf\Contract\Jsonable`.
- [#6794](https://github.com/hyperf/hyperf/pull/6794) feat: Add Htmlable contract interface for HTTP responses.
- [#7019](https://github.com/hyperf/hyperf/pull/7019) Added PDO subclass support for PHP 8.4.
- [#7198](https://github.com/hyperf/hyperf/pull/7198) Added connection name to `QueryException`.
- [#7202](https://github.com/hyperf/hyperf/pull/7202) Added support for elasticsearch `8.x`.
- [#7629](https://github.com/hyperf/hyperf/pull/7629) Added support for elasticsearch `9.x`.
- [#7214](https://github.com/hyperf/hyperf/pull/7214) Improve `Hyperf\Support\Fluent`.
- [#7247](https://github.com/hyperf/hyperf/pull/7247) Added `Hyperf\Pipeline\Pipeline::finally()`.
- [#7274](https://github.com/hyperf/hyperf/pull/7274) Support to take multiple items for `shift()` and `pop()` in `Hyperf\Collection\Collection`.
- [#7302](https://github.com/hyperf/hyperf/pull/7302) Added `partition()` and `reject()` to `Hyperf\Collection\Arr`.
- [#7312](https://github.com/hyperf/hyperf/pull/7312) Added `Macroable` support to `Hyperf\Context\Context`.
- [#7605](https://github.com/hyperf/hyperf/pull/7605) Added `NonCoroutine` attribute for flexible test execution control.
- [#7618](https://github.com/hyperf/hyperf/pull/7618) Added a new registration mode for async queue consumer processes that supports automatic registration based on configuration, eliminating the need for manual process registration in `config/autoload/processes.php`.
- [#7621](https://github.com/hyperf/hyperf/pull/7621) Added timestamp prefix to `StdoutLogger` output format.
- [#7717](https://github.com/hyperf/hyperf/pull/7717) Added package `database-sqlserver`.

## Changed

- [#6760](https://github.com/hyperf/hyperf/pull/6760) Changed the default type of `deleted_at` to `datetime` for `hyperf/database`.
- [#7208](https://github.com/hyperf/hyperf/pull/7208) Throw exceptions when the value is smaller than zero for `Hyperf\Database\Query\Builder::limit()`.
- [#7372](https://github.com/hyperf/hyperf/pull/7372) Use empty string as `escape` for function `str_getcsv`.
- [#7462](https://github.com/hyperf/hyperf/pull/7462) Replaced `influxdb/influxdb-php` into `influxdata/influxdb-client-php`.
- [#7563](https://github.com/hyperf/hyperf/pull/7563) Changed the `logger` configuration structure.
- [#7594](https://github.com/hyperf/hyperf/pull/7594) Changed the `cache` configuration structure.
- [#7615](https://github.com/hyperf/hyperf/pull/7615) Renamed `$queue` property to `$pool` in `ConsumerProcess` for async-queue component.
- [#7625](https://github.com/hyperf/hyperf/pull/7625) Renamed `getQueueName()` to `getPoolName()` in async-queue component for terminology consistency.
- [#7714](https://github.com/hyperf/hyperf/pull/7714) Don't support Monolog 2.x, only 3.x is supported.

## Fixed

- [#6934](https://github.com/hyperf/hyperf/pull/6934) Fixed bug that `sortByMany()` don't return the same result like `sortBy()`.
