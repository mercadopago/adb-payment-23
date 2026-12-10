<?php

/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\HTTP\ZendClient;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use MercadoPago\AdbPayment\Gateway\Config\Config;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;

class Notification {

    protected $config;

    protected $httpClientFactory;

    protected $json;

    protected $logger;

    protected $logSanitizer;

    public function __construct(
        Config $config,
        ZendClientFactory $httpClientFactory,
        Json $json,
        Logger $logger,
        LogSanitizer $logSanitizer
    ) {
        $this->config = $config;
        $this->httpClientFactory = $httpClientFactory;
        $this->json = $json;
        $this->logger = $logger;
        $this->logSanitizer = $logSanitizer;
    }

    public function get(string $notificationId, string $storeId)
    {
        $client = $this->httpClientFactory->create();

        $url = $this->config->getApiUrl();
        // The id comes from the notification body: encode it so it cannot change the path or add a query.
        $path = '/v1/asgard/notification/'.rawurlencode($notificationId);

        $client->setUri($url.$path);
        $client->setConfig($this->config->getClientConfigs());
        $client->setHeaders($this->config->getClientHeaders($storeId));
        $client->setMethod(ZendClient::GET);

        $responseBody = $client->request()->getBody();
        $data = $this->json->unserialize($responseBody);

        $this->logger->debug($this->logSanitizer->sanitize(
            [
                'url'      => $url.$path,
                'method'   => ZendClient::GET,
                'response' => $data,
            ]
        ));

        $status = (int) $client->request()->getStatus();

        if ($status === 404) {
            // Only this order: Mercado Pago does not know the notification id.
            throw new NotificationNotFoundException("Invalid request to asgard notification: " . $responseBody);
        }

        if ($status > 299) {
            throw new \Exception("Invalid request to asgard notification: " . $responseBody);
        }

        return $data;
    }
}
