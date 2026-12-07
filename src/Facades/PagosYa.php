<?php

namespace Drokan\PagosYa\Facades;

use Drokan\PagosYa\PagosYaClient;
use Illuminate\Support\Facades\Facade;

/**
 * @method static bool isSandbox()
 * @method static array create(array $data)
 * @method static array status(string $statusUrl)
 * @method static bool isCompleted(array $payment)
 * @method static bool verifyWebhook(string $rawBody, ?string $signature)
 * @method static array billingSummary()
 * @method static array invoices(int $limit = 50, int $offset = 0)
 * @method static array invoice(string $invoiceId)
 * @method static array ledger(int $limit = 50, int $offset = 0)
 */
class PagosYa extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PagosYaClient::class;
    }
}
