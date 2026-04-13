<?php

use Aliziodev\PayId\Enums\PaymentChannel;
use Aliziodev\PayId\Enums\PaymentStatus;
use Aliziodev\PayId\Exceptions\WebhookParsingException;
use Aliziodev\PayIdXendit\Webhooks\XenditWebhookParser;
use Illuminate\Http\Request;

it('parser maps invoice callback payload to normalized webhook', function () {
    $request = Request::create('/webhooks/xendit', 'POST', [
        'id' => 'inv-123',
        'external_id' => 'ORDER-1001',
        'status' => 'PAID',
        'paid_amount' => 150000,
        'currency' => 'IDR',
        'payment_channel' => 'BCA',
        'paid_at' => '2026-04-14T08:00:00Z',
    ]);

    $normalized = (new XenditWebhookParser)->parse($request, true);

    expect($normalized->provider)->toBe('xendit')
        ->and($normalized->merchantOrderId)->toBe('ORDER-1001')
        ->and($normalized->providerTransactionId)->toBe('inv-123')
        ->and($normalized->status)->toBe(PaymentStatus::Paid)
        ->and($normalized->channel)->toBe(PaymentChannel::VaBca)
        ->and($normalized->signatureValid)->toBeTrue();
});

it('parser maps payment callback payload with nested channel', function () {
    $request = Request::create('/webhooks/xendit', 'POST', [
        'event' => 'payment.succeeded',
        'data' => [
            'id' => 'pay-789',
            'reference_id' => 'ORDER-2002',
            'status' => 'SUCCEEDED',
            'amount' => 99000,
            'currency' => 'IDR',
            'updated' => '2026-04-14T09:00:00Z',
            'payment_method' => [
                'ewallet' => [
                    'channel_code' => 'SHOPEEPAY',
                ],
            ],
        ],
    ]);

    $normalized = (new XenditWebhookParser)->parse($request, false);

    expect($normalized->provider)->toBe('xendit')
        ->and($normalized->eventType)->toBe('payment.succeeded')
        ->and($normalized->merchantOrderId)->toBe('ORDER-2002')
        ->and($normalized->providerTransactionId)->toBe('pay-789')
        ->and($normalized->status)->toBe(PaymentStatus::Paid)
        ->and($normalized->channel)->toBe(PaymentChannel::Shopeepay)
        ->and($normalized->signatureValid)->toBeFalse();
});

it('parser throws when merchant order id is missing', function () {
    $request = Request::create('/webhooks/xendit', 'POST', [
        'status' => 'PAID',
    ]);

    (new XenditWebhookParser)->parse($request, true);
})->throws(WebhookParsingException::class);
