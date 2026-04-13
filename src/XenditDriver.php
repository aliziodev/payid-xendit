<?php

namespace Aliziodev\PayIdXendit;

use Aliziodev\PayId\Contracts\DriverInterface;
use Aliziodev\PayId\Contracts\HasCapabilities;
use Aliziodev\PayId\Contracts\SupportsCharge;
use Aliziodev\PayId\Contracts\SupportsRefund;
use Aliziodev\PayId\Contracts\SupportsStatus;
use Aliziodev\PayId\Contracts\SupportsWebhookParsing;
use Aliziodev\PayId\Contracts\SupportsWebhookVerification;
use Aliziodev\PayId\DTO\ChargeRequest;
use Aliziodev\PayId\DTO\ChargeResponse;
use Aliziodev\PayId\DTO\NormalizedWebhook;
use Aliziodev\PayId\DTO\RefundRequest;
use Aliziodev\PayId\DTO\RefundResponse;
use Aliziodev\PayId\DTO\StatusResponse;
use Aliziodev\PayId\Enums\Capability;
use Aliziodev\PayId\Enums\PaymentStatus;
use Aliziodev\PayId\Exceptions\ProviderApiException;
use Aliziodev\PayId\Exceptions\ProviderNetworkException;
use Aliziodev\PayIdXendit\Webhooks\XenditSignatureVerifier;
use Aliziodev\PayIdXendit\Webhooks\XenditWebhookParser;
use Illuminate\Http\Request;
use Throwable;
use Xendit\BalanceAndTransaction\TransactionApi;
use Xendit\BalanceAndTransaction\BalanceApi;
use Xendit\Configuration;
use Xendit\Invoice\CreateInvoiceRequest;
use Xendit\Invoice\InvoiceApi;
use Xendit\Customer\CustomerApi;
use Xendit\Customer\CustomerRequest;
use Xendit\PaymentMethod\PaymentMethodApi;
use Xendit\PaymentMethod\PaymentMethodParameters;
use Xendit\PaymentRequest\PaymentRequestApi;
use Xendit\PaymentRequest\PaymentRequestParameters;
use Xendit\Payout\CreatePayoutRequest;
use Xendit\Payout\PayoutApi;
use Xendit\Refund\CreateRefund;
use Xendit\Refund\RefundApi;
use Xendit\XenditSdkException;

class XenditDriver implements DriverInterface, SupportsCharge, SupportsRefund, SupportsStatus, SupportsWebhookParsing, SupportsWebhookVerification
{
    use HasCapabilities;

    public function __construct(
        protected readonly XenditConfig $config,
        protected readonly InvoiceApi $invoiceApi,
        protected readonly TransactionApi $transactionApi,
        protected readonly XenditSignatureVerifier $signatureVerifier,
        protected readonly XenditWebhookParser $webhookParser,
        protected readonly ?RefundApi $refundApi = null,
        protected readonly ?PaymentMethodApi $paymentMethodApi = null,
        protected readonly ?PaymentRequestApi $paymentRequestApi = null,
        protected readonly ?CustomerApi $customerApi = null,
        protected readonly ?PayoutApi $payoutApi = null,
        protected readonly ?BalanceApi $balanceApi = null,
    ) {
        Configuration::setXenditKey($this->config->secretKey);
    }

    public function getName(): string
    {
        return 'xendit';
    }

    public function getCapabilities(): array
    {
        return [
            Capability::Charge,
            Capability::Refund,
            Capability::Status,
            Capability::WebhookVerification,
            Capability::WebhookParsing,
        ];
    }

