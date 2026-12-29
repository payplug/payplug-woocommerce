<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Service;

use Payplug\PayplugWoocommerce\Service\Mcp;
use PHPUnit\Framework\TestCase;

class McpCreateByLink_test extends TestCase
{
    private const UNKNOWN_ID = 99999999;

    private $mcp;
    private $products = [];
    private $order_ids_before = [];
    private $currency_before;

    protected function setUp(): void
    {
        parent::setUp();
        $this->currency_before = get_option('woocommerce_currency');
        update_option('woocommerce_currency', 'EUR');
        $this->order_ids_before = $this->order_ids();
        $this->mcp = new class () extends Mcp {
            public $dto_params;

            /** @var \WC_Order the order as it was when the payload was built */
            public $order;

            protected function createPaymentInputDto(array $params)
            {
                $this->dto_params = $params;
                $this->order = wc_get_order($params['order_id']);
                foreach ($this->order->get_items() as $item) {
                    $item->get_meta_data(); // Loaded on first read, so before the order is deleted.
                }

                return ['result' => false, 'code' => 500, 'message' => 'Stopped before the API', 'dto' => null];
            }

            protected function validateApiKey()
            {
                return null;
            }

            public function validation_error(array $cart): ?array
            {
                return $this->validateCreateByLinkParams([], $cart);
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->new_order_ids() as $order_id) {
            wc_get_order($order_id)->delete(true);
        }
        foreach (array_reverse($this->products) as $product) {
            $product->delete(true);
        }
        $this->products = [];
        if (false === $this->currency_before) {
            delete_option('woocommerce_currency');
        } else {
            update_option('woocommerce_currency', $this->currency_before);
        }
        parent::tearDown();
    }

    /**
     * @dataProvider requestedVariations
     */
    public function testVariationIsChargedAtItsOwnPrice(string $size, int $qty, float $total, int $amount): void
    {
        [$parent, $variations] = $this->variable_product();

        $line = $this->charged_line($parent->get_id(), $qty, ['variation_id' => $variations[$size]->get_id()], $total, $amount);

        $this->assertSame($parent->get_id(), $line->get_product_id());
        $this->assertSame($variations[$size]->get_id(), $line->get_variation_id());
        $this->assertSame($qty, $line->get_quantity());
        $this->assertSame($size, $line->get_meta('size'));
    }

    public function requestedVariations(): array
    {
        return [
            'cheapest variation' => ['small', 1, 10.0, 1000],
            'most expensive variation' => ['large', 1, 50.0, 5000],
            'most expensive variation, three units' => ['large', 3, 150.0, 15000],
        ];
    }

    /**
     * @dataProvider repeatedVariationId
     */
    public function testVariationGivenAsTheProductIsCharged(bool $repeat_id): void
    {
        [$parent, $variations] = $this->variable_product();
        $id = $variations['large']->get_id();

        $line = $this->charged_line($id, 1, $repeat_id ? ['variation_id' => $id] : [], 50.0, 5000);

        $this->assertSame($parent->get_id(), $line->get_product_id());
        $this->assertSame($id, $line->get_variation_id());
        $this->assertSame('large', $line->get_meta('size'));
    }

    public function repeatedVariationId(): array
    {
        return ['without variation_id' => [false], 'with the same variation_id' => [true]];
    }

    /**
     * @dataProvider suppliedAttributes
     */
    public function testSuppliedAttributesCompleteTheOnesOfTheVariation(array $supplied): void
    {
        [$parent, $variations] = $this->variable_product();

        $line = $this->charged_line(
            $parent->get_id(),
            1,
            ['variation_id' => $variations['large']->get_id(), 'variation' => $supplied],
            50.0,
            5000
        );

        $this->assert_line_attributes(['size' => 'large', 'color' => 'red'], $line);
    }

    public function suppliedAttributes(): array
    {
        return [
            'only the one left open' => [['color' => 'red']],
            'with the attribute_ prefix' => [['attribute_color' => 'red']],
            'contradicting the size of the variation' => [['attribute_size' => 'small', 'attribute_color' => 'red']],
            'contradicting the size in both forms' => [['size' => 'small', 'attribute_size' => 'small', 'color' => 'red']],
            'in another case' => [['Size' => 'small', 'Color' => 'red']],
            'in another case, with the prefix' => [['Attribute_Size' => 'small', 'attribute_Color' => 'red']],
        ];
    }

    /**
     * @dataProvider numericValues
     */
    public function testNumericAttributeIsRecordedLikeItsText($value, string $recorded): void
    {
        [, $variations] = $this->variable_product();
        $id = $variations['large']->get_id();
        $added = [];
        $listener = static function ($item_id, $item) use (&$added): void {
            $added[] = $item->get_meta('color');
        };
        add_action('woocommerce_new_order_item', $listener, 10, 2);

        try {
            $line = $this->charged_line($id, 1, ['variation' => ['color' => $value]], 50.0, 5000);
        } finally {
            remove_action('woocommerce_new_order_item', $listener);
        }

        $this->assert_line_attributes(['size' => 'large', 'color' => $recorded], $line);
        $this->assertSame([$recorded], $added);
    }

    public function numericValues(): array
    {
        return ['text' => ['42', '42'], 'integer' => [42, '42'], 'decimal' => [42.5, '42.5'], 'zero' => [0, '0']];
    }

    public function testNullAttributesMeanNoneWasSupplied(): void
    {
        [, $variations] = $this->variable_product();

        $line = $this->charged_line($variations['large']->get_id(), 1, ['variation' => null], 50.0, 5000);
        $this->assert_line_attributes(['size' => 'large', 'color' => ''], $line);

        $line = $this->charged_line($this->simple_product()->get_id(), 1, ['variation' => null], 20.0, 2000);
        $this->assert_line_attributes([], $line);
    }

    /**
     * @dataProvider suppliedNamesOfAttributes
     */
    public function testSuppliedAttributesAreRecordedUnderTheNameWooCommerceUses(string $attribute, string $supplied, string $recorded): void
    {
        $id = $this->variation_with([$attribute => ''])->get_id();

        $line = $this->charged_line($id, 1, ['variation' => [$supplied => 'red']], 50.0, 5000);

        $this->assert_line_attributes([$recorded => 'red'], $line);
    }

    /**
     * @dataProvider suppliedNamesOfAttributes
     */
    public function testAttributeSetOnTheVariationWinsWhateverItsName(string $attribute, string $supplied, string $recorded): void
    {
        $id = $this->variation_with([$attribute => 'blue'])->get_id();

        $line = $this->charged_line($id, 1, ['variation' => [$supplied => 'red']], 50.0, 5000);

        $this->assert_line_attributes([$recorded => 'blue'], $line);
    }

    public function suppliedNamesOfAttributes(): array
    {
        return [
            'taxonomy name' => ['pa_finish', 'pa_finish', 'pa_finish'],
            'taxonomy name, with the prefix' => ['pa_finish', 'attribute_pa_finish', 'pa_finish'],
            'accents and space, as stored' => ['Teinte préférée', 'teinte-preferee', 'teinte-preferee'],
            'accents and space, as displayed' => ['Teinte préférée', 'Teinte préférée', 'teinte-preferee'],
            'non-latin, as stored' => ['Цвет', '%d1%86%d0%b2%d0%b5%d1%82', '%d1%86%d0%b2%d0%b5%d1%82'],
            'non-latin, as displayed' => ['Цвет', 'Цвет', '%d1%86%d0%b2%d0%b5%d1%82'],
            'digits' => ['2024', '2024', '2024'],
        ];
    }

    public function testSuppliedAttributeUnknownToTheVariationKeepsItsName(): void
    {
        [, $variations] = $this->variable_product();

        $line = $this->charged_line(
            $variations['large']->get_id(),
            1,
            ['variation' => ['Gift Note' => 'Ada', 'color' => 'red']],
            50.0,
            5000
        );

        $this->assert_line_attributes(['size' => 'large', 'color' => 'red', 'Gift Note' => 'Ada'], $line);
    }

    public function testVariationOfAnotherProductIsRefused(): void
    {
        [$parent] = $this->variable_product();
        [, $other_variations] = $this->variable_product();

        $this->assert_refused(400, $parent->get_id(), $other_variations['small']->get_id());
    }

    public function testSiblingOfTheVariationGivenAsTheProductIsRefused(): void
    {
        [, $variations] = $this->variable_product();

        $this->assert_refused(400, $variations['small']->get_id(), $variations['large']->get_id());
    }

    public function testUnknownVariationIsRefused(): void
    {
        [$parent] = $this->variable_product();

        $this->assert_refused(404, $parent->get_id(), self::UNKNOWN_ID);
    }

    public function testVariationIdThatIsNotAVariationIsRefused(): void
    {
        [$parent] = $this->variable_product();

        $this->assert_refused(400, $parent->get_id(), $this->simple_product()->get_id());
        $this->assert_refused(400, $parent->get_id(), $parent->get_id());
    }

    public function testVariableProductWithoutVariationIsRefused(): void
    {
        [$parent] = $this->variable_product();

        $this->assert_refused(400, $parent->get_id(), 0);
    }

    public function testSimpleProductIsChargedAtItsPrice(): void
    {
        $product = $this->simple_product();

        $line = $this->charged_line($product->get_id(), 2, ['variation_id' => 0, 'variation' => ['engraving' => 'Ada']], 40.0, 4000);

        $this->assertSame($product->get_id(), $line->get_product_id());
        $this->assertSame(0, $line->get_variation_id());
        $this->assertSame(2, $line->get_quantity());
        $this->assertSame('Ada', $line->get_meta('engraving'));
    }

    public function testSimpleProductWithAStrayVariationIdIsRefused(): void
    {
        $product = $this->simple_product();
        [, $variations] = $this->variable_product();

        $this->assert_refused(400, $product->get_id(), $variations['large']->get_id());
        $this->assert_refused(400, $product->get_id(), $product->get_id());
        $this->assert_refused(404, $product->get_id(), self::UNKNOWN_ID);
    }

    /**
     * @dataProvider positionsOfTheInvalidLine
     */
    public function testOneInvalidLineCreatesNoOrder(int $position): void
    {
        $line = ['product_id' => $this->simple_product()->get_id(), 'qty' => 1];
        $lines = [$line, $line];
        $lines[$position]['variation_id'] = self::UNKNOWN_ID;

        $this->assert_refusal(404, $this->create_link($lines));
    }

    public function positionsOfTheInvalidLine(): array
    {
        return ['before a valid one' => [0], 'after a valid one' => [1]];
    }

    /**
     * @dataProvider invalidQuantities
     */
    public function testQuantityBelowOneIsRefused(int $qty): void
    {
        $product = $this->simple_product();
        [$parent, $variations] = $this->variable_product();

        $this->assert_refused(400, $product->get_id(), 0, $qty);
        $this->assert_refused(400, $parent->get_id(), $variations['large']->get_id(), $qty);
    }

    public function invalidQuantities(): array
    {
        return ['zero' => [0], 'negative' => [-1]];
    }

    public function testSimpleProductWithoutPriceIsRefused(): void
    {
        $product = $this->simple_product('');

        $message = $this->assert_refused(400, $product->get_id(), 0);

        $this->assertStringContainsString("'{$product->get_id()}'", $message);
    }

    /**
     * @dataProvider waysToRequestAVariation
     */
    public function testVariationWithoutPriceIsRefusedWhateverItsSiblingsCost(bool $given_as_the_product): void
    {
        [$parent, $variations] = $this->variable_product(['small' => '10', 'large' => '']);
        $this->assertSame('10', wc_get_product($parent->get_id())->get_price());
        $id = $variations['large']->get_id();

        $message = $given_as_the_product
            ? $this->assert_refused(400, $id, 0)
            : $this->assert_refused(400, $parent->get_id(), $id);

        $this->assertStringContainsString("'$id'", $message);
    }

    public function waysToRequestAVariation(): array
    {
        return ['with its parent' => [false], 'as the product' => [true]];
    }

    public function testPriceSetToZeroIsNotRefusedByTheValidation(): void
    {
        $product = $this->simple_product('0');
        [$parent, $variations] = $this->variable_product(['small' => '10', 'large' => '0']);

        $this->assertNull($this->mcp->validation_error(['products' => [
            ['product_id' => $product->get_id(), 'qty' => 1],
            ['product_id' => $parent->get_id(), 'qty' => 1, 'variation_id' => $variations['large']->get_id()],
        ]]));
    }

    public function testSimpleProductWithANegativePriceIsRefused(): void
    {
        $id = $this->simple_product('-5')->get_id();

        $this->assertSame("Product '$id' has a negative price.", $this->assert_refused(400, $id, 0));
    }

    /**
     * @dataProvider waysToRequestAVariation
     */
    public function testVariationWithANegativePriceIsRefused(bool $given_as_the_product): void
    {
        [$parent, $variations] = $this->variable_product(['small' => '10', 'large' => '-5']);
        $id = $variations['large']->get_id();

        $message = $this->assert_variation_refused($parent, $variations['large'], $given_as_the_product);

        $this->assertSame("Product '$id' has a negative price.", $message);
    }

    /**
     * @dataProvider unpublishedStatuses
     */
    public function testUnpublishedSimpleProductIsRefused(string $status): void
    {
        $product = $this->simple_product();
        $product->set_date_created(time() + DAY_IN_SECONDS);
        $this->set_status($product, $status);
        $id = $product->get_id();

        $this->assertSame("Product '$id' is not published.", $this->assert_refused(400, $id, 0));
    }

    public function unpublishedStatuses(): array
    {
        return [
            'draft' => ['draft'],
            'pending review' => ['pending'],
            'private' => ['private'],
            'in the trash' => ['trash'],
            'scheduled' => ['future'],
        ];
    }

    /**
     * @dataProvider waysToRequestAVariation
     */
    public function testDisabledVariationIsRefused(bool $given_as_the_product): void
    {
        [$parent, $variations] = $this->variable_product();
        $this->set_status($variations['large'], 'private');
        $id = $variations['large']->get_id();

        $message = $this->assert_variation_refused($parent, $variations['large'], $given_as_the_product);

        $this->assertSame("Product '$id' is not published.", $message);
    }

    /**
     * @dataProvider waysToRequestAVariation
     */
    public function testVariationOfAnUnpublishedParentIsRefused(bool $given_as_the_product): void
    {
        [$parent, $variations] = $this->variable_product();
        $this->set_status($parent, 'draft');
        $id = $variations['large']->get_id();
        $this->assertSame('publish', wc_get_product($id)->get_status());

        $message = $this->assert_variation_refused($parent, $variations['large'], $given_as_the_product);

        $this->assertSame("Product '{$parent->get_id()}', the parent of variation '$id', is not published.", $message);
    }

    public function testVariationWhoseParentCannotBeLoadedIsRefused(): void
    {
        [, $variations] = $this->variable_product();
        $id = $variations['large']->get_id();
        wp_update_post(['ID' => $id, 'post_parent' => self::UNKNOWN_ID]);
        $this->assertSame(0, wc_get_product($id)->get_parent_id());

        $this->assertStringContainsString("'$id'", $this->assert_refused(400, $id, 0));
    }

    public function testMissingPriceIsReportedBeforeTheStatusAndTheStock(): void
    {
        $product = $this->simple_product('');
        $this->set_stock_status($product, 'outofstock');
        $this->set_status($product, 'draft');
        $id = $product->get_id();

        $this->assertSame("Product '$id' has no price.", $this->assert_refused(400, $id, 0));
    }

    public function testOutOfStockSimpleProductIsRefused(): void
    {
        $product = $this->simple_product();
        $this->set_stock_status($product, 'outofstock');
        $id = $product->get_id();

        $this->assertSame("Product '$id' is out of stock.", $this->assert_refused(400, $id, 0));
    }

    /**
     * @dataProvider waysToRequestAVariation
     */
    public function testOutOfStockVariationIsRefusedWhateverItsSiblingsStock(bool $given_as_the_product): void
    {
        [$parent, $variations] = $this->variable_product();
        $this->set_stock_status($variations['large'], 'outofstock');
        $id = $variations['large']->get_id();

        $message = $this->assert_variation_refused($parent, $variations['large'], $given_as_the_product);

        $this->assertSame("Product '$id' is out of stock.", $message);
        $this->charged_line($parent->get_id(), 1, ['variation_id' => $variations['small']->get_id()], 10.0, 1000);
    }

    public function testProductOnBackorderIsCharged(): void
    {
        $product = $this->simple_product();
        $this->set_stock_status($product, 'onbackorder');

        $this->charged_line($product->get_id(), 1, [], 20.0, 2000);
    }

    public function testVariationOnBackorderIsCharged(): void
    {
        [$parent, $variations] = $this->variable_product();
        $this->set_stock_status($variations['large'], 'onbackorder');

        $this->charged_line($parent->get_id(), 1, ['variation_id' => $variations['large']->get_id()], 50.0, 5000);
    }

    public function testOrderIsDeletedWhenThePayloadCannotBeBuilt(): void
    {
        $result = $this->create_link([['product_id' => $this->simple_product()->get_id(), 'qty' => 1]]);

        $this->assertSame('Stopped before the API', $result['message']);
        $this->assertNull($result['order_id']);
        $this->assertFalse(wc_get_order($this->mcp->dto_params['order_id']));
    }

    /**
     * @dataProvider emptyCarts
     */
    public function testEmptyCartIsRefused(array $cart): void
    {
        $result = $this->create_link_for($cart);

        $this->assert_refusal(400, $result);
        $this->assertSame('The cart is empty. Please provide at least one product.', $result['message']);
    }

    public function emptyCarts(): array
    {
        return [
            'no products key' => [[]],
            'empty products list' => [['products' => []]],
            'blank products' => [['products' => ' ']],
            'comma as products' => [['products' => ',']],
        ];
    }

    private function charged_line(int $product_id, int $qty, array $options, float $total, int $amount): \WC_Order_Item_Product
    {
        $this->create_link([array_merge(['product_id' => $product_id, 'qty' => $qty], $options)]);

        $this->assertNotNull($this->mcp->dto_params);
        $order = $this->mcp->order;
        $lines = array_values($order->get_items());
        $this->assertCount(1, $lines);
        $this->assertSame($total, (float) $lines[0]->get_total());
        $this->assertSame($total, (float) $order->get_total());
        $this->assertSame($amount, (int) $this->mcp->dto_params['amount']);

        return $lines[0];
    }

    private function assert_line_attributes(array $expected, \WC_Order_Item_Product $line): void
    {
        $recorded = wp_list_pluck(array_map(static fn ($meta) => $meta->get_data(), $line->get_meta_data()), 'value', 'key');

        ksort($expected);
        ksort($recorded);
        $this->assertSame($expected, $recorded);
    }

    private function assert_refused(int $code, int $product_id, int $variation_id, int $qty = 1): string
    {
        $result = $this->create_link([['product_id' => $product_id, 'qty' => $qty, 'variation_id' => $variation_id]]);
        $this->assert_refusal($code, $result);

        return $result['message'];
    }

    private function assert_variation_refused(\WC_Product $parent, \WC_Product $variation, bool $given_as_the_product): string
    {
        return $given_as_the_product
            ? $this->assert_refused(400, $variation->get_id(), 0)
            : $this->assert_refused(400, $parent->get_id(), $variation->get_id());
    }

    private function assert_refusal(int $code, array $result): void
    {
        $this->assertFalse($result['result']);
        $this->assertSame($code, $result['code']);
        $this->assertNull($result['order_id']);
        $this->assertNull($this->mcp->dto_params);
        $this->assertSame([], $this->new_order_ids());
    }

    private function create_link(array $products): array
    {
        return $this->create_link_for(['products' => $products]);
    }

    private function create_link_for(array $cart): array
    {
        return $this->mcp->createByLink([
            'customer_id' => 0,
            'customer_address_email' => 'buyer@example.org',
            'customer_address_first_name' => 'Ada',
            'customer_address_last_name' => 'Buyer',
            'customer_address_address1' => '1 rue de Test',
            'customer_address_postcode' => '75001',
            'customer_address_city' => 'Paris',
            'customer_address_country' => 'FR',
            'customer_address_language' => 'fr',
        ], $cart);
    }

    private function order_ids(): array
    {
        return wc_get_orders(['limit' => -1, 'return' => 'ids', 'status' => array_keys(wc_get_order_statuses())]);
    }

    private function new_order_ids(): array
    {
        return array_values(array_diff($this->order_ids(), $this->order_ids_before));
    }

    private function simple_product(string $price = '20'): \WC_Product_Simple
    {
        $product = new \WC_Product_Simple();
        $product->set_name('Mug');
        $product->set_regular_price($price);

        return $this->saved($product);
    }

    /**
     * @param array $prices price of each variation, keyed by size
     *
     * @return array the parent, then its variations keyed by size; the color is left open on each variation
     */
    private function variable_product(array $prices = ['small' => '10', 'large' => '50']): array
    {
        $parent = new \WC_Product_Variable();
        $parent->set_name('T-shirt');
        $parent->set_attributes([
            $this->variation_attribute('size', ['small', 'large']),
            $this->variation_attribute('color', ['red', 'blue']),
        ]);
        $this->saved($parent);

        $variations = [];
        foreach ($prices as $size => $price) {
            $variation = new \WC_Product_Variation();
            $variation->set_parent_id($parent->get_id());
            $variation->set_attributes(['size' => $size, 'color' => '']);
            $variation->set_regular_price($price);
            $variations[$size] = $this->saved($variation);
        }
        \WC_Product_Variable::sync($parent->get_id());

        return [$parent, $variations];
    }

    /**
     * @param array $attributes value of each attribute on the variation, keyed by attribute name
     */
    private function variation_with(array $attributes): \WC_Product_Variation
    {
        $parent = new \WC_Product_Variable();
        $parent->set_name('Poster');
        $parent->set_attributes(array_map(
            fn ($name) => $this->variation_attribute((string) $name, ['red', 'blue']),
            array_keys($attributes)
        ));
        $this->saved($parent);

        $variation = new \WC_Product_Variation();
        $variation->set_parent_id($parent->get_id());
        $variation->set_attributes(array_combine(array_map('sanitize_title', array_keys($attributes)), $attributes));
        $variation->set_regular_price('50');

        return $this->saved($variation);
    }

    private function variation_attribute(string $name, array $options): \WC_Product_Attribute
    {
        $attribute = new \WC_Product_Attribute();
        $attribute->set_name($name);
        $attribute->set_options($options);
        $attribute->set_variation(true);

        return $attribute;
    }

    private function set_status(\WC_Product $product, string $status): void
    {
        $product->set_status($status);
        $product->save();
        $this->assertSame($status, wc_get_product($product->get_id())->get_status());
    }

    private function set_stock_status(\WC_Product $product, string $stock_status): void
    {
        $product->set_stock_status($stock_status);
        $product->save();
        $this->assertSame($stock_status, wc_get_product($product->get_id())->get_stock_status());
    }

    private function saved(\WC_Product $product): \WC_Product
    {
        $product->save();
        $this->products[] = $product;

        return $product;
    }
}
