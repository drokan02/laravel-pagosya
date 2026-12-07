<?php

namespace Drokan\PagosYa\Console;

use Drokan\PagosYa\Exceptions\PagosYaException;
use Drokan\PagosYa\PagosYaClient;
use Illuminate\Console\Command;

class SandboxCheckCommand extends Command
{
    protected $signature = 'pagosya:sandbox {--amount=10 : Monto en BOB} {--white-label : QR sin sello}';
    protected $description = 'Genera un checkout ficticio y guarda su QR PNG sin exponer credenciales';

    public function handle(PagosYaClient $client): int
    {
        try {
            if (!$client->isSandbox()) {
                $this->error('Este comando solo se ejecuta en Sandbox.');

                return self::FAILURE;
            }

            $reference = 'TEST-' . bin2hex(random_bytes(12));
            $data = [
                'amount' => $this->option('amount'),
                'order_id' => $reference,
                'success_url' => config('pagosya.success_url') ?: rtrim(config('app.url', 'http://localhost'), '/') . '/pago/exitoso',
                'cancel_url' => config('pagosya.cancel_url') ?: rtrim(config('app.url', 'http://localhost'), '/') . '/pago/cancelado',
                'expiration_minutes' => 5,
            ];

            if ($this->option('white-label')) {
                $data['branding_mode'] = 'white_label';
            }

            $response = $client->create($data);

            if (($response['environment'] ?? null) !== 'sandbox' || ($response['livemode'] ?? null) !== false) {
                throw new PagosYaException('La respuesta no confirma un entorno ficticio.');
            }

            $image = $response['qr']['data_url'] ?? $response['qr_image'] ?? '';
            $binary = is_string($image) && str_starts_with($image, 'data:image/png;base64,') ? base64_decode(substr($image, strlen('data:image/png;base64,')), true) : false;

            if ($binary === false || !str_starts_with($binary, "\x89PNG\r\n\x1a\n")) {
                throw new PagosYaException('La respuesta no contiene una imagen PNG válida.');
            }

            $directory = storage_path('app/pagosya');

            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new PagosYaException('No se pudo crear el directorio de QR.');
            }

            $path = $directory . '/' . $reference . '.png';

            if (file_put_contents($path, $binary, LOCK_EX) === false) {
                throw new PagosYaException('No se pudo guardar la imagen.');
            }

            $this->info('Checkout Sandbox creado. QR ficticio, no pagable.');
            $this->table(['Campo', 'Valor'], [
                ['checkout_id', $response['checkout_id'] ?? $response['id']],
                ['order_id', $response['order_id'] ?? $reference],
                ['status', $response['status'] ?? 'no informado'],
                ['environment', $response['environment']],
                ['PNG', $path],
            ]);

            return self::SUCCESS;
        } catch (PagosYaException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
