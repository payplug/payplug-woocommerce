<?php

namespace Payplug\PayplugWoocommerce\Upc\ApplePay;

use Payplug\PayplugWoocommerce\Upc\Adapters\WooCommerceDomainAssociationStorage;
use PayplugUnifiedCore\Services\DomainAssociationService;

/**
 * Back-office Resync: downloads the Apple Pay domain-association file again and returns the
 * refreshed diagnostics. Nothing is downloaded while the file is purged because Apple Pay is
 * disabled.
 */
final class DomainAssociationResync
{
    public const STATUS_DISABLED = 'disabled';

    /**
     * @var callable(): DomainAssociationService
     */
    private $service_factory;

    /**
     * @var DomainAssociationDiagnostics
     */
    private $diagnostics;

    /**
     * @var WooCommerceDomainAssociationStorage
     */
    private $storage;

    public function __construct(callable $service_factory, DomainAssociationDiagnostics $diagnostics, WooCommerceDomainAssociationStorage $storage)
    {
        $this->service_factory = $service_factory;
        $this->diagnostics = $diagnostics;
        $this->storage = $storage;
    }

    /**
     * @return array{success: bool, status: string, diagnostics: array}
     */
    public function handle(): array
    {
        if ($this->storage->isPurged()) {
            return [
                'success' => false,
                'status' => self::STATUS_DISABLED,
                'diagnostics' => array_merge($this->diagnostics->diagnostics(), [
                    'last_error' => esc_html(__('payplug_applepay_domain_resync_disabled', 'payplug')),
                ]),
            ];
        }

        $result = call_user_func($this->service_factory)->refresh();

        return [
            'success' => !$result->isFailed(),
            'status' => $result->status,
            'diagnostics' => $this->diagnostics->diagnostics(),
        ];
    }
}
