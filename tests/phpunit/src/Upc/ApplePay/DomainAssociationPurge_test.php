<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Upc\ApplePay;

use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\ArrayLogger;
use Payplug\PayplugWoocommerce\Tests\phpunit\src\Support\DomainAssociationFixtures;
use Payplug\PayplugWoocommerce\Upc\Adapters\WooCommerceDomainAssociationStorage;
use Payplug\PayplugWoocommerce\Upc\ApplePay\DomainAssociationPurge;
use PHPUnit\Framework\TestCase;

class DomainAssociationPurge_test extends TestCase
{
    private const STATUS = ['lastAttemptAt' => 1793207042, 'lastSuccessAt' => 1793207042, 'lastError' => null];

    /**
     * @var ArrayLogger
     */
    private $logger;

    /**
     * @var WooCommerceDomainAssociationStorage
     */
    private $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new ArrayLogger();
        $this->storage = new WooCommerceDomainAssociationStorage();
    }

    protected function tearDown(): void
    {
        delete_option(WooCommerceDomainAssociationStorage::CONTENT_OPTION);
        delete_option(WooCommerceDomainAssociationStorage::STATUS_OPTION);
        delete_option(WooCommerceDomainAssociationStorage::PURGED_OPTION);
        parent::tearDown();
    }

    public function testDisablingApplePayPurgesTheFileAndItsStatus(): void
    {
        $this->store_file();

        $this->purge()->handle(self::settings(true), self::settings(false));
        wp_cache_flush();

        $this->assertNull($this->storage->readContent());
        $this->assertSame(['lastAttemptAt' => null, 'lastSuccessAt' => null, 'lastError' => null], $this->storage->readStatus());
        $this->assertTrue($this->storage->isPurged());
        $this->assertSame([], $this->logger->records);
    }

    public function testEnablingApplePayKeepsTheFileAndClearsTheMarker(): void
    {
        $this->storage->purge();
        $this->store_file();

        $this->purge()->handle(self::settings(false), self::settings(true));

        $this->assertFalse($this->storage->isPurged());
        $this->assertSame(DomainAssociationFixtures::valid(), $this->storage->readContent());
        $this->assertSame(self::STATUS, $this->storage->readStatus());
    }

    public function unchangedFlags(): array
    {
        return [
            'enabled, other settings changed' => [true],
            'disabled, other settings changed' => [false],
        ];
    }

    /**
     * @dataProvider unchangedFlags
     */
    public function testSavingOtherSettingsKeepsEverything(bool $active): void
    {
        $this->store_file();
        $old = self::settings($active);
        $new = self::settings($active);
        $new['mode'] = '0';
        $new['payment_methods']['configuration']['apple_pay']['carriers'] = '["flat_rate"]';

        $this->purge()->handle($old, $new);

        $this->assertSame(DomainAssociationFixtures::valid(), $this->storage->readContent());
        $this->assertSame(self::STATUS, $this->storage->readStatus());
        $this->assertFalse($this->storage->isPurged());
    }

    public function testSavingWithApplePayStillDisabledKeepsTheFileOfAMerchantWhoNeverEnabledIt(): void
    {
        $this->store_file();

        $this->purge()->handle(self::settings(false), self::settings(false));

        $this->assertSame(DomainAssociationFixtures::valid(), $this->storage->readContent());
        $this->assertFalse($this->storage->isPurged());
    }

    public function enabledFlags(): array
    {
        return [
            'true' => [true],
            'integer 1' => [1],
            'string "1"' => ['1'],
            'string "yes"' => ['yes'],
        ];
    }

    /**
     * @dataProvider enabledFlags
     *
     * @param mixed $flag
     */
    public function testEnabledFlagsAreNormalised($flag): void
    {
        $this->assertTrue(DomainAssociationPurge::apple_pay_enabled(self::settings($flag)));
    }

    public function disabledSettings(): array
    {
        return [
            'no settings' => [false],
            'null' => [null],
            'empty string' => [''],
            'not an array' => ['corrupted'],
            'empty array' => [[]],
            'payment_methods not an array' => [['payment_methods' => 'corrupted']],
            'no configuration' => [['payment_methods' => ['permissions' => []]]],
            'no apple_pay' => [['payment_methods' => ['configuration' => ['payplug' => ['active' => true]]]]],
            'apple_pay not an array' => [['payment_methods' => ['configuration' => ['apple_pay' => true]]]],
            'active missing' => [['payment_methods' => ['configuration' => ['apple_pay' => ['carriers' => '[]']]]]],
            'active false' => [self::settings(false)],
            'active null' => [self::settings(null)],
            'active "0"' => [self::settings('0')],
            'active ""' => [self::settings('')],
            'active "no"' => [self::settings('no')],
            'active 0' => [self::settings(0)],
        ];
    }

    /**
     * @dataProvider disabledSettings
     *
     * @param mixed $settings
     */
    public function testMissingOrMalformedSettingsCountAsDisabled($settings): void
    {
        $this->assertFalse(DomainAssociationPurge::apple_pay_enabled($settings));
    }

    public function testSettingsLosingTheApplePayConfigurationPurge(): void
    {
        $this->store_file();

        $this->purge()->handle(self::settings(true), []);

        $this->assertNull($this->storage->readContent());
        $this->assertTrue($this->storage->isPurged());
    }

    public function testSettingsWrittenFromMalformedToEnabledOnlyClearTheMarker(): void
    {
        $this->storage->purge();
        $this->store_file();

        $this->purge()->handle('corrupted', self::settings('1'));

        $this->assertFalse($this->storage->isPurged());
        $this->assertSame(DomainAssociationFixtures::valid(), $this->storage->readContent());
    }

    public function testDisablingWithNothingStoredSetsTheMarkerWithoutLogging(): void
    {
        $this->purge()->handle(self::settings(true), self::settings(false));

        $this->assertTrue($this->storage->isPurged());
        $this->assertSame([], $this->logger->records);
    }

    public function testAStorageFailureIsLoggedAndNeverThrown(): void
    {
        $this->store_file();
        $refuse = DomainAssociationFixtures::refuseDeleteOf(WooCommerceDomainAssociationStorage::CONTENT_OPTION);
        add_filter('query', $refuse);

        try {
            $this->purge()->handle(self::settings(true), self::settings(false));
        } finally {
            remove_filter('query', $refuse);
        }
        wp_cache_flush();

        $this->assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        $this->assertSame('error', $level);
        $this->assertSame('apple_pay.well_known.purge_failed', $message);
        $this->assertStringContainsString(WooCommerceDomainAssociationStorage::CONTENT_OPTION, $context['message']);
        $this->assertSame(DomainAssociationFixtures::valid(), $this->storage->readContent());
        $this->assertTrue($this->storage->isPurged());
    }

    public function testRegistersOnTheSettingsUpdate(): void
    {
        $purge = $this->purge();

        $purge->register();

        $this->assertSame(10, has_action('update_option_woocommerce_payplug_settings', [$purge, 'handle']));
        remove_action('update_option_woocommerce_payplug_settings', [$purge, 'handle']);
    }

    private function purge(): DomainAssociationPurge
    {
        return new DomainAssociationPurge($this->storage, $this->logger);
    }

    private function store_file(): void
    {
        update_option(WooCommerceDomainAssociationStorage::CONTENT_OPTION, DomainAssociationFixtures::valid(), false);
        update_option(WooCommerceDomainAssociationStorage::STATUS_OPTION, self::STATUS, false);
    }

    /**
     * @param mixed $active
     */
    private static function settings($active): array
    {
        return [
            'enabled' => 'yes',
            'mode' => '1',
            'payment_methods' => [
                'configuration' => ['apple_pay' => ['active' => $active, 'carriers' => '[]']],
                'permissions' => ['apple_pay' => ['enabled' => true]],
            ],
        ];
    }
}
