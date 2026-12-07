<?php

namespace Drokan\PagosYa\Contracts;

interface TransportInterface
{
    /** @return array{status: int, body: mixed} */
    public function request(string $method, string $url, string $token, array $data = []): array;
}