    public function charge(ChargeRequest $request): ChargeResponse
    {
        $payload = new CreateInvoiceRequest([
            'external_id' => $request->merchantOrderId,
            'description' => $request->description ?: 'PayID '.$request->merchantOrderId,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'invoice_duration' => $this->config->invoiceDurationSeconds,
            'success_redirect_url' => $request->successUrl,
            'failure_redirect_url' => $request->failureUrl,
            'customer' => [
                'given_names' => $request->customer->name,
                'email' => $request->customer->email,
            ],
            'metadata' => array_merge($request->metadata, [
                'payid_channel' => $request->channel->value,
            ]),
        ]);

        $raw = $this->sdkCall(fn () => $this->invoiceApi->createInvoice($payload));

        return ChargeResponse::make([
            'provider_name' => 'xendit',
            'provider_transaction_id' => (string) data_get($raw, 'id', ''),
            'merchant_order_id' => (string) data_get($raw, 'external_id', $request->merchantOrderId),
            'status' => $this->mapStatus((string) data_get($raw, 'status', 'PENDING')),
            'payment_url' => data_get($raw, 'invoice_url'),
            'raw_response' => $raw,
            'expires_at' => data_get($raw, 'expiry_date'),
        ]);
    }

    public function status(string $merchantOrderId): StatusResponse
    {
        $invoice = $this->findInvoiceByMerchantOrderId($merchantOrderId);

        return StatusResponse::make([
            'provider_name' => 'xendit',
            'provider_transaction_id' => (string) data_get($invoice, 'id', ''),
            'merchant_order_id' => (string) data_get($invoice, 'external_id', $merchantOrderId),
            'status' => $this->mapStatus((string) data_get($invoice, 'status', 'PENDING')),
            'raw_response' => $invoice,
            'paid_at' => data_get($invoice, 'paid_at'),
            'amount' => (int) data_get($invoice, 'amount', 0),
            'currency' => (string) data_get($invoice, 'currency', 'IDR'),
        ]);
    }

    public function refund(RefundRequest $request): RefundResponse
    {
        if (! $this->refundApi instanceof RefundApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Refund API client is not available.',
                httpStatus: 500,
            );
        }

        $invoice = $this->findInvoiceByMerchantOrderId($request->merchantOrderId);

        $payload = new CreateRefund([
            'invoice_id' => (string) data_get($invoice, 'id', ''),
            'reference_id' => $request->refundKey ?: 'payid-refund-'.$request->merchantOrderId,
            'amount' => $request->amount,
            'currency' => (string) data_get($invoice, 'currency', 'IDR'),
            'reason' => $request->reason ?: 'REQUESTED_BY_USER',
            'metadata' => [
                'merchant_order_id' => $request->merchantOrderId,
            ],
        ]);

        $raw = $this->sdkCall(fn () => $this->refundApi->createRefund(
            $request->refundKey,
            null,
            $payload,
        ));

        $isFailed = (string) data_get($raw, 'failure_code', '') !== '';

