<?php

namespace Cynchro\Billing\MercadoPago;

use DateTimeImmutable;
use Cynchro\Billing\Models\Plan;
use Cynchro\Billing\Gateway\GatewayEvent;
use Cynchro\Billing\Gateway\CheckoutSession;
use Cynchro\Billing\Contracts\PaymentGatewayInterface;
use Cynchro\Billing\MercadoPago\Contracts\HttpClientInterface;

/**
 * Adaptador de Mercado Pago (suscripciones vía `preapproval`).
 *
 * A diferencia de Stripe, las notificaciones de MP son "delgadas" (traen solo el
 * id del recurso); por eso `parseWebhook()` hace un GET del preapproval para
 * conocer el estado real y mapearlo a un GatewayEvent normalizado.
 */
final class MercadoPagoGateway implements PaymentGatewayInterface
{
    public function __construct(
        private HttpClientInterface $http,
        private string $webhookSecret,
        private string $backUrl
    ) {
    }

    public function name(): string
    {
        return 'mercadopago';
    }

    public function createCheckout(string $tenantId, Plan $plan): CheckoutSession
    {
        $response = $this->http->post('/preapproval', [
            'reason'             => $plan->name,
            'external_reference' => $tenantId,
            'back_url'           => $this->backUrl,
            'status'             => 'pending',
            'auto_recurring'     => [
                'frequency'          => $plan->interval === 'year' ? 12 : 1,
                'frequency_type'     => 'months',
                'transaction_amount' => $plan->price,
                'currency_id'        => $plan->currency,
            ],
        ]);

        return new CheckoutSession(
            (string) ($response['init_point'] ?? ''),
            isset($response['id']) ? (string) $response['id'] : null
        );
    }

    public function parseWebhook(array $payload): GatewayEvent
    {
        $topic = (string) ($payload['type'] ?? $payload['topic'] ?? '');
        if (!in_array($topic, ['subscription_preapproval', 'preapproval'], true)) {
            throw new MercadoPagoException("Unsupported Mercado Pago topic: {$topic}");
        }

        $id          = (string) ($payload['data']['id'] ?? $payload['id'] ?? '');
        $preapproval = $this->http->get('/preapproval/' . $id);
        $status      = (string) ($preapproval['status'] ?? '');

        $mapped = match ($status) {
            'authorized' => GatewayEvent::TYPE_RENEWED,   // activación y renovación: el base reescribe entitlements
            'cancelled'  => GatewayEvent::TYPE_CANCELED,
            'paused'     => GatewayEvent::TYPE_PAST_DUE,
            default => throw new MercadoPagoException("Unhandled preapproval status: {$status}"),
        };

        $periodEnd = isset($preapproval['next_payment_date'])
            ? new DateTimeImmutable((string) $preapproval['next_payment_date'])
            : null;

        return new GatewayEvent($mapped, $id, $periodEnd, $preapproval);
    }

    public function cancel(string $externalSubscriptionId): void
    {
        $this->http->put('/preapproval/' . $externalSubscriptionId, ['status' => 'cancelled']);
    }

    /**
     * Verifica la firma del webhook de Mercado Pago. MP firma un "manifest"
     * `id:<data.id>;request-id:<x-request-id>;ts:<ts>;` con HMAC-SHA256; el
     * header `x-signature` trae `ts=<ts>,v1=<hmac>`.
     */
    public function verifyWebhook(
        string $xSignature,
        string $xRequestId,
        string $dataId,
        int $toleranceSeconds = 300
    ): bool {
        $parts = [];
        foreach (explode(',', $xSignature) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) === 2) {
                $parts[trim($kv[0])] = trim($kv[1]);
            }
        }

        if (!isset($parts['ts'], $parts['v1'])) {
            return false;
        }

        $timestamp = filter_var($parts['ts'], FILTER_VALIDATE_INT);
        if ($timestamp === false || abs(time() - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $manifest = "id:{$dataId};request-id:{$xRequestId};ts:{$timestamp};";
        $expected = hash_hmac('sha256', $manifest, $this->webhookSecret);

        return hash_equals($expected, $parts['v1']);
    }
}
