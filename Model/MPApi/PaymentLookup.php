<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Exception;
use InvalidArgumentException;
use UnexpectedValueException;
use Magento\Framework\HTTP\ClientFactory;
use Magento\Framework\HTTP\ClientInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;

/**
 * Requests on Mercado Pago of the expired order cancellation: the lookups used to decide whether an
 * order can be canceled (the merchant orders of a preference and a payment), and the HTTP of the
 * preference expiration (put(), used by PreferenceExpiration).
 *
 * The lookups use Config::getPaymentQueryClientConfigs() (10 s for the request, 5 s to connect, no
 * redirects), not the 45 s of the checkout client. They use Magento's HTTP\Client\Curl instead of the
 * ZendClient of the other Model/MPApi classes because the 2.3 ZendClient cannot limit the connection: it
 * creates a new curl adapter on every request(), which only maps 'timeout' to CURLOPT_TIMEOUT, so a
 * CURLOPT_CONNECTTIMEOUT set before is lost. The response body is never logged (it carries payment and
 * buyer data), nor is the Authorization header.
 */
class PaymentLookup
{
    /**
     * Merchant orders search path.
     */
    public const MERCHANT_ORDERS_SEARCH_PATH = '/merchant_orders/search';

    /**
     * Payment path.
     */
    public const PAYMENT_PATH = '/v1/payments/';

    /**
     * HTTP method of the lookups.
     */
    public const METHOD_GET = 'GET';

    /**
     * HTTP method of the preference expiration.
     */
    public const METHOD_PUT = 'PUT';

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var ClientFactory
     */
    protected $httpClientFactory;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @param Config        $config
     * @param ClientFactory $httpClientFactory
     * @param Json          $json
     * @param Logger        $logger
     */
    public function __construct(
        Config $config,
        ClientFactory $httpClientFactory,
        Json $json,
        Logger $logger
    ) {
        $this->config = $config;
        $this->httpClientFactory = $httpClientFactory;
        $this->json = $json;
        $this->logger = $logger;
    }

    /**
     * Search the merchant orders of a preference.
     *
     * @param string $preferenceId
     * @param array  $headers      client headers, see Config::getPaymentQueryClientHeaders()
     *
     * @throws UnexpectedValueException when the body is not a JSON object, or elements or the payments of a
     *                                   merchant order is not a JSON list
     * @throws Exception                 when the request fails or the HTTP status is not 2xx
     *
     * @return array decoded response
     */
    public function searchMerchantOrders(string $preferenceId, array $headers): array
    {
        return $this->request(
            self::METHOD_GET,
            self::MERCHANT_ORDERS_SEARCH_PATH,
            ['preference_id' => $preferenceId],
            $headers,
            null,
            true
        );
    }

    /**
     * Read a payment.
     *
     * @param string $paymentId
     * @param array  $headers   client headers, see Config::getPaymentQueryClientHeaders()
     *
     * @throws UnexpectedValueException when the body is not a JSON object
     * @throws Exception                 when the request fails or the HTTP status is not 2xx
     *
     * @return array decoded response
     */
    public function getPayment(string $paymentId, array $headers): array
    {
        return $this->get(self::PAYMENT_PATH.rawurlencode($paymentId), [], $headers);
    }

    /**
     * PUT a JSON body to the Mercado Pago API.
     *
     * @param string     $path
     * @param string     $body          JSON body
     * @param array      $headers       client headers, with the credential chosen by the caller
     * @param array|null $clientConfigs time limits, see Config::getPaymentQueryClientConfigs(); null uses them
     *
     * @throws Exception when the request fails, the HTTP status is not 2xx or the body is not a JSON object
     *
     * @return array decoded response
     */
    public function put(string $path, string $body, array $headers, ?array $clientConfigs = null): array
    {
        return $this->request(self::METHOD_PUT, $path, [], $headers, $body, false, $clientConfigs);
    }

    /**
     * GET request to the Mercado Pago API.
     *
     * @param string $path
     * @param array  $query
     * @param array  $headers
     *
     * @throws Exception
     *
     * @return array
     */
    protected function get(string $path, array $query, array $headers): array
    {
        return $this->request(self::METHOD_GET, $path, $query, $headers);
    }

