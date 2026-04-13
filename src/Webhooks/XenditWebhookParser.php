<?php

namespace Aliziodev\PayIdXendit\Webhooks;

use Aliziodev\PayId\DTO\NormalizedWebhook;
use Aliziodev\PayId\Enums\PaymentChannel;
use Aliziodev\PayId\Enums\PaymentStatus;
use Aliziodev\PayId\Exceptions\WebhookParsingException;
use Illuminate\Http\Request;

final class XenditWebhookParser
{
    public function parse(Request $request, bool $signatureValid): NormalizedWebhook
    {
        $payload = $request->all();

        $merchantOrderId = (string) data_get($payload, 'external_id', data_get($payload, 'data.reference_id', ''));

        if ($merchantOrderId === '') {
            throw new WebhookParsingException('xendit', 'Missing external_id/reference_id in webhook payload.');
        }

        $statusRaw = (string) data_get($payload, 'status', data_get($payload, 'data.status', 'PENDING'));

        return NormalizedWebhook::make([
            'provider' => 'xendit',
            'merchant_order_id' => $merchantOrderId,
            'provider_transaction_id' => (string) data_get($payload, 'id', data_get($payload, 'data.id', '')),
            'event_type' => (string) data_get($payload, 'event', 'invoice.callback'),
            'status' => $this->mapStatus($statusRaw),
            'amount' => (int) data_get($payload, 'paid_amount', data_get($payload, 'data.amount', 0)),
            'currency' => (string) data_get($payload, 'currency', data_get($payload, 'data.currency', 'IDR')),
            'channel' => $this->mapChannel($this->extractChannel($payload)),
            'signature_valid' => $signatureValid,
            'raw_payload' => $payload,
            'occurred_at' => data_get($payload, 'paid_at', data_get($payload, 'data.updated', now()->toISOString())),
        ]);
    }

    protected function mapStatus(string $status): PaymentStatus
    {
        return match (strtoupper($status)) {
            'PAID', 'SETTLED', 'SUCCEEDED' => PaymentStatus::Paid,
            'REQUIRES_ACTION', 'AWAITING_CAPTURE' => PaymentStatus::Pending,
            'VOIDED' => PaymentStatus::Cancelled,
            'EXPIRED' => PaymentStatus::Expired,
            'FAILED' => PaymentStatus::Failed,
            'CANCELLED', 'CANCELED' => PaymentStatus::Cancelled,
            'AUTHORIZED' => PaymentStatus::Authorized,
            'PENDING' => PaymentStatus::Pending,
            default => PaymentStatus::Created,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractChannel(array $payload): string
    {
        $candidates = [
            data_get($payload, 'payment_channel'),
            data_get($payload, 'payment_method'),
            data_get($payload, 'data.channel_code'),
            data_get($payload, 'data.payment_method.channel_code'),
            data_get($payload, 'data.payment_method.virtual_account.channel_code'),
            data_get($payload, 'data.payment_method.ewallet.channel_code'),
            data_get($payload, 'data.payment_method.qr_code.channel_code'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    protected function mapChannel(string $channel): ?PaymentChannel
    {
        return match (strtoupper($channel)) {
            'BCA' => PaymentChannel::VaBca,
            'BNI' => PaymentChannel::VaBni,
            'BRI' => PaymentChannel::VaBri,
            'MANDIRI' => PaymentChannel::VaMandiri,
            'PERMATA' => PaymentChannel::VaPermata,
            'CIMB', 'CIMB_NIAGA' => PaymentChannel::VaCimb,
            'QRIS' => PaymentChannel::Qris,
            'OVO' => PaymentChannel::Ovo,
            'DANA' => PaymentChannel::Dana,
            'SHOPEEPAY' => PaymentChannel::Shopeepay,
            'GOPAY' => PaymentChannel::Gopay,
            default => null,
        };
    }
}
