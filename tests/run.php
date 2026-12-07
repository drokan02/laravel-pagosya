<?php

use Drokan\PagosYa\Contracts\TransportInterface;
use Drokan\PagosYa\Enums\BrandingMode;
use Drokan\PagosYa\Exceptions\PagosYaException;
use Drokan\PagosYa\PagosYaClient;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Drokan\\PagosYa\\';

    if (str_starts_with($class, $prefix)) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

class FakeTransport implements TransportInterface
{
    public array $calls = [];
    public array $result = ['status' => 201, 'body' => ['checkout_id' => 'test-id', 'status' => 'pending', 'qr' => ['data_url' => 'data:image/png;base64,TEST']]];

    public function request(string $method, string $url, string $token, array $data = []): array
    {
        $this->calls[] = compact('method', 'url', 'token', 'data');

        return $this->result;
    }
}

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . '; got ' . var_export($actual, true));
    }
}

function rejects(callable $callback, ?int $status = null, ?string $apiError = null): void
{
    try {
        $callback();
    } catch (PagosYaException $e) {
        same($status, $e->httpStatus);
        same($apiError, $e->apiError);

        return;
    }

    throw new RuntimeException('Expected PagosYaException.');
}

$base = 'https://nbjwpakpimrqfocsxkda.supabase.co/functions/v1';
$config = ['api_key' => 'sk_test_fake', 'success_url' => 'https://example.test/success', 'cancel_url' => 'https://example.test/cancel', 'webhook_secret' => 'fake-secret'];
$live = array_replace($config, ['environment' => 'production', 'api_key' => 'pk_live_fake', 'billing_token' => 'fake-billing']);
$tests = [
    'Sandbox checkout payload and response' => function () use ($base, $config) {
        $http = new FakeTransport();
        $response = (new PagosYaClient($http, $config))->create(['amount' => 10, 'order_id' => 'TEST-1']);
        same('test-id', $response['checkout_id']);
        same('POST', $http->calls[0]['method']);
        same($base . '/sandbox-create-checkout', $http->calls[0]['url']);
        same('sk_test_fake', $http->calls[0]['token']);
        same(['amount' => 10.0, 'currency' => 'BOB', 'success_url' => 'https://example.test/success', 'cancel_url' => 'https://example.test/cancel', 'expiration_minutes' => 5, 'order_id' => 'TEST-1'], $http->calls[0]['data']);
    },
    'White Label preview' => function () use ($config) {
        $http = new FakeTransport();
        (new PagosYaClient($http, $config))->create(['amount' => '25.50', 'branding_mode' => BrandingMode::WhiteLabel]);
        same('white_label', $http->calls[0]['data']['branding_mode']);
        same(25.5, $http->calls[0]['data']['amount']);
    },
    'Production endpoint and credential' => function () use ($base, $live) {
        $http = new FakeTransport();
        (new PagosYaClient($http, $live))->create(['amount' => 1]);
        same($base . '/create-external-checkout', $http->calls[0]['url']);
        same('pk_live_fake', $http->calls[0]['token']);
        same(false, isset($http->calls[0]['data']['branding_mode']));
    },
    'Reject invalid amounts locally' => function () use ($config) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $config);
        foreach ([0, -1, 'x', NAN, INF, true, [], 1.005] as $amount) {
            rejects(fn () => $client->create(['amount' => $amount]));
        }
        same([], $http->calls);
    },
    'Currency and order reference validation' => function () use ($config) {
        $client = new PagosYaClient(new FakeTransport(), $config);
        rejects(fn () => $client->create(['amount' => 1, 'currency' => 'USD']));
        rejects(fn () => $client->create(['amount' => 1, 'order_id' => 'invalid ref']));
        rejects(fn () => $client->create(['amount' => 1, 'order_id' => str_repeat('a', 121)]));
    },
    'Sandbox expiration limits' => function () use ($config) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $config);
        rejects(fn () => $client->create(['amount' => 1, 'expiration_minutes' => 4]));
        rejects(fn () => $client->create(['amount' => 1, 'expiration_minutes' => 1441]));
        $client->create(['amount' => 1, 'expiration_minutes' => 1440]);
        same(1440, $http->calls[0]['data']['expiration_minutes']);
    },
    'Production expiration and branding restrictions' => function () use ($live) {
        $client = new PagosYaClient(new FakeTransport(), $live);
        rejects(fn () => $client->create(['amount' => 1, 'expiration_minutes' => 6]));
        rejects(fn () => $client->create(['amount' => 1, 'branding_mode' => 'white_label']));
    },
    'Missing and mismatched credentials' => function () use ($config) {
        foreach ([null, 'pk_live_fake', 'sk_test_', 'sk_test_bad key'] as $key) {
            $http = new FakeTransport();
            $client = new PagosYaClient($http, array_replace($config, ['api_key' => $key]));
            rejects(fn () => $client->create(['amount' => 1]));
            same([], $http->calls);
        }
    },
    'Missing or invalid return URL' => function () use ($config) {
        $client = new PagosYaClient(new FakeTransport(), array_replace($config, ['success_url' => null]));
        rejects(fn () => $client->create(['amount' => 1]));
        rejects(fn () => $client->create(['amount' => 1, 'success_url' => 'file:///tmp/x']));
    },
    'Optional JSON objects' => function () use ($config) {
        $http = new FakeTransport();
        (new PagosYaClient($http, $config))->create(['amount' => 1, 'metadata' => ['sale' => 2], 'customer' => []]);
        same('{"sale":2}', json_encode($http->calls[0]['data']['metadata']));
        same('{}', json_encode($http->calls[0]['data']['customer']));
    },
    'HTTP 401 and 402 handling' => function () use ($config) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $config);
        $http->result = ['status' => 401, 'body' => ['error' => 'INVALID_KEY']];
        rejects(fn () => $client->create(['amount' => 1]), 401, 'INVALID_KEY');
        $http->result = ['status' => 402, 'body' => ['error' => 'COMMISSION_PAYMENT_OVERDUE']];
        rejects(fn () => $client->create(['amount' => 1]), 402, 'COMMISSION_PAYMENT_OVERDUE');
    },
    'HTTP 409/429/503 do not retry' => function () use ($config) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $config);
        foreach ([409, 429, 503] as $status) {
            $http->result = ['status' => $status, 'body' => null];
            rejects(fn () => $client->create(['amount' => 1]), $status);
        }
        same(3, count($http->calls));
    },
    'Invalid response and missing checkout ID' => function () use ($config) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $config);
        $http->result = ['status' => 201, 'body' => null];
        rejects(fn () => $client->create(['amount' => 1]), 201);
        $http->result = ['status' => 201, 'body' => []];
        rejects(fn () => $client->create(['amount' => 1]));
    },
    'Production status preserves URL and bearer' => function () use ($base, $live) {
        $http = new FakeTransport();
        $http->result = ['status' => 200, 'body' => ['status' => 'completed']];
        $client = new PagosYaClient($http, $live);
        $url = $base . '/example-status?id=123';
        same(true, $client->isCompleted($client->status($url)));
        same(['method' => 'GET', 'url' => $url, 'token' => 'pk_live_fake', 'data' => []], $http->calls[0]);
    },
    'Reject external status URL and unsafe paths' => function () use ($base, $live) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $live);
        foreach (['https://evil.test/functions/v1/status', str_replace('https:', 'http:', $base) . '/status', $base . '/%2e%2e/status', $base . '/../status', 'https://nbjwpakpimrqfocsxkda.supabase.co/rest/v1/sales', $base . '/status#x', 'https://user@nbjwpakpimrqfocsxkda.supabase.co/functions/v1/status'] as $url) {
            rejects(fn () => $client->status($url));
        }
        same([], $http->calls);
    },
    'Sandbox blocks status and billing' => function () use ($base, $config) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $config);
        rejects(fn () => $client->status($base . '/status'));
        rejects(fn () => $client->billingSummary());
        same([], $http->calls);
    },
    'Webhook HMAC authentic and tampered' => function () use ($config) {
        $client = new PagosYaClient(new FakeTransport(), $config);
        $raw = '{"event":"checkout.completed"}';
        $signature = hash_hmac('sha256', $raw, 'fake-secret');
        same(true, $client->verifyWebhook($raw, $signature));
        same(false, $client->verifyWebhook($raw . ' ', $signature));
        same(false, $client->verifyWebhook($raw, null));
        same(false, $client->verifyWebhook($raw, 'bad'));
        $client = new PagosYaClient(new FakeTransport(), []);
        same(false, $client->verifyWebhook($raw, $signature));
    },
    'Only completed marks payment as completed' => function () use ($config) {
        $client = new PagosYaClient(new FakeTransport(), $config);
        foreach (['pending', 'processing', 'expired', 'failed', 'cancelled', 'success', null] as $status) {
            same(false, $client->isCompleted(['status' => $status]));
        }
        same(true, $client->isCompleted(['status' => 'completed']));
    },
    'Billing summary uses dedicated token' => function () use ($base, $live) {
        $http = new FakeTransport();
        $http->result = ['status' => 200, 'body' => ['outstanding_amount' => '1.2300']];
        $client = new PagosYaClient($http, $live);
        same('1.2300', $client->billingSummary()['outstanding_amount']);
        same(['method' => 'GET', 'url' => $base . '/commission-external', 'token' => 'fake-billing', 'data' => ['resource' => 'summary']], $http->calls[0]);
    },
    'Billing resources and pagination' => function () use ($live) {
        $http = new FakeTransport();
        $client = new PagosYaClient($http, $live);
        $client->invoices(100, 25);
        $client->ledger();
        $id = '12345678-1234-1234-1234-123456789abc';
        $client->invoice($id);
        same(['resource' => 'invoices', 'limit' => 100, 'offset' => 25], $http->calls[0]['data']);
        same(['resource' => 'ledger', 'limit' => 50, 'offset' => 0], $http->calls[1]['data']);
        same(['resource' => 'invoice', 'invoice_id' => $id], $http->calls[2]['data']);
        rejects(fn () => $client->invoices(101));
        rejects(fn () => $client->ledger(1, -1));
        rejects(fn () => $client->invoice('bad'));
    },
    'Billing credential must be independent' => function () use ($live) {
        foreach ([null, 'pk_live_fake'] as $token) {
            $client = new PagosYaClient(new FakeTransport(), array_replace($live, ['billing_token' => $token]));
            rejects(fn () => $client->billingSummary());
        }
    },
    'Unsafe base URL rejected' => function () use ($config) {
        $client = new PagosYaClient(new FakeTransport(), array_replace($config, ['base_url' => 'http://example.test/functions/v1']));
        rejects(fn () => $client->create(['amount' => 1]));
    },
];

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "PASS {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL {$name}: {$e->getMessage()}\n";
    }
}

echo sprintf("\n%d/%d tests passed.\n", count($tests) - $failures, count($tests));
exit($failures === 0 ? 0 : 1);
