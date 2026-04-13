<?php

namespace Aliziodev\PayIdXendit\Webhooks;

use Aliziodev\PayIdXendit\XenditConfig;
use Illuminate\Http\Request;

final class XenditSignatureVerifier
{
    public function __construct(
        protected readonly XenditConfig $config,
    ) {}

    public function verify(Request $request): bool
    {
        $token = trim((string) $this->config->webhookToken);

        if ($token === '') {
            return false;
        }

        $incoming = (string) ($request->header('x-callback-token')
            ?? $request->header('X-CALLBACK-TOKEN')
            ?? '');

        return $incoming !== '' && hash_equals($token, $incoming);
    }
}