    /**
     * Request to the Mercado Pago API; a body is sent with the PUT method.
     *
     * @param string      $method METHOD_GET or METHOD_PUT
     * @param string      $path
     * @param array       $query
     * @param array       $headers
     * @param string|null $body          JSON body of a PUT
     * @param bool        $requireLists  see assertLists()
     * @param array|null  $clientConfigs time limits; null uses Config::getPaymentQueryClientConfigs()
     *
     * @throws Exception
     *
     * @return array
     */
    protected function request(
        string $method,
        string $path,
        array $query,
        array $headers,
        ?string $body = null,
        bool $requireLists = false,
        ?array $clientConfigs = null
    ): array {
        $url = $this->config->getApiUrl().$path;
        $url = empty($query) ? $url : $url.'?'.http_build_query($query);
        $status = null;
        $error = null;

        try {
            /** @var ClientInterface $client */
            $client = $this->httpClientFactory->create();
            $this->applyClientConfigs($client, $clientConfigs ?? $this->config->getPaymentQueryClientConfigs());

            if ($method === self::METHOD_PUT) {
                // The Magento client only sends GET and POST: the body goes as in a POST, under the PUT method.
                $client->setOption(CURLOPT_CUSTOMREQUEST, self::METHOD_PUT);
                $headers['Content-Type'] = 'application/json';
                $client->setHeaders($this->withoutEmptyValues($headers));
                $client->post($url, (string) $body);
            } else {
                $client->setHeaders($this->withoutEmptyValues($headers));
                $client->get($url);
            }

            $status = (int) $client->getStatus();

            if ($status < 200 || $status > 299) {
                // phpcs:ignore Magento2.Exceptions.DirectThrow
                throw new Exception('Invalid HTTP status returned by Mercado Pago: '.$status);
            }

            $responseBody = trim((string) $client->getBody());

            if ($method === self::METHOD_PUT && ($responseBody === '' || $responseBody === 'null')) {
                // A PUT that only acts (such as the preference /expire) answers 200 with a null or empty body.
                $data = [];
            } else {
                $data = $this->json->unserialize($responseBody);
            }

            if (!is_array($data)) {
                // phpcs:ignore Magento2.Exceptions.DirectThrow
                throw new UnexpectedValueException('Invalid response returned by Mercado Pago');
            }

            if ($requireLists) {
                $this->assertLists((string) $client->getBody());
            }
        } catch (InvalidArgumentException $exc) {
            $error = 'Invalid JSON was returned by Mercado Pago';
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new UnexpectedValueException($error);
        } catch (Exception $exc) {
            $error = $exc->getMessage();
            throw $exc;
        } finally {
            $this->logRequest([
                'url'    => $this->config->getApiUrl().$path,
                'method' => $method,
                'query'  => $query,
                'status' => $status,
                'error'  => $error,
            ]);
        }

        return $data;
    }

    /**
     * Log the request without its body nor the Authorization header. Never throws: a logging failure must not
     * turn a request that was sent (such as the expiration PUT) into a failure, nor hide the real error.
     *
     * @param array $data
     *
     * @return void
     */
    protected function logRequest(array $data): void
    {
        try {
            $this->logger->debug($data);
        } catch (\Throwable $exc) {
            return;
        }
    }

    /**
     * Require elements and the payments of each merchant order to be JSON lists when present.
     *
     * Decoded to arrays, {} and [] look the same; read as objects, only a list is a PHP array.
     * elements null stays accepted (the search returns it with total 0). Same check as the newer-Magento
     * module.
     *
     * @param string $body
     *
     * @throws UnexpectedValueException
     *
     * @return void
     */
    protected function assertLists(string $body): void
    {
        $data = json_decode($body);

        if (!is_object($data)) {
            return;
        }

        $elements = isset($data->elements) ? $data->elements : null;

        if ($elements !== null && !is_array($elements)) {
            // phpcs:ignore Magento2.Exceptions.DirectThrow
            throw new UnexpectedValueException('Mercado Pago returned merchant orders that are not a list');
        }

        foreach ($elements ?? [] as $merchantOrder) {
            if (is_object($merchantOrder) && property_exists($merchantOrder, 'payments')
                && !is_array($merchantOrder->payments)
            ) {
                // phpcs:ignore Magento2.Exceptions.DirectThrow
                throw new UnexpectedValueException('Mercado Pago returned payments that are not a list');
            }
        }
    }

    /**
     * Headers without a value, such as x-integrator-id when none is configured, are not sent.
     *
     * @param array $headers
     *
     * @return array
     */
    protected function withoutEmptyValues(array $headers): array
    {
        return array_filter($headers, function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * Apply the time limits, redirects and user agent to the client.
     *
     * Config::getClientConfigs() (the checkout's, without connect_timeout) is accepted too: then only the
     * request limit is set, as the ZendClient did.
     *
     * @param ClientInterface $client
     * @param array           $configs see Config::getPaymentQueryClientConfigs()
     *
     * @return void
     */
    protected function applyClientConfigs(ClientInterface $client, array $configs): void
    {
        $maxRedirects = (int) ($configs['maxredirects'] ?? 0);
        $options = [
            CURLOPT_FOLLOWLOCATION => $maxRedirects > 0,
            CURLOPT_MAXREDIRS      => $maxRedirects,
            CURLOPT_USERAGENT      => (string) ($configs['useragent'] ?? 'Magento 2'),
        ];

        if (isset($configs['connect_timeout'])) {
            $options = [CURLOPT_CONNECTTIMEOUT => (int) $configs['connect_timeout']] + $options;
        }

        $client->setTimeout((int) $configs['timeout']);
        $client->setOptions($options);
    }
}
