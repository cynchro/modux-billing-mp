<?php

namespace Cynchro\Billing\MercadoPago;

use Cynchro\Billing\MercadoPago\Contracts\HttpClientInterface;

/**
 * Cliente HTTP liviano para la API de Mercado Pago (curl, JSON, Bearer access
 * token). Sin el SDK oficial — consistente con el patrón liviano de Modux.
 */
final class CurlHttpClient implements HttpClientInterface
{
    private const BASE = 'https://api.mercadopago.com';

    public function __construct(private string $accessToken, private int $timeout = 30)
    {
    }

    public function get(string $path): array
    {
        return $this->request('GET', $path, null);
    }

    public function post(string $path, array $body): array
    {
        return $this->request('POST', $path, $body);
    }

    public function put(string $path, array $body): array
    {
        return $this->request('PUT', $path, $body);
    }

    /**
     * @param  array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body): array
    {
        $ch = curl_init(self::BASE . $path);

        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->accessToken,
                'Content-Type: application/json',
            ],
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
        }
        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new MercadoPagoException("Mercado Pago request failed: {$error}");
        }

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $response, true) ?: [];

        if ($status >= 400) {
            $message = $data['message'] ?? "HTTP {$status}";
            throw new MercadoPagoException("Mercado Pago API error: {$message}");
        }

        return $data;
    }
}
