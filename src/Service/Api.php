<?php

namespace Payplug\PayplugWoocommerce\Service;

use Payplug\Core\APIRoutes;
use Payplug\Core\HttpClient;
use Payplug\Exception\HttpException;
use Payplug\Exception\PayplugException;
use Payplug\Exception\UnexpectedAPIResponseException;
use Payplug\Payplug;
use Payplug\PayplugWoocommerce\Traits\ServiceGetter;

class Api
{
    use ServiceGetter;

    protected $api_payplug;

    /**
     * @description get merchant account permission
     *
     * @param $mode
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return array
     */
    public function get_account($mode = '')
    {
        if (!$this->api_payplug) {
            $this->initialize($mode);
        }
        $account = $this->do_request_with_fallback('\Payplug\Authentication::getAccount', [$this->api_payplug]);

        return [
            'result' => $account['result'],
            'response' => isset($account['response']['httpResponse']) && !empty($account['response']['httpResponse'])
                ? $account['response']['httpResponse']
                : null,
        ];
    }

    /**
     * @description get the api key for a given email and password
     *
     * @deprecated 3.4.0 Classic login ends on 31 March 2027, use the OAuth2 login (AccountGateway::register_jwt()).
     *
     * @param $email
     * @param $password
     *
     * @return array
     */
    public function get_keys_by_login($email = '', $password = '')
    {
        try {
            $response = $this->do_request('\Payplug\Authentication::getKeysByLogin', [$email, $password]);
            $http_response = isset($response['httpResponse']) && !empty($response['httpResponse'])
                ? $response['httpResponse']
                : null;

            if (is_null($http_response)) {
                return ['result' => false, 'response' => null];
            }

            return [
                'result' => true,
                'response' => $http_response,
            ];
        } catch (HttpException $e) {
            $error = $e->getErrorObject();

            return [
                'result' => false,
                'response' => null,
                'multiple_users' => isset($error['message']) && $error['message'] === 'Multiple users found.',
            ];
        } catch (\Exception $e) {
            return [
                'result' => false,
                'response' => null,
            ];
        }
    }

    /**
     * @description Initialize the api with current bearer token
     *
     * @param $mode
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return void
     */
    protected function initialize($mode = ''): void
    {
        $bearer_token = $this->get_bearer_token($mode);
        $this->api_payplug = new Payplug($bearer_token, '2019-08-06');
        HttpClient::setDefaultUserAgentProduct(
            'PayPlug-WooCommerce',
            PAYPLUG_GATEWAY_VERSION,
            sprintf('WooCommerce/%s', WC()->version)
        );
    }

    /**
     * @description get current mode configured (live|test)
     *
     * @return string
     */
    protected function get_mode()
    {
        return $this->get_configuration()->get_option('mode') ? 'live' : 'test';
    }

    /**
     * @description get current bearer token for api
     *
     * @param $mode
     *
     * @return string
     */
    public function get_bearer_token($mode = true)
    {
        $options = $this->get_configuration()->get_options();
        $api_keys = isset($options['api_key'])
            ? json_decode($options['api_key'], true)
            : [];
        $mode = is_string($mode) && !empty($mode)
            ? $mode
            : $this->get_mode();
        $bearer_token = isset($api_keys[$mode]) ? $api_keys[$mode] : '';

        $jwt = isset($options['jwt']) ? json_decode($options['jwt'], true) : [];
        $oauth_client_data = isset($options['oauth_client_data']) ? json_decode($options['oauth_client_data'], true) : [];

        if (!empty($jwt) && !empty($jwt[$mode]) && !empty($oauth_client_data) && !empty($oauth_client_data[$mode])) {
            $jwt_data = $jwt[$mode];
            $now = time();
            $expires_date = isset($jwt_data['expires_date']) ? (int) $jwt_data['expires_date'] : 0;
            if ($expires_date > 0 && ($expires_date - $now) < 30) {
                $bearer_token = $this->renew_jwt($mode) ?: $bearer_token;
            } else {
                $validate_jwt = $this->validate_jwt($oauth_client_data[$mode], $jwt[$mode]);
                if (!$validate_jwt['result'] || empty($validate_jwt['token'])) {
                    return '';
                }
                $token_validated = $validate_jwt['token'];
                $token_validated['expires_date'] -= 30;
                $jwt[$mode] = $token_validated;
                if ($validate_jwt['need_update']) {
                    $this->get_configuration()->update_option('jwt', json_encode($jwt));
                }
                $bearer_token = $jwt[$mode]['access_token'];
            }
        }

        return (string) $bearer_token;
    }

