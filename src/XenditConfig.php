<?php

namespace Aliziodev\PayIdXendit;

use InvalidArgumentException;

final class XenditConfig
{
    public function __construct(
        public readonly string $environment,
        public readonly string $secretKey,
        public readonly ?string $publicKey,
        public readonly ?string $webhookToken,
        public readonly int $invoiceDurationSeconds,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $secretKey = (string) ($config['secret_key'] ?? '');

        if ($secretKey === '') {
            throw new InvalidArgumentException('XENDIT_SECRET_KEY is required.');
        }

        return new self(
            environment: (string) ($config['environment'] ?? 'test'),
            secretKey: $secretKey,
            publicKey: isset($config['public_key']) ? (string) $config['public_key'] : null,
            webhookToken: isset($config['webhook_token']) ? (string) $config['webhook_token'] : null,
            invoiceDurationSeconds: max(300, (int) ($config['invoice_duration_seconds'] ?? 86400)),
        );
    }
}
