<?php

use Aliziodev\PayIdXendit\XenditConfig;

it('config loads xendit config from array', function () {
    $config = XenditConfig::fromArray([
        'environment' => 'test',
        'secret_key' => 'xnd_test_secret',
        'public_key' => 'xnd_public',
        'webhook_token' => 'token123',
    ]);

    expect($config->environment)->toBe('test')
        ->and($config->secretKey)->toBe('xnd_test_secret')
        ->and($config->publicKey)->toBe('xnd_public')
        ->and($config->webhookToken)->toBe('token123')
        ->and($config->invoiceDurationSeconds)->toBe(86400);
});

it('config throws when secret key is missing', function () {
    XenditConfig::fromArray([
        'environment' => 'test',
    ]);
})->throws(InvalidArgumentException::class);