    /**
     * @description validate usage for a given jwt
     *
     * @param $oauth_client_data
     * @param $jwt
     *
     * @return array
     */
    protected function validate_jwt($oauth_client_data = [], $jwt = [])
    {
        $request = $this->do_request_with_fallback('\Payplug\Authentication::validateJWT', [$oauth_client_data, $jwt]);
        if (!$request['result']) {
            return [];
        }

        return isset($request['response']) ?
            $request['response']
            : [];
    }

    /**
     * @description Send request
     *
     * @param $callback
     * @param $params
     *
     * @return array
     */
    protected function do_request_with_fallback($callback, $params = [])
    {
        try {
            $response = [
                'result' => true,
                'response' => $this->do_request($callback, $params),
            ];
        } catch (\Exception $e) {
            $response = [
                'result' => false,
                'response' => null,
                'code' => $e->getCode(),
            ];
        }

        return $response;
    }

    /**
     * @description Send request to the api without fallback
     *
     * @param $callback
     * @param $params
     *
     * @return mixed
     */
    protected function do_request($callback, $params = [])
    {
        if (!is_array($params)) {
            $params = [$params];
        }

        return call_user_func_array($callback, $params);
    }

    /**
     * @description create client id and secret
     *
     * @param $access_token
     * @param $company_id
     * @param $mode
     *
     * @throws \Payplug\Exception\ConfigurationException
     *
     * @return array
     */
    public function create_client_id_and_secret($access_token = '', $company_id = '', $mode = 'live')
    {
        try {
            Payplug::init([
                'secretKey' => $access_token,
            ]);
        } catch (\Exception $e) {
            if (method_exists($e, 'getCode') && $e->getCode() == 401) {
                \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::payplug_logout();

                return [];
            } elseif (strpos($e->getMessage(), '401') !== false) {
                \Payplug\PayplugWoocommerce\PayplugWoocommerceHelper::payplug_logout();

                return [];
            }
            throw $e;
        }
        $request = $this->do_request_with_fallback('\Payplug\Authentication::createClientIdAndSecret', [$company_id, 'WooCommerce', $mode]);
        if (!$request['result']) {
            return [];
        }

        return isset($request['response']['httpResponse']) ?
            $request['response']['httpResponse']
            : [];
    }

    /**
     * @description generate jwt
     *
     * @param $client_id
     * @param $client_secret
     *
     * @return array
     */
    public function generate_jwt($client_id = '', $client_secret = '')
    {
        $request = $this->do_request_with_fallback('\Payplug\Authentication::generateJWT', [$client_id, $client_secret]);
        if (!$request['result']) {
            return [];
        }

        return isset($request['response']['httpResponse']) ?
            $request['response']['httpResponse']
            : [];
    }

    /**
     * Log a failed account or permissions request.
     */
    public function log_account_failure(PayplugException $e): void
    {
        $error = $this->get_error_object($e);

        // Not PayplugGateway::log(): its logging flag is only set once a gateway is built.
        wc_get_logger()->error(
            sprintf('Account request error from PayPlug API : %s', !empty($error) ? wc_print_r($error, true) : $e->getMessage()),
            ['source' => 'payplug_gateway']
        );
    }

    /**
     * Tell whether the merchant must be logged out after a failed account or permissions request.
     *
     * Only a refused key (401, or 403 with an API error body) logs the merchant out. Any other failure (API
     * unreachable, server error, reply that is not JSON) is temporary.
     * With an expired JWT the refusal may only mean that it could not be renewed, so the token endpoint decides.
     */
    public function is_logout_required(PayplugException $e, string $mode): bool
    {
        // A 403 without an API error body comes from something between the shop and the API (proxy, firewall, CDN).
        $is_refused_key = $e instanceof HttpException
            && (401 === (int) $e->getCode() || (403 === (int) $e->getCode() && !empty($this->get_error_object($e))));
        if (!$is_refused_key) {
            return false;
        }

        $options = $this->get_service('configuration')->get_options();
        $jwt = json_decode($options['jwt'] ?? '', true);
        $expires_date = (int) ($jwt[$mode]['expires_date'] ?? 0);

        // Same margin as get_bearer_token().
        $is_expired = $expires_date > 0 && ($expires_date - time()) < 30;

        return !$is_expired || '' === $this->renew_jwt($mode);
    }

