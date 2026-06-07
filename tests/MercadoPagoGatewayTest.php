<?php

namespace Cynchro\Billing\MercadoPago\Tests;

use PHPUnit\Framework\TestCase;
use Cynchro\Billing\Models\Plan;
use Cynchro\Billing\Gateway\GatewayEvent;
use Cynchro\Billing\MercadoPago\MercadoPagoGateway;
use Cynchro\Billing\MercadoPago\MercadoPagoException;
use Cynchro\Billing\MercadoPago\Contracts\HttpClientInterface;

class MercadoPagoGatewayTest extends TestCase
{
    private const SECRET = 'mp_webhook_secret';

    private function gateway(?HttpClientInterface $http = null): MercadoPagoGateway
    {
        return new MercadoPagoGateway(
            $http ?? $this->createMock(HttpClientInterface::class),
            self::SECRET,
            'https://app.test/back'
        );
    }

    public function test_name(): void
    {
        $this->assertSame('mercadopago', $this->gateway()->name());
    }

    public function test_create_checkout_posts_preapproval(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->once())
            ->method('post')
            ->with('/preapproval', $this->callback(function (array $body): bool {
                return $body['external_reference'] === 't1'
                    && $body['auto_recurring']['transaction_amount'] === 29.0
                    && $body['auto_recurring']['currency_id'] === 'ARS';
            }))
            ->willReturn(['id' => 'pre_1', 'init_point' => 'https://mp/checkout/x']);

        $plan    = new Plan('p1', 'pro', 'Pro', 29.0, 'ARS', 'month', 'mercadopago');
        $session = $this->gateway($http)->createCheckout('t1', $plan);

        $this->assertSame('https://mp/checkout/x', $session->url);
        $this->assertSame('pre_1', $session->externalId);
    }

    public function test_cancel_puts_cancelled_status(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->once())
            ->method('put')
            ->with('/preapproval/pre_9', ['status' => 'cancelled'])
            ->willReturn([]);

        $this->gateway($http)->cancel('pre_9');
    }

    public function test_parse_webhook_authorized_to_renewed(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects($this->once())
            ->method('get')
            ->with('/preapproval/pre_1')
            ->willReturn(['status' => 'authorized', 'next_payment_date' => '2026-07-01T00:00:00.000-03:00']);

        $event = $this->gateway($http)->parseWebhook([
            'type' => 'subscription_preapproval',
            'data' => ['id' => 'pre_1'],
        ]);

        $this->assertSame(GatewayEvent::TYPE_RENEWED, $event->type);
        $this->assertSame('pre_1', $event->externalSubscriptionId);
        $this->assertSame('2026-07-01', $event->currentPeriodEnd?->format('Y-m-d'));
    }

    public function test_parse_webhook_cancelled_and_paused(): void
    {
        $cancelHttp = $this->createMock(HttpClientInterface::class);
        $cancelHttp->method('get')->willReturn(['status' => 'cancelled']);
        $this->assertSame(
            GatewayEvent::TYPE_CANCELED,
            $this->gateway($cancelHttp)->parseWebhook(['type' => 'preapproval', 'data' => ['id' => 'p']])->type
        );

        $pauseHttp = $this->createMock(HttpClientInterface::class);
        $pauseHttp->method('get')->willReturn(['status' => 'paused']);
        $this->assertSame(
            GatewayEvent::TYPE_PAST_DUE,
            $this->gateway($pauseHttp)->parseWebhook(['type' => 'preapproval', 'data' => ['id' => 'p']])->type
        );
    }

    public function test_parse_webhook_unsupported_topic_throws(): void
    {
        $this->expectException(MercadoPagoException::class);
        $this->gateway()->parseWebhook(['type' => 'payment', 'data' => ['id' => 'x']]);
    }

    public function test_parse_webhook_unknown_status_throws(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->method('get')->willReturn(['status' => 'pending']);

        $this->expectException(MercadoPagoException::class);
        $this->gateway($http)->parseWebhook(['type' => 'preapproval', 'data' => ['id' => 'p']]);
    }

    public function test_verify_webhook_accepts_valid_manifest_signature(): void
    {
        $ts        = time();
        $dataId    = 'pre_1';
        $requestId = 'req-abc';
        $manifest  = "id:{$dataId};request-id:{$requestId};ts:{$ts};";
        $v1        = hash_hmac('sha256', $manifest, self::SECRET);

        $this->assertTrue(
            $this->gateway()->verifyWebhook("ts={$ts},v1={$v1}", $requestId, $dataId)
        );
    }

    public function test_verify_webhook_rejects_tampered_and_stale(): void
    {
        $gateway = $this->gateway();

        // firma incorrecta
        $this->assertFalse($gateway->verifyWebhook('ts=' . time() . ',v1=bad', 'req', 'id'));

        // timestamp viejo
        $old      = time() - 1000;
        $manifest = "id:id;request-id:req;ts:{$old};";
        $v1       = hash_hmac('sha256', $manifest, self::SECRET);
        $this->assertFalse($gateway->verifyWebhook("ts={$old},v1={$v1}", 'req', 'id', 300));

        // malformado
        $this->assertFalse($gateway->verifyWebhook('garbage', 'req', 'id'));
    }
}
