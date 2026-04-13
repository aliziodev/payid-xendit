<?php

use Aliziodev\PayId\Events\WebhookReceived;
use Aliziodev\PayId\Webhooks\WebhookProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

it('processor records webhook and upserts ledger status when webhook is valid', function () {
    $ledgerSpy = new class
    {
        public array $recordedEvents = [];

        public array $processed = [];

        public array $statusSnapshots = [];

        public function recordWebhookEvent(array $attributes): object
        {
            $this->recordedEvents[] = $attributes;

            return (object) ['id' => 1, 'signature_valid' => false];
        }

        public function markWebhookProcessed(object $event, bool $success, ?string $message = null): void
        {
            $this->processed[] = [
                'event' => $event,
                'success' => $success,
                'message' => $message,
            ];
        }

        public function upsertStatus(array $attributes): object
        {
            $this->statusSnapshots[] = $attributes;

            return (object) $attributes;
        }
    };

    app()->instance('payid-transactions.ledger', $ledgerSpy);

    Event::fake([WebhookReceived::class]);

    $request = Request::create('/webhooks/xendit', 'POST', [
        'id' => 'inv-999',
        'external_id' => 'ORDER-999',
        'status' => 'PAID',
        'paid_amount' => 200000,
        'currency' => 'IDR',
        'payment_channel' => 'BCA',
    ]);
    $request->headers->set('x-callback-token', 'webhook-test-token');

    $result = app(WebhookProcessor::class)->handle($request, 'xendit');

    expect($result->success)->toBeTrue()
        ->and($ledgerSpy->recordedEvents)->toHaveCount(1)
        ->and($ledgerSpy->statusSnapshots)->toHaveCount(1)
        ->and($ledgerSpy->statusSnapshots[0]['merchant_order_id'])->toBe('ORDER-999')
        ->and($ledgerSpy->statusSnapshots[0]['status'])->toBe('paid');

    Event::assertDispatched(WebhookReceived::class);
});

it('processor marks webhook as failed when callback token is invalid', function () {
    $ledgerSpy = new class
    {
        public array $recordedEvents = [];

        public array $processed = [];

        public function recordWebhookEvent(array $attributes): object
        {
            $this->recordedEvents[] = $attributes;

            return (object) ['id' => 1, 'signature_valid' => false];
        }

        public function markWebhookProcessed(object $event, bool $success, ?string $message = null): void
        {
            $this->processed[] = [
                'event' => $event,
                'success' => $success,
                'message' => $message,
            ];
        }
    };

    app()->instance('payid-transactions.ledger', $ledgerSpy);

    $request = Request::create('/webhooks/xendit', 'POST', [
        'id' => 'inv-111',
        'external_id' => 'ORDER-111',
        'status' => 'PAID',
    ]);
    $request->headers->set('x-callback-token', 'invalid-token');

    $result = app(WebhookProcessor::class)->handle($request, 'xendit');

    expect($result->success)->toBeFalse()
        ->and($result->httpStatus)->toBe(401)
        ->and($ledgerSpy->recordedEvents)->toHaveCount(1)
        ->and($ledgerSpy->processed)->toHaveCount(1)
        ->and($ledgerSpy->processed[0]['success'])->toBeFalse();
});
