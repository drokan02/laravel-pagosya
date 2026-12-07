<?php

namespace Drokan\PagosYa;

use Drokan\PagosYa\Contracts\TransportInterface;
use Drokan\PagosYa\Enums\BrandingMode;
use Drokan\PagosYa\Enums\PaymentStatus;
use Drokan\PagosYa\Exceptions\PagosYaException;

class PagosYaClient
{
    private const BASE_URL = 'https://nbjwpakpimrqfocsxkda.supabase.co/functions/v1';

    public function __construct(private readonly TransportInterface $transport, private readonly array $config = [])
    {
    }

    public function isSandbox(): bool
    {
        return match ($this->config['environment'] ?? 'sandbox') {
            'sandbox' => true,
            'production' => false,
            default => throw new PagosYaException('El ambiente debe ser sandbox o production.'),
        };
    }

    public function create(array $data): array
    {
        $sandbox = $this->isSandbox();
        $amount = $data['amount'] ?? null;

        if ((!is_int($amount) && !is_float($amount) && !is_string($amount)) || !is_numeric($amount) || !is_finite((float) $amount) || (float) $amount <= 0 || abs((float) $amount - round((float) $amount, 2)) > 0.00000001) {
            throw new PagosYaException('El monto debe ser positivo y tener hasta dos decimales.');
        }

        $currency = $data['currency'] ?? 'BOB';
        $orderId = $data['order_id'] ?? null;
        $expiration = $data['expiration_minutes'] ?? $this->config['expiration_minutes'] ?? 5;
        $branding = $data['branding_mode'] ?? $this->config['branding_mode'] ?? null;
        $branding = $branding instanceof BrandingMode ? $branding->value : $branding;

        if ($currency !== 'BOB') {
            throw new PagosYaException('La moneda admitida por esta integración es BOB.');
        }

        if ($orderId !== null && (!is_string($orderId) || !preg_match('/\A[A-Za-z0-9._-]{1,120}\z/', $orderId))) {
            throw new PagosYaException('La referencia admite hasta 120 caracteres: letras, números, punto, guion y guion bajo.');
        }

        if (!is_int($expiration) || $expiration < 1 || ($sandbox && ($expiration < 5 || $expiration > 1440)) || (!$sandbox && $expiration > 5)) {
            throw new PagosYaException('Vigencia inválida: Sandbox 5–1440 minutos; producción 1–5 minutos.');
        }

        if ($branding !== null && (!$sandbox || $branding !== BrandingMode::WhiteLabel->value)) {
            throw new PagosYaException('branding_mode solo admite white_label en Sandbox. En producción lo define tu cuenta.');
        }

        $payload = [
            'amount' => (float) $amount,
            'currency' => $currency,
            'success_url' => $this->returnUrl($data['success_url'] ?? $this->config['success_url'] ?? null, 'success_url'),
            'cancel_url' => $this->returnUrl($data['cancel_url'] ?? $this->config['cancel_url'] ?? null, 'cancel_url'),
            'expiration_minutes' => $expiration,
        ];

        if ($orderId !== null) {
            $payload['order_id'] = $orderId;
        }

        foreach (['customer', 'metadata'] as $field) {
            if (array_key_exists($field, $data)) {
                if (!is_array($data[$field]) && !is_object($data[$field])) {
                    throw new PagosYaException("{$field} debe ser un objeto JSON.");
                }

                $payload[$field] = (object) $data[$field];
            }
        }

        if ($branding !== null) {
            $payload['branding_mode'] = $branding;
        }

        $endpoint = $sandbox ? 'sandbox-create-checkout' : 'create-external-checkout';
        $result = $this->send('POST', $this->baseUrl() . '/' . $endpoint, $this->salesKey(), $payload);

        if (!is_string($result['checkout_id'] ?? $result['id'] ?? null)) {
            throw new PagosYaException('Respuesta sin identificador de checkout. No repitas automáticamente el cobro.');
        }

        return $result;
    }

    public function status(string $statusUrl): array
    {
        $this->requireProduction();
        $base = parse_url($this->baseUrl());
        $url = parse_url($statusUrl);

        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || strcasecmp($url['host'] ?? '', $base['host']) !== 0 || ($url['port'] ?? 443) !== 443 || isset($url['user']) || isset($url['pass']) || isset($url['fragment']) || !preg_match('#\A' . preg_quote(rtrim($base['path'], '/'), '#') . '/[A-Za-z0-9_/-]+\z#', $url['path'] ?? '')) {
            throw new PagosYaException('status_url no pertenece al origen y ruta de API permitidos.');
        }

