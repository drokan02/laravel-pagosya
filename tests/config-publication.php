<?php

// Minimal stand-ins: exercise the real provider against a fake console dispatcher.
namespace Illuminate\Support {
    class ServiceProvider
    {
        public function __construct(protected $app) {}

        protected function publishes(array $paths, string $tag): void
        {
            $this->app->publications[$tag] = $paths;
        }

        protected function commands(array $commands): void {}
    }
}

namespace Illuminate\Console\Events {
    class CommandFinished
    {
        public function __construct(public string $command, public mixed $input, public mixed $output, public int $exitCode) {}
    }
}

namespace {
    use Drokan\PagosYa\PagosYaServiceProvider;
    use Illuminate\Console\Events\CommandFinished;

    require __DIR__ . '/../src/PagosYaServiceProvider.php';

    class FakeEvents
    {
        public array $listeners = [];

        public function listen(string $event, callable $listener): void
        {
            $this->listeners[$event][] = $listener;
        }

        public function dispatch(object $event): void
        {
            foreach ($this->listeners[$event::class] ?? [] as $listener) {
                $listener($event);
            }
        }
    }

    class FakeApp extends \ArrayObject
    {
        public array $publications = [];

        public function __construct(private bool $console = true)
        {
            parent::__construct(['events' => new FakeEvents()]);
        }

        public function runningInConsole(): bool
        {
            return $this->console;
        }
    }

    class FakeOutput
    {
        public array $messages = [];

        public function writeln(string $message): void
        {
            $this->messages[] = $message;
        }
    }

    function config_path(string $file): string
    {
        return $GLOBALS['testRoot'] . '/config/' . $file;
    }

    function assertSame(mixed $expected, mixed $actual): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException('Unexpected result.');
        }
    }

    function runCommand(FakeApp $app, string $command = 'package:discover', int $code = 0): FakeOutput
    {
        $output = new FakeOutput();
        $app['events']->dispatch(new CommandFinished($command, null, $output, $code));

        return $output;
    }

    $tests = [
        'Successful discovery publishes exact default config and creates directory' => function (FakeApp $app, string $path): void {
            $output = runCommand($app);
            assertSame(file_get_contents(__DIR__ . '/../config/pagosya.php'), file_get_contents($path));
            assertSame(1, count($output->messages));
        },
        'Existing config is preserved on repeated discovery' => function (FakeApp $app, string $path): void {
            runCommand($app);
            file_put_contents($path, '<?php return ["custom" => true];');
            $output = runCommand($app);
            assertSame('<?php return ["custom" => true];', file_get_contents($path));
            assertSame([], $output->messages);
        },
        'Other commands do not publish' => function (FakeApp $app, string $path): void {
            runCommand($app, 'config:clear');
            assertSame(false, file_exists($path));
        },
        'Failed discovery does not publish' => function (FakeApp $app, string $path): void {
            runCommand($app, 'package:discover', 1);
            assertSame(false, file_exists($path));
        },
        'Non-console boot does not publish or register listener' => function (FakeApp $app, string $path): void {
            $web = new FakeApp(false);
            (new PagosYaServiceProvider($web))->boot();
            runCommand($web);
            assertSame(false, file_exists($path));
            assertSame([], $web['events']->listeners);
        },
        'Blocked destination directory yields warning, not fatal error' => function (FakeApp $app, string $path): void {
            file_put_contents(dirname($path), 'not a directory');
            $output = runCommand($app);
            assertSame(false, file_exists($path));
            assertSame(1, count($output->messages));
        },
        'Manual publication tag remains registered' => function (FakeApp $app, string $path): void {
            assertSame([dirname(__DIR__) . '/src/../config/pagosya.php' => $path], $app->publications['pagosya-config']);
        },
    ];

    $failures = 0;
    foreach ($tests as $name => $test) {
        $GLOBALS['testRoot'] = sys_get_temp_dir() . '/pagosya-config-test-' . bin2hex(random_bytes(8));
        mkdir($GLOBALS['testRoot']);
        $path = config_path('pagosya.php');
        try {
            $app = new FakeApp();
            (new PagosYaServiceProvider($app))->boot();
            $test($app, $path);
            echo "PASS {$name}\n";
        } catch (\Throwable $e) {
            $failures++;
            echo "FAIL {$name}: {$e->getMessage()}\n";
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_dir(dirname($path))) {
                rmdir(dirname($path));
            } elseif (is_file(dirname($path))) {
                unlink(dirname($path));
            }
            rmdir($GLOBALS['testRoot']);
        }
    }

    echo sprintf("\n%d/%d configuration tests passed.\n", count($tests) - $failures, count($tests));
    exit($failures === 0 ? 0 : 1);
}
