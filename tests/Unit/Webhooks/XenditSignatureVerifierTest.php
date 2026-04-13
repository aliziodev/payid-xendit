<?php

use Aliziodev\PayIdXendit\Webhooks\XenditSignatureVerifier;
use Aliziodev\PayIdXendit\XenditConfig;
use Illuminate\Http\Request;

it('verifier returns true when callback token matches', function () {
    $config = XenditConfig::fromArray([
        'secret_key' => 'xnd_secret',
        'webhook_token' => 'abc123',
    ]);

    $request = Request::create('/webhooks/xendit', 'POST');
    $request->headers->set('x-callback-token', 'abc123');

    $verifier = new XenditSignatureVerifier($config);

    expect($verifier->verify($request))->toBeTrue();
});

it('verifier returns false when callback token is invalid', function () {
    $config = XenditConfig::fromArray([
        'secret_key' => 'xnd_secret',
        'webhook_token' => 'abc123',
    ]);

    $request = Request::create('/webhooks/xendit', 'POST');
    $request->headers->set('x-callback-token', 'wrong');

    $verifier = new XenditSignatureVerifier($config);

    expect($verifier->verify($request))->toBeFalse();
});
