<?php

namespace Aliziodev\PayIdXendit;

use Aliziodev\PayId\Factories\DriverFactory;
use Aliziodev\PayIdXendit\Webhooks\XenditSignatureVerifier;
use Aliziodev\PayIdXendit\Webhooks\XenditWebhookParser;
use Illuminate\Support\ServiceProvider;
use Xendit\BalanceAndTransaction\BalanceApi;
use Xendit\BalanceAndTransaction\TransactionApi;
use Xendit\Customer\CustomerApi;
use Xendit\Invoice\InvoiceApi;
use Xendit\PaymentMethod\PaymentMethodApi;
use Xendit\PaymentRequest\PaymentRequestApi;
use Xendit\Payout\PayoutApi;
use Xendit\Refund\RefundApi;

class XenditServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->resolving(DriverFactory::class, function (DriverFactory $factory): void {
            $factory->extend('xendit', function (array $config): XenditDriver {
                $baseConfig = (array) config('payid.drivers.xendit', []);
                $xenditConfig = XenditConfig::fromArray(array_merge($baseConfig, $config));

                return new XenditDriver(
                    config: $xenditConfig,
                    invoiceApi: new InvoiceApi,
                    transactionApi: new TransactionApi,
                    signatureVerifier: new XenditSignatureVerifier($xenditConfig),
                    webhookParser: new XenditWebhookParser,
                    refundApi: new RefundApi,
                    paymentMethodApi: new PaymentMethodApi,
                    paymentRequestApi: new PaymentRequestApi,
                    customerApi: new CustomerApi,
                    payoutApi: new PayoutApi,
                    balanceApi: new BalanceApi,
                );
            });
        });
    }
}
