<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Service;

use PHPUnit\Framework\TestCase;

class McpAbility_test extends TestCase
{
    private $user_ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('wp_get_ability')) {
            $this->markTestSkipped('The Abilities API is not available in this WordPress.');
        }
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        foreach ($this->user_ids as $user_id) {
            wp_delete_user($user_id);
        }
        $this->user_ids = [];
        parent::tearDown();
    }

    public function testPaymentLinkAbilityIsPublicForMcp(): void
    {
        $meta = wp_get_ability('payplug/create-payment-link')->get_meta();

        $this->assertTrue($meta['mcp']['public'] ?? false);
    }

    public function testPaymentLinkAbilityStillRequiresManageWoocommerce(): void
    {
        $ability = wp_get_ability('payplug/create-payment-link');

        $this->login_as('subscriber');
        $this->assertFalse($ability->check_permissions());

        $this->login_as('administrator');
        $this->assertTrue($ability->check_permissions());
    }

    public function testVariationAttributesAreDeclaredAsOptional(): void
    {
        $schema = wp_get_ability('payplug/create-payment-link')->get_input_schema();
        $line = $schema['properties']['cart']['properties']['products']['items'];

        $this->assertArrayHasKey('variation', $line['properties']);
        $this->assertSame(['object', 'null'], $line['properties']['variation']['type']);
        $this->assertNotEmpty($line['properties']['variation']['description']);
        $this->assertNotContains('variation', $line['required']);
    }

    /**
     * @dataProvider acceptedVariationAttributes
     */
    public function testProductLineIsAccepted(array $options): void
    {
        $this->assertTrue($this->validate_product_line($options));
    }

    public function acceptedVariationAttributes(): array
    {
        return [
            'no variation' => [[]],
            'empty array' => [['variation' => []]],
            'empty object' => [['variation' => new \stdClass()]],
            'attribute name' => [['variation' => ['color' => 'red']]],
            'attribute name with the prefix' => [['variation' => ['attribute_pa_color' => 'red', 'attribute_size' => 'large']]],
            'null' => [['variation' => null]],
            'integer value' => [['variation' => ['size' => 42]]],
            'decimal value' => [['variation' => ['size' => 42.5]]],
            'numeric attribute name' => [['variation' => ['2024' => 'red']]],
        ];
    }

    /**
     * @dataProvider refusedVariationAttributes
     */
    public function testMalformedVariationAttributesAreRefused($variation): void
    {
        $result = $this->validate_product_line(['variation' => $variation]);

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('ability_invalid_input', $result->get_error_code());
    }

    public function refusedVariationAttributes(): array
    {
        return [
            'text' => ['color: red'],
            'nested value' => [['color' => ['red']]],
            'boolean value' => [['color' => true]],
            'null value' => [['color' => null]],
        ];
    }

    /**
     * @return true|\WP_Error
     */
    private function validate_product_line(array $options)
    {
        return wp_get_ability('payplug/create-payment-link')->validate_input([
            'customer' => [
                'customer_id' => 0,
                'customer_address_email' => 'buyer@example.org',
                'customer_address_first_name' => 'Ada',
                'customer_address_last_name' => 'Buyer',
                'customer_address_address1' => '1 rue de Test',
                'customer_address_postcode' => '75001',
                'customer_address_city' => 'Paris',
                'customer_address_country' => 'FR',
                'customer_address_language' => 'fr',
            ],
            'cart' => ['products' => [array_merge(['product_id' => 1, 'qty' => 1], $options)]],
        ]);
    }

    private function login_as(string $role): void
    {
        $user_id = wp_insert_user([
            'user_login' => uniqid('payplug_' . $role . '_'),
            'user_pass' => wp_generate_password(),
            'role' => $role,
        ]);
        $this->assertIsInt($user_id);
        $this->user_ids[] = $user_id;
        wp_set_current_user($user_id);
    }
}
