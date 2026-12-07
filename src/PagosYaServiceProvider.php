<?php

namespace Drokan\PagosYa;

use Drokan\PagosYa\Console\SandboxCheckCommand;
use Drokan\PagosYa\Transport\LaravelTransport;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

class PagosYaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/pagosya.php', 'pagosya');
        $this->app->singleton(PagosYaClient::class, function ($app) {
            $config = $app['config']->get('pagosya', []);

            return new PagosYaClient(new LaravelTransport($app->make(Factory::class), (int) ($config['timeout'] ?? 15)), $config);
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/pagosya.php' => config_path('pagosya.php')], 'pagosya-config');
            $this->commands([SandboxCheckCommand::class]);
            $this->app['events']->listen(CommandFinished::class, function (CommandFinished $event): void {
                if ($event->command !== 'package:discover' || $event->exitCode !== 0) {
                    return;
                }

                $this->publishConfigAutomatically($event);
            });
        }
    }

    private function publishConfigAutomatically(CommandFinished $event): void
    {
        $source = __DIR__ . '/../config/pagosya.php';
        $destination = config_path('pagosya.php');

        if (file_exists($destination) || is_link($destination)) {
            return;
        }

        $directory = dirname($destination);

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            $event->output->writeln('<comment>PagosYa: no se pudo crear el directorio de configuración.</comment>');

            return;
        }

        $contents = @file_get_contents($source);

        if ($contents === false) {
            $event->output->writeln('<comment>PagosYa: no se pudo leer la configuración del paquete.</comment>');

            return;
        }

        // Exclusive creation prevents overwriting even during concurrent installs.
        $file = @fopen($destination, 'xb');

        if ($file === false) {
            if (!file_exists($destination) && !is_link($destination)) {
                $event->output->writeln('<comment>PagosYa: no se pudo publicar config/pagosya.php. Revisa los permisos y ejecuta vendor:publish --tag=pagosya-config.</comment>');
            }

            return;
        }

        $written = @fwrite($file, $contents);
        $closed = @fclose($file);

        if ($written !== strlen($contents) || !$closed) {
            @unlink($destination);
            $event->output->writeln('<comment>PagosYa: no se pudo completar la publicación de la configuración.</comment>');

            return;
        }

        $event->output->writeln('<info>PagosYa: configuración publicada en config/pagosya.php.</info>');
    }
}