        return RefundResponse::make([
            'provider_name' => 'xendit',
            'merchant_order_id' => $request->merchantOrderId,
            'refund_id' => (string) data_get($raw, 'id', data_get($raw, 'reference_id', '')),
            'status' => $isFailed ? PaymentStatus::Failed : PaymentStatus::Refunded,
            'raw_response' => $raw,
            'amount' => (int) data_get($raw, 'amount', $request->amount),
            'refunded_at' => data_get($raw, 'updated', data_get($raw, 'created')),
        ]);
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPaymentMethod(array $payload): array
    {
        if (! $this->paymentMethodApi instanceof PaymentMethodApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Payment Method API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->paymentMethodApi->createPaymentMethod(
            null,
            new PaymentMethodParameters($payload),
        ));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function getPaymentMethod(string $paymentMethodId): array
    {
        if (! $this->paymentMethodApi instanceof PaymentMethodApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Payment Method API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->paymentMethodApi->getPaymentMethodByID($paymentMethodId));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPaymentRequest(array $payload, ?string $idempotencyKey = null): array
    {
        if (! $this->paymentRequestApi instanceof PaymentRequestApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Payment Request API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->paymentRequestApi->createPaymentRequest(
            $idempotencyKey,
            null,
            null,
            new PaymentRequestParameters($payload),
        ));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function getPaymentRequest(string $paymentRequestId): array
    {
        if (! $this->paymentRequestApi instanceof PaymentRequestApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Payment Request API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->paymentRequestApi->getPaymentRequestByID($paymentRequestId));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createCustomer(array $payload, ?string $idempotencyKey = null): array
    {
        if (! $this->customerApi instanceof CustomerApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Customer API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->customerApi->createCustomer(
            $idempotencyKey,
            null,
            new CustomerRequest($payload),
        ));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function getCustomer(string $customerId): array
    {
        if (! $this->customerApi instanceof CustomerApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Customer API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->customerApi->getCustomer($customerId));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPayout(array $payload, string $idempotencyKey): array
    {
        if (! $this->payoutApi instanceof PayoutApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Payout API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->payoutApi->createPayout(
            $idempotencyKey,
            null,
            new CreatePayoutRequest($payload),
        ));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function getPayout(string $payoutId): array
    {
        if (! $this->payoutApi instanceof PayoutApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Payout API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->payoutApi->getPayoutById($payoutId));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function getBalance(string $accountType = 'CASH', ?string $currency = null): array
    {
        if (! $this->balanceApi instanceof BalanceApi) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Balance API client is not available.',
                httpStatus: 500,
            );
        }

        return $this->sdkCall(fn () => $this->balanceApi->getBalance(
            $accountType,
            $currency,
            null,
            null,
        ));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function getTransaction(string $transactionId): array
    {
        return $this->sdkCall(fn () => $this->transactionApi->getTransactionByID($transactionId));
    }

    /**
     * Driver-specific extension API (outside PayID manager contract).
     *
     * @return array<string, mixed>
     */
    public function listTransactions(?string $referenceId = null, int $limit = 10): array
    {
        return $this->sdkCall(fn () => $this->transactionApi->getAllTransactions(
            null,
            null,
            null,
            null,
            $referenceId,
            null,
            null,
            null,
            null,
            null,
            null,
            $limit,
            null,
            null,
        ));
    }

    public function verifyWebhook(Request $request): bool
    {
        return $this->signatureVerifier->verify($request);
    }

    public function parseWebhook(Request $request): NormalizedWebhook
    {
        return $this->webhookParser->parse($request, $this->verifyWebhook($request));
    }

    protected function mapStatus(string $status): PaymentStatus
    {
        return match (strtoupper($status)) {
            'PAID', 'SETTLED', 'SUCCEEDED' => PaymentStatus::Paid,
            'CAPTURED' => PaymentStatus::Paid,
            'REQUIRES_ACTION', 'AWAITING_CAPTURE', 'REQUIRES_CAPTURE' => PaymentStatus::Pending,
            'EXPIRED' => PaymentStatus::Expired,
            'FAILED' => PaymentStatus::Failed,
            'CANCELLED', 'CANCELED', 'VOIDED' => PaymentStatus::Cancelled,
            'AUTHORIZED' => PaymentStatus::Authorized,
            'REFUNDED' => PaymentStatus::Refunded,
            'PARTIALLY_REFUNDED' => PaymentStatus::PartiallyRefunded,
            'PENDING' => PaymentStatus::Pending,
            default => PaymentStatus::Created,
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function findInvoiceByMerchantOrderId(string $merchantOrderId): array
    {
        $rawList = $this->sdkCall(fn () => $this->invoiceApi->getInvoices(
            null,
            $merchantOrderId,
            null,
            1,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));

        $invoice = data_get($rawList, '0') ?? data_get($rawList, 'data.0');

        if (! is_array($invoice)) {
            throw new ProviderApiException(
                driver: 'xendit',
                message: 'Invoice not found for merchant order ['.$merchantOrderId.']',
                httpStatus: 404,
                rawResponse: is_array($rawList) ? $rawList : ['response' => $rawList],
            );
        }

        return $invoice;
    }

    /**
     * @return array<string, mixed>
     */
    protected function sdkCall(callable $callback): array
    {
        try {
            $raw = $callback();

            return $this->toArray($raw);
        } catch (XenditSdkException $e) {
            $rawResponse = $this->toArray($e->getRawResponse());
            $status = (int) ($e->getStatus() ?: $e->getCode());

            throw new ProviderApiException(
                driver: 'xendit',
                message: $e->getErrorMessage() ?: $e->getMessage(),
                httpStatus: $status,
                rawResponse: $rawResponse,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new ProviderNetworkException('xendit', $e->getMessage(), $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function toArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            $encoded = json_encode($value);

            if (is_string($encoded)) {
                $decoded = json_decode($encoded, true);

                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        return [];
    }
}
