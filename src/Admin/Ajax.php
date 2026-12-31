<?php

namespace Payplug\PayplugWoocommerce\Admin;

// Exit if accessed directly
use Payplug\Authentication;
use Payplug\Exception\HttpException;
use Payplug\Exception\PayplugException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\Controller\ApplePay;
use Payplug\PayplugWoocommerce\Gateway\AmericanExpress;
use Payplug\PayplugWoocommerce\Gateway\Bancontact;
use Payplug\PayplugWoocommerce\Gateway\PayplugGateway;
use Payplug\PayplugWoocommerce\Gateway\PayplugGatewayOney3x;
use Payplug\PayplugWoocommerce\Gateway\PPRO\Bizum;
use Payplug\PayplugWoocommerce\Gateway\PPRO\Ideal;
use Payplug\PayplugWoocommerce\Gateway\PPRO\Mybank;
use Payplug\PayplugWoocommerce\Gateway\PPRO\Satispay;
use Payplug\PayplugWoocommerce\Gateway\PPRO\Scalapay;
use Payplug\PayplugWoocommerce\Gateway\PPRO\Wero;
use Payplug\PayplugWoocommerce\PayplugWoocommerceHelper;
use Payplug\PayplugWoocommerce\Service\ApmAmountsSave;
use Payplug\PayplugWoocommerce\Service\ApmEligibility;
use Payplug\PayplugWoocommerce\Service\ApmRefreshPolicy;
use Payplug\PayplugWoocommerce\Service\ApmSettings;
use Payplug\PayplugWoocommerce\Service\ScalapayTokenSync;
use Payplug\PayplugWoocommerce\Service\ScalapayWidgetSettings;
use Payplug\PayplugWoocommerce\Traits\GatewayGetter;
use Payplug\PayplugWoocommerce\Upc\ApplePay\DomainAssociationBootstrap;
use PayplugUnifiedCore\Utilities\Helpers\AmountHelper;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * PayPlug admin ajax handler.
 */
class Ajax
{
    use GatewayGetter;

