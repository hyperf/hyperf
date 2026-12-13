# Signal Handler

The signal handler automatically registers with the signal manager after the `Worker` process and `Custom` process are started.

## Installation

```
composer require hyperf/signal
```

## Publish Configuration

You can publish the default configuration file to your project using the following command:

```bash
php bin/hyperf.php vendor:publish hyperf/signal
```

## Adding Handlers

Below, we listen for the `SIGTERM` signal of the `Worker` process. When the signal is received, we print the signal value.

```php
<?php

declare(strict_types=1);

namespace App\Signal;

use Hyperf\Signal\Annotation\Signal;
use Hyperf\Signal\SignalHandlerInterface;

#[Signal]
class TermSignalHandler implements SignalHandlerInterface
{
    public function listen(): array
    {
        return [
            [SignalHandlerInterface::WORKER, SIGTERM],
        ];
    }

    public function handle(int $signal): void
    {
        var_dump($signal);
    }
}
```

Since the `SIGTERM` signal received by the Worker process cannot be exited normally after being caught, users can directly `Ctrl + C` to exit, or modify the `config/autoload/signal.php` configuration as follows:

> WorkerStopHandler is not suitable for CoroutineServer. If needed, please implement it yourself.

```php
<?php

declare(strict_types=1);

return [
    'handlers' => [
        Hyperf\Signal\Handler\WorkerStopHandler::class => PHP_INT_MIN
    ],
    'timeout' => 5.0,
];
```

After the `WorkerStopHandler` is triggered, the current process will be closed after the [max_wait_time](https://wiki.swoole.com/#/server/setting?id=max_wait_time) configuration time is exceeded.

## Configuration Example for Coroutine-style Server Listener

> The default listeners above are adapted to asynchronous-style services. If you need to use them in a coroutine-style service, you can follow the custom configuration below:

```php
<?php

declare(strict_types=1);

namespace App\Kernel\Signal;

use Hyperf\Contract\ConfigInterface;
use Hyperf\Process\ProcessManager;
use Hyperf\Server\ServerManager;
use Hyperf\Signal\SignalHandlerInterface;
use Psr\Container\ContainerInterface;

class CoroutineServerStopHandler implements SignalHandlerInterface
{

    protected ContainerInterface $container;

    protected ConfigInterface $config;

    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        $this->config = $container->get(ConfigInterface::class);
    }

    public function listen(): array
    {
        // There will only be one Worker process in the coroutine style, so we only need to listen to WORKER here.
        return [
            [self::WORKER, SIGTERM],
            [self::WORKER, SIGINT],
        ];
    }

    public function handle(int $signal): void
    {
        ProcessManager::setRunning(false);

        foreach (ServerManager::list() as [$type, $server]) {
            // Loop through and shut down started services
            $server->shutdown();
        }
    }
}
```
