<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Service;

use Payplug\PayplugWoocommerce\Service\Api;
use PHPUnit\Framework\TestCase;

class Api_test extends TestCase
{
    protected function tearDown(): void
    {
        delete_option('woocommerce_payplug_settings');
        parent::tearDown();
    }

    public function test_legacy_session_uses_its_stored_api_key_in_both_modes(): void
    {
        update_option('woocommerce_payplug_settings', [
            'mode' => false,
            'api_key' => '{"test":"sk_test_x","live":"sk_live_x"}',
            'jwt' => '{}',
            'oauth_client_data' => '{}',
        ]);

        self::assertSame('sk_test_x', (new Api())->get_bearer_token('test'));
        self::assertSame('sk_live_x', (new Api())->get_bearer_token('live'));
    }
}
