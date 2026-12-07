<?php

namespace Drokan\PagosYa\Transport;

use Drokan\PagosYa\Contracts\TransportInterface;
use Drokan\PagosYa\Exceptions\PagosYaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

class LaravelTransport implements TransportInterface
{
    public function __construct(private readonly Factory $http, private readonly int $timeout = 15)
    {
    }

    public function request(string $method, string $url, string $token, array $data = []): array
    {
        try {
            $request = $this->http->withToken($token)->acceptJson()->asJson()->timeout($this->timeout)->connectTimeout(5)->withoutRedirecting();
            $response = match ($method) {
                'GET' => $data === [] ? $request->get($url) : $request->get($url, $data),
                'POST' => $request->post($url, $data),
                default => throw new PagosYaException('Método HTTP no soportado.'),
            };

            return ['status' => $response->status(), 'body' => $response->json()];
        } catch (ConnectionException) {
            throw new PagosYaException('No se pudo conectar con PagosYa. Si se estaba creando un cobro, verifica el intento antes de repetirlo.');
        }
    }
}
