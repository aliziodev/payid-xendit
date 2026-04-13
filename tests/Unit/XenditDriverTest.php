<?php

use Aliziodev\PayId\DTO\ChargeRequest;
use Aliziodev\PayId\DTO\RefundRequest;
use Aliziodev\PayId\Enums\Capability;
use Aliziodev\PayId\Enums\PaymentChannel;
use Aliziodev\PayId\Enums\PaymentStatus;
use Aliziodev\PayId\Exceptions\ProviderApiException;
use Aliziodev\PayId\Exceptions\ProviderNetworkException;
use Aliziodev\PayIdXendit\Webhooks\XenditSignatureVerifier;
use Aliziodev\PayIdXendit\Webhooks\XenditWebhookParser;
use Aliziodev\PayIdXendit\XenditConfig;
use Aliziodev\PayIdXendit\XenditDriver;
use Xendit\BalanceAndTransaction\TransactionApi;
use Xendit\Invoice\InvoiceApi;
use Xendit\BalanceAndTransaction\BalanceApi;
use Xendit\PaymentMethod\PaymentMethodApi;
use Xendit\PaymentRequest\PaymentRequestApi;
use Xendit\Payout\PayoutApi;
use Xendit\Refund\RefundApi;
use Xendit\Customer\CustomerApi;
use Xendit\XenditSdkException;