    public function __construct()
    {
        add_action('rest_api_init', function (): void {
            //Path to REST route and the callback function
            register_rest_route('payplug_api', '/save/', [
                'methods' => 'POST',
                'callback' => [$this, 'save_action'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/init/', [
                'methods' => 'POST',
                'callback' => [$this, 'payplug_init'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/login/', [
                'methods' => 'POST',
                'callback' => [$this, 'login_action'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/logout/', [
                'methods' => 'POST',
                'callback' => [$this, 'payplug_logout'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/refresh_keys/', [
                'methods' => 'POST',
                'callback' => [$this, 'refresh_keys'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/check_requirements/', [
                'methods' => 'POST',
                'callback' => [$this, 'payplug_check_requirements'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/bancontact_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_bancontact_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/applepay_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_applepay_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/american_express_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_american_express_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/oney_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_oney_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/one_click_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_one_click_permission'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/satispay_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_satispay_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/mybank_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_mybank_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/ideal_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_ideal_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/integrated_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_integrated_payment'],
                'permission_callback' => [$this, 'check_permission'],
            ]);
            register_rest_route('payplug_api', '/wero_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_wero_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/bizum_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_bizum_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/scalapay_permissions/', [
                'methods' => 'POST',
                'callback' => [$this, 'api_check_scalapay_permissions'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
            register_rest_route('payplug_api', '/apple_pay_resync/', [
                'methods' => 'POST',
                'callback' => [$this, 'apple_pay_resync'],
                'permission_callback' => [$this, 'check_permission'],
                'show_in_index' => false,
            ]);
        });
    }

    public function check_permission(): bool
    {
        return current_user_can('manage_woocommerce');
    }

    /**
     * Always answers 200 with `success`, `status` and the refreshed `diagnostics`; on a failed
     * download `success` is false and `diagnostics.last_error` carries the reason.
     */
    public function apple_pay_resync(WP_REST_Request $request): \WP_REST_Response
    {
        return new \WP_REST_Response(DomainAssociationBootstrap::resync()->handle(), 200);
    }

    /**
     * @deprecated 3.4.0 Classic login ends on 31 March 2027, use the OAuth2 login: its JWT is renewed by Service\Api::get_bearer_token().
     */
    public function refresh_keys(WP_REST_Request $request): void
    {
        $data = $request->get_params();
        $email = sanitize_text_field(wp_unslash($data['payplug_email']));
        $password = base64_decode(wp_unslash($data['payplug_password']));

        if (empty($email) || empty($password)) {
            wp_send_json_error(
                [
                    'message' => __('Invalid request.', 'payplug'),
                ]
            );
        }

        if (!WC()->payment_gateways()) {
            wp_send_json_error(
                [
                    'message' => __('An error occured with PayPlug gateway. Please make sure PayPlug settings are correct.', 'payplug'),
                ]
            );
        }

        $payment_gateways = WC()->payment_gateways()->payment_gateways();
        if (empty($payment_gateways) || !isset($payment_gateways['payplug'])) {
            wp_send_json_error(
                [
                    'message' => __('An error occured with PayPlug gateway. Please make sure PayPlug settings are correct.', 'payplug'),
                ]
            );
        }

        /* @var PayplugGateway $payplug_gateway */
        $payplug_gateway = $payment_gateways['payplug'];
        $keys = $payplug_gateway->retrieve_user_api_keys($email, $password);
        if (is_wp_error($keys)) {
            wp_send_json_error(
                [
                    'message' => $keys->get_error_message(),
                ]
            );
        }

        $success = $this->update_api_keys($keys, $payplug_gateway);

        if (empty($keys['live'])) {
            wp_send_json_error(
                [
                    'message' => __('Your account does not support LIVE mode at the moment, it must be validated first. If your account has already been validated, please log out and log in again.', 'payplug'),
                    'still_inactive' => true,
                ]
            );
        }

        if (!$success) {
            wp_send_json_error(
                [
                    'message' => __('Something went wrong.', 'payplug'),
                ]
            );
        }

        // The site has just been switched to live: the cached APM limits may come from the test
        // account. A failed refresh keeps the last known limits and does not fail the request.
        $this->get_gateway('account')->refresh_payment_permissions('live');

        wp_send_json_success(
            [
                'message' => __('Your API keys has successfully been updated.', 'payplug'),
            ]
        );
    }

    public function api_check_one_click_permission(WP_REST_Request $request): void
    {
        wp_send_json_success(true);
    }

    public function api_check_bancontact_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Bancontact::ENABLE_ON_TEST_MODE);

        if (isset($account['httpResponse']['payment_methods']['bancontact']['enabled']) && $account['httpResponse']['payment_methods']['bancontact']['enabled']) {
            wp_send_json_success(true);
        }

        wp_send_json_error([
            'title' => __('payplug_enable_feature', 'payplug'),
            'msg' => __('payplug_bancontact_access_error', 'payplug'),
            'close' => __('payplug_ok', 'payplug'),
        ]);
    }

    public function api_check_applepay_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, ApplePay::ENABLE_ON_TEST_MODE);

        if ($account['httpResponse']['payment_methods']['apple_pay']['enabled']) {
            if (in_array($_SERVER['HTTP_HOST'], $account['httpResponse']['payment_methods']['apple_pay']['allowed_domain_names'])) {
                wp_send_json_success(true);
            }
        }

        wp_send_json_error([
            'title' => __('payplug_enable_feature', 'payplug'),
            'msg' => __('payplug_applepay_access_error', 'payplug'),
            'close' => __('payplug_ok', 'payplug'),
        ]);
    }

    public function api_check_american_express_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, AmericanExpress::ENABLE_ON_TEST_MODE);

        if (isset($account['httpResponse']['payment_methods']['american_express']['enabled']) && $account['httpResponse']['payment_methods']['american_express']['enabled']) {
            wp_send_json_success(true);
        }

        wp_send_json_error([
            'title' => __('payplug_enable_feature', 'payplug'),
            'msg' => __('payplug_amex_access_error', 'payplug'),
            'close' => __('payplug_ok', 'payplug'),
        ]);
    }

    public function api_check_oney_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, PayplugGatewayOney3x::ENABLE_ON_TEST_MODE);

        if (isset($account['httpResponse']['permissions']['can_use_oney']) && $account['httpResponse']['permissions']['can_use_oney']) {
            wp_send_json_success(true);
        }

        $oney = isset($account['httpResponse']['permissions']['can_use_oney']) ? $account['httpResponse']['permissions']['can_use_oney'] : false;

        if (!$oney) {
            $anchor_text = __('payplug_oney_error_link', 'payplug');
            $anchor_url = 'https://portal.payplug.com/login';
            $anchor = sprintf(' <a href="%s" target="_blank">%s</a>', $anchor_url, $anchor_text);
            $message = __('payplug_oney_error_description', 'payplug') . $anchor;
            wp_send_json_error([
                'title' => __('payplug_oney_error_title', 'payplug'),
                'msg' => $message,
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success(true);
    }

    public function api_check_satispay_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Satispay::ENABLE_ON_TEST_MODE);

        $enabled = isset($account['httpResponse']['payment_methods']['satispay']['enabled']) ? $account['httpResponse']['payment_methods']['satispay']['enabled'] : false;
        if (!$enabled) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_satispay_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success($enabled);
    }

    public function api_check_mybank_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Mybank::ENABLE_ON_TEST_MODE);

