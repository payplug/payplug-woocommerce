<?php

namespace Payplug\PayplugWoocommerce\Upc\ApplePay;

use Payplug\PayplugWoocommerce\Upc\Adapters\WooCommerceDomainAssociationStorage;
use PayplugUnifiedCore\Contracts\ILogger;

/**
 * Removes the stored Apple Pay domain-association file and its status when a settings update turns
 * Apple Pay off, and lets the first sync download it again when Apple Pay is turned back on.
 *
 * Only the transition purges: while Apple Pay has never been enabled the file must stay published,
 * as the plugin's Apple Pay setting can only be enabled once Apple has verified it.
 */
final class DomainAssociationPurge
{
    /**
     * @var WooCommerceDomainAssociationStorage
     */
    private $storage;

    /**
     * @var ILogger
     */
    private $logger;

    public function __construct(WooCommerceDomainAssociationStorage $storage, ILogger $logger)
    {
        $this->storage = $storage;
        $this->logger = $logger;
    }

    public function register(): void
    {
        add_action('update_option_woocommerce_payplug_settings', [$this, 'handle'], 10, 2);
    }

    /**
     * Never throws: the settings are already saved when it runs.
     *
     * @param mixed $old_value
     * @param mixed $new_value
     */
    public function handle($old_value, $new_value): void
    {
        $was_enabled = self::apple_pay_enabled($old_value);
        $is_enabled = self::apple_pay_enabled($new_value);

        if ($was_enabled && !$is_enabled) {
            try {
                $this->storage->purge();
            } catch (\Throwable $e) {
                $this->logger->error('apple_pay.well_known.purge_failed', ['message' => $e->getMessage()]);
            }
        } elseif (!$was_enabled && $is_enabled) {
            $this->storage->clearPurged();
        }
    }

    /**
     * @param mixed $settings
     */
    public static function apple_pay_enabled($settings): bool
    {
        $active = is_array($settings) ? ($settings['payment_methods']['configuration']['apple_pay']['active'] ?? null) : null;

        return in_array($active, [true, 1, '1', 'yes'], true);
    }
}