it('driver charge maps invoice response', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('createInvoice')
        ->once()
        ->andReturn([
            'id' => 'inv-123',
            'external_id' => 'ORDER-1001',
            'status' => 'PENDING',
            'invoice_url' => 'https://checkout.xendit.co/inv-123',
            'expiry_date' => '2026-04-15T10:00:00Z',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $response = $driver->charge(ChargeRequest::make([
        'merchant_order_id' => 'ORDER-1001',
        'amount' => 150000,
        'currency' => 'IDR',
        'channel' => PaymentChannel::Qris,
        'customer' => [
            'name' => 'Budi',
            'email' => 'budi@example.com',
        ],
    ]));

    expect($response->providerName)->toBe('xendit')
        ->and($response->providerTransactionId)->toBe('inv-123')
        ->and($response->merchantOrderId)->toBe('ORDER-1001')
        ->and($response->status)->toBe(PaymentStatus::Pending)
        ->and($response->paymentUrl)->toBe('https://checkout.xendit.co/inv-123');
});

it('driver capabilities include refund', function () {
    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    expect($driver->supports(Capability::Refund))->toBeTrue();
});

it('driver refund maps xendit refund response', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('getInvoices')
        ->once()
        ->andReturn([
            [
                'id' => 'inv-999',
                'external_id' => 'ORDER-REFUND-1',
                'currency' => 'IDR',
            ],
        ]);

    $refundApi = Mockery::mock(RefundApi::class);
    $refundApi->shouldReceive('createRefund')
        ->once()
        ->andReturn([
            'id' => 'rf-001',
            'amount' => 30000,
            'updated' => '2026-04-14T11:11:11Z',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
        refundApi: $refundApi,
    );

    $response = $driver->refund(RefundRequest::make([
        'merchant_order_id' => 'ORDER-REFUND-1',
        'amount' => 30000,
        'reason' => 'Customer requested',
        'refund_key' => 'ref-order-1',
    ]));

    expect($response->providerName)->toBe('xendit')
        ->and($response->merchantOrderId)->toBe('ORDER-REFUND-1')
        ->and($response->refundId)->toBe('rf-001')
        ->and($response->status)->toBe(PaymentStatus::Refunded)
        ->and($response->amount)->toBe(30000);
});

it('driver payment method extension returns sdk response as array', function () {
    $paymentMethodApi = Mockery::mock(PaymentMethodApi::class);
    $paymentMethodApi->shouldReceive('createPaymentMethod')
        ->once()
        ->andReturn([
            'id' => 'pm-001',
            'status' => 'REQUIRES_ACTION',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
        paymentMethodApi: $paymentMethodApi,
    );

    $result = $driver->createPaymentMethod([
        'type' => 'EWALLET',
        'reusability' => 'ONE_TIME_USE',
    ]);

    expect($result['id'])->toBe('pm-001')
        ->and($result['status'])->toBe('REQUIRES_ACTION');
});

it('driver payment request extension returns sdk response as array', function () {
    $paymentRequestApi = Mockery::mock(PaymentRequestApi::class);
    $paymentRequestApi->shouldReceive('createPaymentRequest')
        ->once()
        ->andReturn([
            'id' => 'pr-001',
            'status' => 'PENDING',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
        paymentRequestApi: $paymentRequestApi,
    );

    $result = $driver->createPaymentRequest([
        'reference_id' => 'REF-001',
        'amount' => 10000,
        'currency' => 'IDR',
    ], 'idem-pr-001');

    expect($result['id'])->toBe('pr-001')
        ->and($result['status'])->toBe('PENDING');
});

it('driver customer extension returns sdk response as array', function () {
    $customerApi = Mockery::mock(CustomerApi::class);
    $customerApi->shouldReceive('createCustomer')
        ->once()
        ->andReturn([
            'id' => 'cust-001',
            'reference_id' => 'CUSTOMER-001',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
        customerApi: $customerApi,
    );

    $result = $driver->createCustomer([
        'reference_id' => 'CUSTOMER-001',
        'individual_detail' => [
            'given_names' => 'Budi',
        ],
    ], 'idem-cust-001');

    expect($result['id'])->toBe('cust-001')
        ->and($result['reference_id'])->toBe('CUSTOMER-001');
});

it('driver payout extension returns sdk response as array', function () {
    $payoutApi = Mockery::mock(PayoutApi::class);
    $payoutApi->shouldReceive('createPayout')
        ->once()
        ->andReturn([
            'id' => 'po-001',
            'status' => 'PENDING',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
        payoutApi: $payoutApi,
    );

    $result = $driver->createPayout([
        'reference_id' => 'PAYOUT-001',
        'channel_code' => 'ID_BCA',
        'channel_properties' => [
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi',
        ],
        'amount' => 100000,
        'currency' => 'IDR',
        'description' => 'Payout test',
    ], 'idem-payout-001');

    expect($result['id'])->toBe('po-001')
        ->and($result['status'])->toBe('PENDING');
});

it('driver balance extension returns sdk response as array', function () {
    $balanceApi = Mockery::mock(BalanceApi::class);
    $balanceApi->shouldReceive('getBalance')
        ->once()
        ->andReturn([
            'balance' => 1250000,
            'currency' => 'IDR',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
        balanceApi: $balanceApi,
    );

    $result = $driver->getBalance('CASH', 'IDR');

    expect($result['balance'])->toBe(1250000)
        ->and($result['currency'])->toBe('IDR');
});

it('driver transaction extension returns transaction detail as array', function () {
    $transactionApi = Mockery::mock(TransactionApi::class);
    $transactionApi->shouldReceive('getTransactionByID')
        ->once()
        ->andReturn([
            'id' => 'txn_123e4567-e89b-42d3-a456-426614174000',
            'reference_id' => 'ORDER-2001',
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: $transactionApi,
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $result = $driver->getTransaction('txn_123e4567-e89b-42d3-a456-426614174000');

    expect($result['id'])->toBe('txn_123e4567-e89b-42d3-a456-426614174000')
        ->and($result['reference_id'])->toBe('ORDER-2001');
});

it('driver transaction extension returns list transactions as array', function () {
    $transactionApi = Mockery::mock(TransactionApi::class);
    $transactionApi->shouldReceive('getAllTransactions')
        ->once()
        ->andReturn([
            'data' => [
                ['id' => 'txn_1'],
                ['id' => 'txn_2'],
            ],
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: Mockery::mock(InvoiceApi::class),
        transactionApi: $transactionApi,
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $result = $driver->listTransactions('ORDER-2001', 20);

    expect($result['data'])->toHaveCount(2);
});

it('driver status maps invoice lookup response', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('getInvoices')
        ->once()
        ->andReturn([
            [
                'id' => 'inv-456',
                'external_id' => 'ORDER-2002',
                'status' => 'PAID',
                'paid_at' => '2026-04-14T10:10:10Z',
                'amount' => 99000,
                'currency' => 'IDR',
            ],
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $response = $driver->status('ORDER-2002');

    expect($response->providerName)->toBe('xendit')
        ->and($response->providerTransactionId)->toBe('inv-456')
        ->and($response->merchantOrderId)->toBe('ORDER-2002')
        ->and($response->status)->toBe(PaymentStatus::Paid)
        ->and($response->amount)->toBe(99000)
        ->and($response->currency)->toBe('IDR');
});

it('driver status maps data envelope response', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('getInvoices')
        ->once()
        ->andReturn([
            'data' => [
                [
                    'id' => 'inv-777',
                    'external_id' => 'ORDER-ENVELOPE-1',
                    'status' => 'PARTIALLY_REFUNDED',
                    'amount' => 50000,
                    'currency' => 'IDR',
                ],
            ],
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $response = $driver->status('ORDER-ENVELOPE-1');

    expect($response->providerTransactionId)->toBe('inv-777')
        ->and($response->merchantOrderId)->toBe('ORDER-ENVELOPE-1')
        ->and($response->status)->toBe(PaymentStatus::PartiallyRefunded);
});

it('driver canonical status contract stays aligned with midtrans', function (string $xenditStatus, string $midtransStatus, PaymentStatus $expected) {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('getInvoices')
        ->once()
        ->andReturn([
            [
                'id' => 'inv-contract',
                'external_id' => 'ORDER-CONTRACT',
                'status' => $xenditStatus,
                'amount' => 10000,
                'currency' => 'IDR',
            ],
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $xenditMapped = $driver->status('ORDER-CONTRACT')->status;

    $midtransContractMap = [
        'settlement' => PaymentStatus::Paid,
        'pending' => PaymentStatus::Pending,
        'challenge' => PaymentStatus::Pending,
        'cancel' => PaymentStatus::Cancelled,
        'expire' => PaymentStatus::Expired,
        'deny' => PaymentStatus::Failed,
        'refund' => PaymentStatus::Refunded,
        'partial_refund' => PaymentStatus::PartiallyRefunded,
        'authorize' => PaymentStatus::Authorized,
    ];

    expect($xenditMapped)->toBe($expected)
        ->and($midtransContractMap[$midtransStatus])->toBe($expected);
})->with([
    'paid: xendit PAID ~ midtrans settlement' => ['PAID', 'settlement', PaymentStatus::Paid],
    'pending: xendit PENDING ~ midtrans pending' => ['PENDING', 'pending', PaymentStatus::Pending],
    'pending: xendit REQUIRES_ACTION ~ midtrans challenge' => ['REQUIRES_ACTION', 'challenge', PaymentStatus::Pending],
    'cancelled: xendit CANCELED ~ midtrans cancel' => ['CANCELED', 'cancel', PaymentStatus::Cancelled],
    'expired: xendit EXPIRED ~ midtrans expire' => ['EXPIRED', 'expire', PaymentStatus::Expired],
    'failed: xendit FAILED ~ midtrans deny' => ['FAILED', 'deny', PaymentStatus::Failed],
    'refunded: xendit REFUNDED ~ midtrans refund' => ['REFUNDED', 'refund', PaymentStatus::Refunded],
    'partial refund: xendit PARTIALLY_REFUNDED ~ midtrans partial_refund' => ['PARTIALLY_REFUNDED', 'partial_refund', PaymentStatus::PartiallyRefunded],
    'authorized: xendit AUTHORIZED ~ midtrans authorize' => ['AUTHORIZED', 'authorize', PaymentStatus::Authorized],
]);

it('driver status maps refunded invoice response', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('getInvoices')
        ->once()
        ->andReturn([
            [
                'id' => 'inv-ref-1',
                'external_id' => 'ORDER-REF-1',
                'status' => 'REFUNDED',
                'amount' => 120000,
                'currency' => 'IDR',
            ],
        ]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $response = $driver->status('ORDER-REF-1');

    expect($response->status)->toBe(PaymentStatus::Refunded);
});

it('driver status throws provider api exception when invoice is missing', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('getInvoices')
        ->once()
        ->andReturn([]);

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $driver->status('ORDER-MISSING');
})->throws(ProviderApiException::class);

it('driver charge maps sdk exception to provider api exception', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('createInvoice')
        ->once()
        ->andThrow(new XenditSdkException((object) [
            'error_code' => 'API_VALIDATION_ERROR',
            'message' => 'Invalid amount',
        ], '422', 'Unprocessable Entity'));

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    try {
        $driver->charge(ChargeRequest::make([
            'merchant_order_id' => 'ORDER-API-ERR',
            'amount' => 1000,
            'currency' => 'IDR',
            'channel' => PaymentChannel::Qris,
            'customer' => [
                'name' => 'Test',
                'email' => 'test@example.com',
            ],
        ]));
    } catch (ProviderApiException $e) {
        expect($e->getDriver())->toBe('xendit')
            ->and($e->getHttpStatus())->toBe(422)
            ->and($e->getRawResponse()['error_code'] ?? null)->toBe('API_VALIDATION_ERROR');

        return;
    }

    $this->fail('Expected ProviderApiException was not thrown.');
});

it('driver charge maps generic throwable to provider network exception', function () {
    $invoiceApi = Mockery::mock(InvoiceApi::class);
    $invoiceApi->shouldReceive('createInvoice')
        ->once()
        ->andThrow(new RuntimeException('Network timeout'));

    $driver = new XenditDriver(
        config: XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ]),
        invoiceApi: $invoiceApi,
        transactionApi: Mockery::mock(TransactionApi::class),
        signatureVerifier: new XenditSignatureVerifier(XenditConfig::fromArray([
            'secret_key' => 'xnd_test_secret',
            'webhook_token' => 'token',
        ])),
        webhookParser: new XenditWebhookParser,
    );

    $driver->charge(ChargeRequest::make([
        'merchant_order_id' => 'ORDER-NET-ERR',
        'amount' => 1000,
        'currency' => 'IDR',
        'channel' => PaymentChannel::Qris,
        'customer' => [
            'name' => 'Test',
            'email' => 'test@example.com',
        ],
    ]));
})->throws(ProviderNetworkException::class);
