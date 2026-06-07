<?php

namespace Cynchro\Billing\MercadoPago\Contracts;

interface HttpClientInterface
{
    /** @return array<string, mixed> */
    public function get(string $path): array;

    /**
     * @param  array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body): array;

    /**
     * @param  array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body): array;
}
