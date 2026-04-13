<?php

namespace Aliziodev\PayIdXendit\Tests;

use Aliziodev\PayId\PayIdServiceProvider;
use Aliziodev\PayIdXendit\XenditServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('payid.default', 'xendit');
        $this->app['config']->set('payid.drivers.xendit', [
            'driver' => 'xendit',
            'environment' => 'test',
            'secret_key' => 'xnd_development_test',
            'public_key' => 'xnd_public_test',
            'webhook_token' => 'webhook-test-token',
        ]);
    }

    protected function getPackageProviders($app): array
    {
        return [
            PayIdServiceProvider::class,
            XenditServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('payid.default', 'xendit');

        $app['config']->set('payid.drivers.xendit', [
            'driver' => 'xendit',
            'environment' => 'test',
            'secret_key' => 'xnd_development_test',
            'public_key' => 'xnd_public_test',
            'webhook_token' => 'webhook-test-token',
        ]);
    }
}