        return $this->send('GET', $statusUrl, $this->salesKey());
    }

    public function isCompleted(array $payment): bool
    {
        return ($payment['status'] ?? null) === PaymentStatus::Completed->value;
    }

    public function verifyWebhook(string $rawBody, ?string $signature): bool
    {
        $secret = $this->config['webhook_secret'] ?? null;

        if (!is_string($secret) || trim($secret) === '' || !is_string($signature) || !preg_match('/\A[0-9a-fA-F]{64}\z/', $signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower($signature));
    }

    public function billingSummary(): array
    {
        return $this->billing('summary');
    }

    public function invoices(int $limit = 50, int $offset = 0): array
    {
        return $this->billing('invoices', $this->pagination($limit, $offset));
    }

    public function invoice(string $invoiceId): array
    {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $invoiceId)) {
            throw new PagosYaException('El identificador de factura debe ser un UUID.');
        }

        return $this->billing('invoice', ['invoice_id' => $invoiceId]);
    }

    public function ledger(int $limit = 50, int $offset = 0): array
    {
        return $this->billing('ledger', $this->pagination($limit, $offset));
    }

    private function billing(string $resource, array $params = []): array
    {
        $this->requireProduction();
        $token = $this->config['billing_token'] ?? null;

        if (!is_string($token) || trim($token) === '' || $token === ($this->config['api_key'] ?? null)) {
            throw new PagosYaException('Configura una credencial de facturación independiente.');
        }

        return $this->send('GET', $this->baseUrl() . '/commission-external', $token, ['resource' => $resource, ...$params]);
    }

    private function pagination(int $limit, int $offset): array
    {
        if ($limit < 1 || $limit > 100 || $offset < 0 || $offset > 100000) {
            throw new PagosYaException('Paginación inválida.');
        }

        return ['limit' => $limit, 'offset' => $offset];
    }

    private function salesKey(): string
    {
        $key = $this->config['api_key'] ?? null;
        $prefix = $this->isSandbox() ? 'sk_test_' : 'pk_live_';

        if (!is_string($key) || !str_starts_with($key, $prefix) || strlen($key) <= strlen($prefix) || preg_match('/\s/', $key)) {
            throw new PagosYaException('API Key ausente o incompatible con el ambiente configurado.');
        }

        return $key;
    }

    private function baseUrl(): string
    {
        $base = rtrim((string) ($this->config['base_url'] ?? self::BASE_URL), '/');
        $parts = parse_url($base);

        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || ($parts['port'] ?? 443) !== 443 || ($parts['path'] ?? '') !== '/functions/v1' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new PagosYaException('La URL base debe ser HTTPS y terminar en /functions/v1.');
        }

        return $base;
    }

    private function returnUrl(mixed $value, string $field): string
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_URL) || !in_array(parse_url($value, PHP_URL_SCHEME), ['https', 'http'], true)) {
            throw new PagosYaException("Configura una URL HTTP/HTTPS válida para {$field}.");
        }

        return $value;
    }

    private function requireProduction(): void
    {
        if ($this->isSandbox()) {
            throw new PagosYaException('Esta operación solo está disponible en producción.');
        }
    }

    private function send(string $method, string $url, string $token, array $data = []): array
    {
        $result = $this->transport->request($method, $url, $token, $data);
        $status = $result['status'];
        $body = $result['body'];

        if ($status < 200 || $status >= 300) {
            $error = is_array($body) && is_string($body['error'] ?? null) && preg_match('/\A[A-Z][A-Z0-9_]{0,79}\z/', $body['error']) ? $body['error'] : null;
            $message = match ($status) {
                400 => 'Solicitud inválida.',
                401 => 'Credencial inválida o revocada.',
                402 => 'Facturación: revisa la comisión pendiente en PagosYa.',
                403 => 'Acceso no autorizado.',
                409 => 'Conflicto de referencia: verifica el cobro existente antes de reintentar.',
                429 => 'Límite de solicitudes: respeta Retry-After y evita reintentos automáticos de cobros.',
                503 => 'Servicio temporalmente no disponible; verifica el estado antes de reintentar.',
                default => 'La API de PagosYa devolvió un error.',
            };

            throw new PagosYaException($message, $status, $error);
        }

        if (!is_array($body)) {
            throw new PagosYaException('PagosYa devolvió una respuesta JSON no válida.', $status);
        }

        return $body;
    }
}
