# PayID Xendit Driver

Driver Xendit untuk aliziodev/payid.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/aliziodev/payid-xendit.svg?style=flat-square)](https://packagist.org/packages/aliziodev/payid-xendit)
[![Total Downloads](https://img.shields.io/packagist/dt/aliziodev/payid-xendit.svg?style=flat-square)](https://packagist.org/packages/aliziodev/payid-xendit)

Scope MVP package ini:

- charge via Xendit Invoice API
- status via Invoice lookup
- webhook verification + parsing (invoice callback)

## Requirements

- PHP 8.2+
- Laravel 11 / 12 / 13
- aliziodev/payid ^0.1

## Instalasi

```bash
composer require aliziodev/payid
composer require aliziodev/payid-xendit
```

## Konfigurasi

Gunakan konfigurasi driver xendit di config/payid.php:

```php
'xendit' => [
    'driver' => 'xendit',
    'environment' => env('XENDIT_ENV', 'test'),
    'secret_key' => env('XENDIT_SECRET_KEY'),
    'public_key' => env('XENDIT_PUBLIC_KEY'),
    'webhook_token' => env('XENDIT_WEBHOOK_TOKEN'),
],
```

## Contoh End-to-End MVP

### 1) Charge

```php
use Aliziodev\PayId\DTO\ChargeRequest;
use Aliziodev\PayId\Enums\PaymentChannel;
use Illuminate\Support\Facades\PayId;

$response = PayId::driver('xendit')->charge(ChargeRequest::make([
    'merchant_order_id' => 'ORDER-1001',
    'amount' => 150000,
    'currency' => 'IDR',
    'channel' => PaymentChannel::Qris,
    'customer' => [
        'name' => 'Alizio',
        'email' => 'budi@example.com',
    ],
    'description' => 'Checkout ORDER-1001',
    'success_url' => 'https://example.com/checkout/success',
    'failure_url' => 'https://example.com/checkout/failed',
]));

// URL pembayaran invoice Xendit
$paymentUrl = $response->paymentUrl;
```

### 2) Status

```php
use Illuminate\Support\Facades\PayId;

$status = PayId::driver('xendit')->status('ORDER-1001');

// Canonical status PayID: created|pending|authorized|paid|failed|expired|cancelled|refunded|partially_refunded
$canonicalStatus = $status->status->value;
```

### 3) Webhook

PayID sudah menyediakan route webhook bawaan via `payid/webhook/{driver}`.

Contoh endpoint listener aplikasi:

```php
use Aliziodev\PayId\Events\WebhookReceived;
use Illuminate\Support\Facades\Event;

Event::listen(WebhookReceived::class, function (WebhookReceived $event): void {
    $webhook = $event->webhook;

    // $webhook->provider           => xendit
    // $webhook->merchantOrderId    => ORDER-xxxx
    // $webhook->status->value      => canonical status PayID
    // $webhook->signatureValid     => hasil verifikasi token X-CALLBACK-TOKEN

    // Simpan ke domain order/subscription kamu di sini.
});
```

Pastikan `XENDIT_WEBHOOK_TOKEN` sesuai token callback di dashboard Xendit.

## CI dan Release

- CI workflow berjalan pada push/PR ke `main`:
    - `composer validate --strict`
    - `composer lint-check`
    - `composer test`
- Auto tag release membaca versi dari `composer.json`:
    - `extra.release.version`
- Saat `composer.json` berubah di `main`, workflow otomatis:
    - membuat tag `v<version>` jika belum ada
    - membuat GitHub Release dengan auto-generated notes

Langkah rilis maintainer:

1. Update `extra.release.version` di `composer.json`.
2. Merge/push ke `main`.
3. Workflow akan membuat tag dan release otomatis.

## Lisensi

MIT