    /**
     * Only HttpException has an error object, and it is null when the reply is not JSON.
     *
     * @return array|null
     */
    private function get_error_object(PayplugException $e)
    {
        return $e instanceof HttpException ? $e->getErrorObject() : null;
    }

    /**
     * Get and store a new JWT, when the current one has expired or is refused by the API.
     *
     * After an outage of the token endpoint, the same client is not tried again for a minute. A refusal is not paused,
     * so that the caller that may log the merchant out gets it too.
     *
     * @return string|null the new access token, '' when the token endpoint refuses the client or there is no OAuth2
     *                     client, null when the endpoint is unreachable, gives no usable answer or is paused
     */
    public function renew_jwt(string $mode): ?string
    {
        // Kept as the configuration of this object, so that get_bearer_token() then reads the new JWT.
        $this->configuration = $this->get_service('configuration');
        $options = $this->configuration->get_options();
        $client_data = json_decode($options['oauth_client_data'] ?? '', true)[$mode] ?? [];
        if (empty($client_data['client_id']) || empty($client_data['client_secret'])) {
            return '';
        }

        $retry_key = 'payplug_token_' . $mode . '_retry';
        $client_hash = hash('sha256', $client_data['client_id'] . ':' . $client_data['client_secret']);
        if (get_transient($retry_key) === $client_hash) {
            return null;
        }

        try {
            $new_jwt = $this->request_jwt($client_data['client_id'], $client_data['client_secret']);
            $this->configuration->update_options([
                'jwt' => json_encode([$mode => $new_jwt] + (array) json_decode($options['jwt'] ?? '', true)),
                'api_key' => json_encode([$mode => $new_jwt['access_token']] + (array) json_decode($options['api_key'] ?? '', true)),
            ]);
            $new_token = $new_jwt['access_token'];
        } catch (PayplugException $e) {
            wc_get_logger()->error(
                sprintf('PayPlug token request error (%d): %s', $e->getCode(), $e->getMessage()),
                ['source' => 'payplug_gateway']
            );

            // Without a JSON error body, the reply comes from something between the shop and the API.
            $is_refused = $e instanceof HttpException
                && in_array((int) $e->getCode(), [400, 401, 403], true)
                && !empty($this->get_error_object($e));

            $new_token = $is_refused ? '' : null;
            if (!$is_refused) {
                set_transient($retry_key, $client_hash, MINUTE_IN_SECONDS);
            }
        }

        return $new_token;
    }

    /**
     * Same request as Authentication::generateJWT(), which returns an empty array whatever the failure is.
     *
     * @throws PayplugException
     */
    private function request_jwt(string $client_id, string $client_secret): array
    {
        $response = (new HttpClient())->post(
            APIRoutes::getRoute(APIRoutes::OAUTH2_TOKEN_RESOURCE, null, [], [], false),
            ['grant_type' => 'client_credentials', 'audience' => 'https://www.payplug.com'],
            false,
            null,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Authorization: Basic ' . base64_encode($client_id . ':' . $client_secret),
            ],
            'x-www-form-urlencoded'
        );

        $jwt = $response['httpResponse'];
        if (empty($jwt['access_token']) || empty($jwt['expires_in'])) {
            throw new UnexpectedAPIResponseException('The reply holds no token.');
        }
        $jwt['expires_date'] = time() + (int) $jwt['expires_in'] - 30;

        return $jwt;
    }

    /**
     * @description initiate oauth
     *
     * @param $client_id
     * @param $oauth_callback_uri
     * @param $code_verifier
     *
     * @return void
     */
    public function initiate_oauth($client_id, $oauth_callback_uri, $code_verifier)
    {
        return $this->do_request('\Payplug\Authentication::initiateOAuth', [$client_id, $oauth_callback_uri, $code_verifier]);
    }

    /**
     * @description generate jwt one shot
     *
     * @param $authorization_code
     * @param $callback_uri
     * @param $client_id
     * @param $code_verifier
     *
     * @return array
     */
    public function generate_jwt_one_shot($authorization_code, $callback_uri, $client_id, $code_verifier)
    {
        $request = $this->do_request_with_fallback('\Payplug\Authentication::generateJWTOneShot', [
            $authorization_code,
            $callback_uri,
            $client_id,
            $code_verifier,
        ]);
        if (!$request['result']) {
            return [];
        }

        return isset($request['response']['httpResponse']) ?
            $request['response']['httpResponse']
            : [];
    }

    // todo: this method bellow should be implemented, do no removed it for now
    public function get_permissions(): void
    {
    }

    public function get_register_url(): void
    {
    }
}