        $enabled = isset($account['httpResponse']['payment_methods']['mybank']['enabled']) ? $account['httpResponse']['payment_methods']['mybank']['enabled'] : false;
        if (!$enabled) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_mybank_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success($enabled);
    }

    public function api_check_ideal_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Ideal::ENABLE_ON_TEST_MODE);

        $enabled = isset($account['httpResponse']['payment_methods']['ideal']['enabled']) ? $account['httpResponse']['payment_methods']['ideal']['enabled'] : false;
        if (!$enabled) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_ideal_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success($enabled);
    }

    public function api_check_wero_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Wero::ENABLE_ON_TEST_MODE);

        $enabled = isset($account['httpResponse']['payment_methods']['wero']['enabled']) ? $account['httpResponse']['payment_methods']['wero']['enabled'] : false;
        if (!$enabled) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_wero_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success($enabled);
    }

    public function api_check_bizum_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Bizum::ENABLE_ON_TEST_MODE);

        $enabled = isset($account['httpResponse']['payment_methods']['bizum']['enabled']) ? $account['httpResponse']['payment_methods']['bizum']['enabled'] : false;
        if (!$enabled) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_bizum_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success($enabled);
    }

    public function api_check_scalapay_permissions(WP_REST_Request $request): void
    {
        $account = $this->generic_get_account($request, Scalapay::ENABLE_ON_TEST_MODE);

        $enabled = isset($account['httpResponse']['payment_methods']['scalapay']['enabled']) ? $account['httpResponse']['payment_methods']['scalapay']['enabled'] : false;
        if (!$enabled) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_scalapay_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success($enabled);
    }

    private function generic_get_account($request, $enable_on_test_mode)
    {
        $data = $request->get_params();

        if (isset($data['env']) && $data['env']) {
            if ($enable_on_test_mode) {
                wp_send_json_success(true);
            } else {
                $this->optionUnnavailableInTestMode();
            }
        }

        $this->accountIsNotValid();

        $live_key = PayplugWoocommerceHelper::get_live_key();

        if (empty($live_key)) {
            return false;
        }

        try {
            $account = Authentication::getAccount(new Payplug($live_key));
        } catch (PayplugException $e) {
            PayplugGateway::log('Error while saving account : ' . $e->getMessage(), 'error');

            return false;
        }

        return $account;
    }

    /**
     * Update PayPlug api keys
     *&
     *
     * @param array $keys
     * @param PayplugGateway $payplug_gateway
     *
     * @return bool
     */
    protected function update_api_keys($keys, $payplug_gateway)
    {
        if (empty($payplug_gateway->settings)) {
            $payplug_gateway->init_settings();
        }

        $payplug_gateway->settings['payplug_test_key'] = $keys['test'];
        $payplug_gateway->settings['payplug_live_key'] = $keys['live'];
        if (!empty($keys['live'])) {
            $payplug_gateway->settings['mode'] = true;
        }

        return update_option(
            $payplug_gateway->get_option_key(),
            apply_filters(
                'woocommerce_settings_api_sanitized_fields_' . $payplug_gateway->id,
                $payplug_gateway->settings
            ),
            'yes'
        );
    }

    /**
     * Response Json Error WP Format for wrong credentials
     *
     * @return void
     */
    private function login_wrong_credentials_error(): void
    {
        wp_send_json_error(['message' => __('payplug_error_wrong_credentials', 'payplug')]);
    }

    /**
     * Ajax payplug initialisation
     *
     * @return JSON
     */
    public function payplug_init()
    {
        $wp_nonce = wp_create_nonce();

        $account = $this->get_gateway('account');
        $logged = $account->is_logged();
        if ($logged) {
            $account->refresh_payment_permissions();
        }

        $wp = [
            'logged' => $logged,
            'mode' => PayplugWoocommerceHelper::check_mode() ? 0 : 1,
            'WP' => [
                '_wpnonce' => $wp_nonce,
            ],
        ];

        return wp_send_json_success([
                'settings' => $wp,
            ] + (new Vue())->init());
    }

    /**
     * @return bool|null
     */
    public function payplug_logout()
    {
        PayplugWoocommerceHelper::payplug_logout();
        $wp = [
            'logged' => $this->get_gateway('account')->is_logged(),
            'mode' => PayplugWoocommerceHelper::check_mode() ? 0 : 1,
        ];

        http_response_code(200);
        wp_send_json_success([
            'message' => __('Successfully logged out.', 'payplug'),
            'status' => (new Vue())->payplug_section_status(),
            'settings' => $wp,
            'subscribe' => (new Vue())->payplug_section_subscribe(), // When Logging out the Status Block needs to be updated
        ]);
    }

    private function accountIsNotValid(): void
    {
        $live_key = PayplugWoocommerceHelper::get_live_key();
        if (empty($live_key)) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('Your account does not support LIVE mode at the moment, it must be validated first. If your account has already been validated, please log out and log in again.', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }
    }

    private function optionUnnavailableInTestMode(): void
    {
        wp_send_json_error([
            'title' => __('payplug_enable_feature', 'payplug'),
            'msg' => __('payplug_unavailable_testmode_description', 'payplug'),
        ]);
    }

    public function payplug_check_requirements(): void
    {
        wp_send_json_success([
            'status' => (new Vue())->payplug_section_status(),
        ]);
    }

    public function api_check_integrated_payment(WP_REST_Request $request)
    {
        $account = $this->generic_get_account($request, true);

        if (!isset($account['httpResponse']['permissions']['can_use_integrated_payments'])
            || !$account['httpResponse']['permissions']['can_use_integrated_payments']) {
            wp_send_json_error([
                'title' => __('payplug_enable_feature', 'payplug'),
                'msg' => __('payplug_integrated_access_error', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        }

        wp_send_json_success(true);

        return true;
    }

    /**
     * @deprecated 3.4.0 Classic login ends on 31 March 2027, use the OAuth2 login (AccountGateway::initialize_jwt() and register_jwt()).
     */
    public function login_action(): void
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $email = sanitize_email($data['payplug_email']);
        $password = base64_decode(wp_unslash($data['payplug_password']));
        $wp_nonce = !empty($data['_wpnonce']) ? $data['_wpnonce'] : null;

        // use AccountGateway
        try {
            $account_gateway = $this->get_gateway('account');
            $register = $account_gateway->register((string) $email, (string) $password);
            if (!empty($register['multiple_users'])) {
                wp_send_json_error(['message' => __('payplug_error_multiple_users', 'payplug')]);
            }
            if (empty($register)) {
                $this->login_wrong_credentials_error();
            }

            $user = [
                'logged' => true,
                'email' => $email,
                'mode' => (bool) $register['mode'] ? 0 : 1,
            ];
            $wp = [
                'WP' => [
                    '_wpnonce' => $wp_nonce,
                ],
            ];
            $vue = (new Vue())->init();

            wp_send_json_success(['settings' => $user + $wp] + $vue);
        } catch (HttpException $e) {
            $this->login_wrong_credentials_error();
        }
    }

    protected function get_json_body(): ?array
    {
        $data = json_decode(file_get_contents('php://input'), true);

        return is_array($data) ? $data : null;
    }

    public function save_action(WP_REST_Request $request): void
    {
        if (!$this->get_gateway('account')->is_logged()) {
            http_response_code(403);
            wp_send_json_error('You are not logged in !');
        }

        $data = $this->get_json_body();
        // A body that is not a settings payload (empty, malformed, or missing the global
        // keys) must not reach the (bool) casts below: undefined keys read as false and
        // would disable every payment method.
        if (empty($data) || array_diff_key(array_flip(['payplug_enable', 'enable_debug', 'payplug_sandbox']), $data)) {
            wp_send_json_error(['msg' => 'Invalid request body.'], 400);
        }

        $payplug = new PayplugGateway();
        $options = $payplug->settings;

        // The posted mode is not stored yet: the refresh gets it explicitly, and the settings
        // are reloaded so that the posted values apply on top of the refreshed limits.
        $target_mode = (bool) $data['payplug_sandbox'] ? 'test' : 'live';
        $stored = is_array($options) ? $options : [];
        if ((ApmRefreshPolicy::needs_refresh_on_save($stored, $target_mode) || ScalapayTokenSync::create()->claim($stored))
            && $this->get_gateway('account')->refresh_payment_permissions($target_mode)) {
            $payplug->init_settings();
            $options = $payplug->settings;
        }

        // global configuration
        $options['enabled'] = (bool) $data['payplug_enable'];
        $options['debug'] = (bool) $data['enable_debug'];
        $options['mode'] = (bool) $data['payplug_sandbox'] ? false : true;

        // payment configuration
        $payment_methods = [
            'oney',
            'apple_pay',
            'payplug',
            'american_express',
            'bancontact',
            'satispay',
            'mybank',
            'ideal',
            'wero',
            'bizum',
            'scalapay',
        ];
        foreach ($payment_methods as $name) {
            if (!isset($options['payment_methods']['configuration'][$name])) {
                continue;
            }
            // Euro-only methods aren't rendered (so their `enable_*` key is absent from
            // $data) for a non-EUR shop - leave their stored value untouched rather than
            // silently disabling them.
            if (!array_key_exists('enable_' . $name, $data)) {
                continue;
            }
            $options['payment_methods']['configuration'][$name]['active'] = (bool) $data['enable_' . $name];
        }

        // standard payment
        $options['payment_methods']['configuration']['payplug']['active'] = (bool) $data['enable_standard'];
        $options['payment_methods']['configuration']['payplug']['title'] = (string) $data['standard_payment_title'];
        $options['payment_methods']['configuration']['payplug']['description'] = (string) $data['standard_payment_description'];
        $options['payment_methods']['configuration']['payplug']['embedded_mode'] = (string) $data['payplug_embeded'];
        $options['payment_methods']['configuration']['payplug']['save_card'] = (bool) $data['enable_one_click'];
        $hosted_fields_identifier = $this->resolve_hosted_fields_identifier(
            $data,
            $options['payment_methods']['configuration']['payplug']['embedded_mode'],
            $payplug->settings
        );
        $options['payment_methods']['configuration']['payplug']['hosted_fields']['identifier'] = $hosted_fields_identifier;

        // applepay payment - Euro-only, not rendered (so absent from $data) for a non-EUR
        // shop; leave the stored config untouched rather than silently wiping it.
        if (array_key_exists('enable_applepay', $data)) {
            $applepay_active = (bool) $data['enable_applepay'];
            $applepay_carriers = $data['applepay_carriers'];
            $applepay_cart = (bool) $data['enable_applepay_cart'];
            $applepay_checkout = (bool) $data['enable_applepay_checkout'];
            $applepay_product = (bool) $data['enable_applepay_product'];
            // if product or cart options are checked but no carriers selected, return error
            $applepay_active = $applepay_active && Validator::applePayPaymentGatewayOptions($applepay_active, $applepay_cart, $applepay_product, $applepay_checkout, $applepay_carriers);
            $options['payment_methods']['configuration']['apple_pay']['active'] = $applepay_active;
            $options['payment_methods']['configuration']['apple_pay']['carriers'] = json_encode($applepay_carriers);
            $options['payment_methods']['configuration']['apple_pay']['display'] = json_encode([
                'cart' => $applepay_cart,
                'checkout' => $applepay_checkout,
                'product' => $applepay_product,
            ]);
        }

        // oney payment - same Euro-only guard as apple pay above.
        if (array_key_exists('enable_oney', $data)) {
            $options['payment_methods']['configuration']['oney']['active'] = (bool) $data['enable_oney'];
            $options['payment_methods']['configuration']['oney']['cta_product'] = (bool) $data['enable_oney_product_animation'];
            $options['payment_methods']['configuration']['oney']['custom_amounts'] = json_encode([
                'min' => AmountHelper::toCents((float) $data['oney_min_amounts'], PayplugWoocommerceHelper::EURO_CURRENCY),
                'max' => AmountHelper::toCents((float) $data['oney_max_amounts'], PayplugWoocommerceHelper::EURO_CURRENCY),
            ]);
            $options['payment_methods']['configuration']['oney']['with_fees'] = 'with_fees' == (string) $data['payplug_oney'];
        }

        $options = $this->save_scalapay_widget_settings($data, $options);

        // PPRO restrictions: the keys are absent when the BO bundle does not render the blocks,
        // which must leave the stored restrictions untouched.
        $shop_countries = array_keys(WC()->countries->get_allowed_countries());
        foreach (ApmEligibility::APMS as $apm) {
            $apm_config = ApmSettings::config_for($options, $apm);
            $limits = $apm_config['limits'];
            if (null === $limits || !isset($options['payment_methods']['configuration'][$apm])) {
                continue;
            }

            $custom_amounts = Validator::apm_amounts(
                $apm,
                ApmAmountsSave::posted($data, $apm . '_min_amounts'),
                ApmAmountsSave::posted($data, $apm . '_max_amounts'),
                $limits['min'],
                $limits['max']
            );
            if (null !== $custom_amounts) {
                $options['payment_methods']['configuration'][$apm]['custom_amounts'] = empty($custom_amounts) ? '{}' : json_encode($custom_amounts);
            }

            if (array_key_exists($apm . '_countries', $data)) {
                $custom_countries = Validator::apm_countries($apm, $data[$apm . '_countries'], $apm_config['custom_countries'], $limits['countries'], $shop_countries);
                if (null !== $custom_countries) {
                    $options['payment_methods']['configuration'][$apm]['custom_countries'] = $custom_countries;
                }
            }
        }

        // Force-disable methods unavailable in test mode: submitted 'active' flags are
        // trusted as-is, so one enabled while in live mode stays active after just
        // switching to test unless we re-check it here.
        if (!$options['mode']) {
            $enable_on_test_mode = [
                'oney' => PayplugGatewayOney3x::ENABLE_ON_TEST_MODE,
                'apple_pay' => ApplePay::ENABLE_ON_TEST_MODE,
                'payplug' => PayplugGateway::ENABLE_ON_TEST_MODE,
                'american_express' => AmericanExpress::ENABLE_ON_TEST_MODE,
                'bancontact' => Bancontact::ENABLE_ON_TEST_MODE,
                'satispay' => Satispay::ENABLE_ON_TEST_MODE,
                'mybank' => Mybank::ENABLE_ON_TEST_MODE,
                'ideal' => Ideal::ENABLE_ON_TEST_MODE,
                'wero' => Wero::ENABLE_ON_TEST_MODE,
                'bizum' => Bizum::ENABLE_ON_TEST_MODE,
                'scalapay' => Scalapay::ENABLE_ON_TEST_MODE,
            ];
            foreach ($enable_on_test_mode as $name => $allowed) {
                if (!$allowed && isset($options['payment_methods']['configuration'][$name]['active'])) {
                    $options['payment_methods']['configuration'][$name]['active'] = false;
                }
            }
        }

        //
        $update = $payplug->get_service('configuration')->update_options($options);

        if ($update) {
            //delete the transient, so it refresh the permissions on the init
            $transient_key = PayplugWoocommerceHelper::get_transient_key($options);
            delete_transient($transient_key);

            http_response_code(200);
            wp_send_json_success([
                'title' => null,
                'msg' => __('payplug_save_success_message', 'payplug'),
                'close' => __('payplug_ok', 'payplug'),
            ]);
        } else {
            http_response_code(200);
            wp_send_json_error([
                'title' => null,
                'close' => __('payplug_ok', 'payplug'),
                'msg' => 'These settings are already saved !', ]);
        }
    }

    /**
     * Scalapay widget switches and amount selectors; a setting absent from $data keeps its stored value.
     *
     * @param array $data submitted settings
     * @param array $options settings being saved
     */
    public function save_scalapay_widget_settings(array $data, array $options): array
    {
        if (!isset($options['payment_methods']['configuration']['scalapay'])) {
            return $options;
        }

        $scalapay = ScalapayWidgetSettings::with_posted_switches($options['payment_methods']['configuration']['scalapay'], $data);
        $scalapay['widget_selectors'] = Validator::scalapay_amount_selectors($scalapay['widget_selectors'] ?? '{}', $data);
        $options['payment_methods']['configuration']['scalapay'] = $scalapay;

        return $options;
    }

    /**
     * Hosted Fields identifier to save. The settings page renders the identifier field from the
     * stored mode, so it is required only when that mode has OAuth2 credentials, whatever mode is
     * submitted. When the field is absent from $data (EUR shop, field not rendered, or a UI build
     * that doesn't send it) the stored value is kept and validated. Halts the request via
     * wp_send_json_error() when a required identifier is empty.
     *
     * @param array $data submitted settings
     * @param string $embedded_mode submitted embedded mode
     * @param array $stored_options settings as stored before this save
     *
     * @return string
     */
    public function resolve_hosted_fields_identifier(array $data, string $embedded_mode, array $stored_options): string
    {
        if (array_key_exists('identifier', $data)) {
            $identifier = sanitize_text_field((string) $data['identifier']);
        } else {
            $identifier = (string) ($stored_options['payment_methods']['configuration']['payplug']['hosted_fields']['identifier'] ?? '');
        }

        Validator::hostedFieldsPaymentGatewayOptions(
            $embedded_mode,
            $identifier,
            PayplugWoocommerceHelper::is_oauth2_connected((bool) ($stored_options['mode'] ?? false))
        );

        return $identifier;
    }
}
