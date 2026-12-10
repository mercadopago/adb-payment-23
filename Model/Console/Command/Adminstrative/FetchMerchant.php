<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Console\Command\Adminstrative;

use Exception;
use Magento\Config\Model\ResourceModel\Config;
use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\State;
use Magento\Framework\HTTP\ZendClient;
use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config as MercadoPagoConfig;
use MercadoPago\AdbPayment\Model\Console\Command\AbstractModel;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;

/**
 * Model for Command lines to capture Merchant details on Mercado Pago.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class FetchMerchant extends AbstractModel
{
    /**
     * Message error invalid credential.
     */
    public const INVALID_CREDENTIAL = 'Your credentials are incorrect. Please double-check in your account your credentials are correct.';

    /**
     * Message error invalid credential to sendbox mode.
     */
    public const INVALID_SANDBOX_MODE = 'Your credentials are incorrect. Production credentials have been filled in and should be used in production mode. Please check the credentials again.';

    /**
     * Message error invalid credential to production mode.
     */
    public const INVALID_PRODUCTION_MODE = 'Your credentials are incorrect. Test credentials have been filled in and should be used in sandbox mode. Please check the credentials again.';

    /**
     * Enviroment production.
     */
    public const ENVIRONMENT_PRODUCTION = 'production';

    /**
     * Enviroment sandbox.
     */
    public const ENVIRONMENT_SANDBOX = 'sandbox';

    /**
     * Optional account fields of /users/me, cleared when the account changes and they are absent.
     */
    public const OPTIONAL_ACCOUNT_FIELDS = ['email', 'name'];

    /**
     * Account fields of /users/me saved per environment (site_id is saved without the environment).
     */
    public const ACCOUNT_FIELDS = ['id', 'email', 'name'];

    /**
     * Warning when the Mercado Pago account data (/users/me) could not be read or has no site.
     */
    public const USERS_ME_UNAVAILABLE = 'We could not get the Mercado Pago account data for store id %1, so the account country was not saved and the payment methods may not be shown at checkout. Please save the configuration again.';

    /**
     * Warning when the credentials could not be validated (timeout, connection error, invalid body or
     * HTTP 5xx/429): they are kept, because the failure does not mean that they are invalid.
     */
    public const CREDENTIALS_NOT_VALIDATED = 'We could not validate the Mercado Pago credentials for store id %1 right now, so they were kept. Please save the configuration again.';

    /**
     * Result of the credentials validation: the API accepted the credentials.
     */
    public const CREDENTIALS_VALID = 'valid';

    /**
     * Result of the credentials validation: the API answered and refused the credentials.
     */
    public const CREDENTIALS_REJECTED = 'rejected';

    /**
     * Result of the credentials validation: the API could not be queried, so nothing was confirmed.
     */
    public const CREDENTIALS_UNCHECKED = 'unchecked';

    /**
     * @var TypeListInterface
     */
    protected $cacheTypeList;

    /**
     * @var Pool
     */
    protected $cacheFrontendPool;

    /**
     * @var State
     */
    protected $state;

    /**
     * @var MercadoPagoConfig
     */
    protected $mercadopagoConfig;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var ZendClientFactory
     */
    protected $httpClientFactory;

    /**
     * @var ManagerInterface
     */
    protected $messageManager;

    /**
     * @var LogSanitizer
     */
    protected $logSanitizer;

    /**
     * @param TypeListInterface     $cacheTypeList
     * @param Pool                  $cacheFrontendPool
     * @param Logger                $logger
     * @param State                 $state
     * @param MercadoPagoConfig     $mercadopagoConfig
     * @param Config                $config
     * @param StoreManagerInterface $storeManager
     * @param Json                  $json
     * @param ZendClientFactory     $httpClientFactory
     * @param ManagerInterface      $messageManager
     * @param LogSanitizer          $logSanitizer
     *
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        TypeListInterface $cacheTypeList,
        Pool $cacheFrontendPool,
        Logger $logger,
        State $state,
        MercadoPagoConfig $mercadopagoConfig,
        Config $config,
        StoreManagerInterface $storeManager,
        Json $json,
        ZendClientFactory $httpClientFactory,
        ManagerInterface $messageManager,
        LogSanitizer $logSanitizer
    ) {
        parent::__construct(
            $logger
        );
        $this->cacheTypeList = $cacheTypeList;
        $this->cacheFrontendPool = $cacheFrontendPool;
        $this->state = $state;
        $this->mercadopagoConfig = $mercadopagoConfig;
        $this->config = $config;
        $this->storeManager = $storeManager;
        $this->json = $json;
        $this->httpClientFactory = $httpClientFactory;
        $this->messageManager = $messageManager;
        $this->logSanitizer = $logSanitizer;
    }

    /**
     * Command Fetch.
     *
     * @param int|null $storeId
     *
     * @return void
     */
    public function fetch($storeId = null)
    {
        $this->writeln('Init Fetch Merchant');

        // A save at store view scope passes the store (id or code): refresh that store. Before, nothing
        // was fetched in that case, so the site_id was not saved and the admin got no warning.
        $isStoreViewSave = (bool) $storeId;
        $allStores = $isStoreViewSave ? [$this->storeManager->getStore($storeId)] : $this->storeManager->getStores();
        $defaultId = (int) $this->storeManager->getDefaultStoreView()->getId();

        foreach ($allStores as $stores) {
            $storeId = (int) $stores->getId();
            $this->storeManager->setCurrentStore($stores);
            $webSiteId = (int) $stores->getWebsiteId();
            $storeIdIsDefault = ($defaultId === $storeId) ? true : false;

            $this->writeln(
                __(
                    'Default Store Id %1 - Set Data for store id %2 Web Site Id %3',
                    $storeIdIsDefault,
                    $storeId,
                    $webSiteId
                )
            );
            $this->fetchInfo($storeIdIsDefault, $storeId, $webSiteId, $isStoreViewSave);
        }
        $this->writeln(__('Finished'));
    }

    /**
     * Create Data Merchant.
     *
     * The credentials are cleared only when the API answered and refused them. A failed validation
     * request (timeout, connection error, invalid body, HTTP 5xx or 429) keeps them and warns the admin.
     * A save at store view scope never clears the credentials the store view inherits (website, default
     * scope), which its sibling store views read too: only credentials of its own.
     *
     * The account data saved at the scope of a store view belongs to its own credentials: it is dropped
     * as soon as the store view reads the credentials of its website again (it inherits them, or its own
     * ones were refused and cleared), whatever the result of the remote calls.
     *
     * @param bool $storeIdIsDefault
     * @param int  $storeId
     * @param int  $webSiteId
     * @param bool $isStoreViewSave  Whether the configuration was saved at the scope of this store view.
     *
     * @return bool|void
     */
    public function fetchInfo(
        bool $storeIdIsDefault,
        int $storeId = 0,
        int $webSiteId = 0,
        bool $isStoreViewSave = false
    ) {
        $scopes = $this->getAccountScopes($storeIdIsDefault, $storeId, $webSiteId);
        $ownsCredentials = $scopes[0][0] === ScopeInterface::SCOPE_STORES;

        if (!$ownsCredentials) {
            $this->clearStoreAccountData($storeId);
        }

        $credentialsStatus = $this->getCredentialsStatus($storeId);

        if ($credentialsStatus === self::CREDENTIALS_UNCHECKED) {
            $this->messageManager->addWarning(__(self::CREDENTIALS_NOT_VALIDATED, $storeId));
            $this->cacheTypeList->cleanType('config');

            return false;
        }

        if ($credentialsStatus === self::CREDENTIALS_REJECTED) {
            if ($ownsCredentials || !$isStoreViewSave) {
                $this->clearData($storeIdIsDefault, $storeId, $webSiteId);
            }

            if ($ownsCredentials) {
                $this->clearStoreAccountData($storeId);
            }

            $this->cacheTypeList->cleanType('config');

            return false;
        }

        $this->hasUserData($storeId, $storeIdIsDefault, $webSiteId);
    }

    /**
     * Has Validation Status Token: whether the credentials of the store were not validated, because
     * the API refused them or because the request failed (see getCredentialsStatus()).
     *
     * @param int  $storeId
     * @param bool $storeIdIsDefault
     * @param int  $webSiteId
     *
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function hasValidationStatusToken(
        $storeId,
        $storeIdIsDefault,
        $webSiteId
    ) {
        return $this->getCredentialsStatus($storeId) !== self::CREDENTIALS_VALID;
    }

    /**
     * Validate the credentials of the store with the credentials wrapper of the API.
     *
     * Rejected only when both requests were answered and the answer refuses the credentials (HTTP 4xx, or
     * a complete answer that is not homologated, of another client or of the wrong environment); the admin
     * gets the reason. A failed request, or a 2xx answer without the fields the checks read, confirms
     * nothing: the result is CREDENTIALS_UNCHECKED, with no warning here (fetchInfo() adds its own one).
     *
     * @param int $storeId
     *
     * @return string CREDENTIALS_VALID, CREDENTIALS_REJECTED or CREDENTIALS_UNCHECKED.
     */
    public function getCredentialsStatus($storeId)
    {
        $token = $this->getAccessToken($storeId);
        $publicKey = $this->getPublicKey($storeId);

        if ($this->isFailedLookup($token) || $this->isFailedLookup($publicKey)) {
            $this->logger->debug([
                'action'   => 'fetch_merchant_credentials',
                'store_id' => $storeId,
                'error'    => 'The credentials could not be validated, so they were kept.',
            ]);

            return self::CREDENTIALS_UNCHECKED;
        }

        // An HTTP 4xx answer refuses the credentials. A 2xx answer only confirms a refusal (or a valid
        // pair) when it has the fields the checks read: a body such as [], [{}] or {} is inconclusive.
        $refusedByStatus = $this->isRefusalStatus($token) || $this->isRefusalStatus($publicKey);

        if (!$refusedByStatus
            && (!$this->hasFields($token['response'], ['homologated', 'client_id', 'is_test'])
                || !$this->hasFields($publicKey['response'], ['client_id', 'is_test']))
        ) {
            $this->logger->debug([
                'action'   => 'fetch_merchant_credentials',
                'store_id' => $storeId,
                'error'    => 'The credentials response is incomplete, so they were kept.',
            ]);

            return self::CREDENTIALS_UNCHECKED;
        }

        if ($refusedByStatus) {
            $this->messageManager->addWarning(__(self::INVALID_CREDENTIAL));

            return self::CREDENTIALS_REJECTED;
        }

        $environment = $this->mercadopagoConfig->getEnvironmentMode($storeId);

        $messageError = $this->verifyCredentials($token, $publicKey);

        if(!isset($messageError)){
            if ($environment === self::ENVIRONMENT_PRODUCTION) {
                $messageError = $this->verifyProductionMode($token, $publicKey);
            }

            if ($environment === self::ENVIRONMENT_SANDBOX) {
                $messageError = $this->verifySandBoxMode($token, $publicKey);
            }
        }

        if(isset($messageError)){
            $this->messageManager->addWarning(__($messageError));

            return self::CREDENTIALS_REJECTED;
        }

        return self::CREDENTIALS_VALID;
    }

    /**
     * Whether a credentials wrapper answer refuses the credentials by its HTTP status (4xx; 429 is a failed
     * request, see isFailedLookup()).
     *
     * @param array $result Result of getAccessToken() or getPublicKey().
     *
     * @return bool
     */
    private function isRefusalStatus(array $result)
    {
        $status = (int) ($result['status'] ?? 0);

        return $status >= 400 && $status < 500 && $status !== 429;
    }

    /**
     * Whether a credentials wrapper response has all the given fields (with any value, false included).
     *
     * @param array $response
     * @param array $fields
     *
     * @return bool
     */
    private function hasFields(array $response, array $fields)
    {
        foreach ($fields as $field) {
            if (!array_key_exists($field, $response)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a credentials wrapper request failed instead of being answered: an exception (timeout,
     * connection error, invalid JSON), a body that is not an object, or HTTP 5xx or 429.
     *
     * @param array $result Result of getAccessToken() or getPublicKey().
     *
     * @return bool
     */
    private function isFailedLookup(array $result)
    {
        if (empty($result['success']) || !isset($result['response']) || !is_array($result['response'])) {
            return true;
        }

        $status = (int) ($result['status'] ?? 0);

        return $status >= 500 || $status === 429;
    }

    public function verifyCredentials($token, $publicKey)
    {
        if (isset($token['error']) || isset($publicKey['error'])) {
            return self::INVALID_CREDENTIAL;
        }

        if (!isset($token['success']) || !isset($publicKey['success'])) {
            return self::INVALID_CREDENTIAL;
        }

        // An error body (for example HTTP 401) has neither field: refused, without an undefined index.
        if (empty($token['response']['homologated']) || !isset($token['response']['client_id'])) {
            return self::INVALID_CREDENTIAL;
        }

        if ($token['response']['client_id'] !== ($publicKey['response']['client_id'] ?? null)) {
            return self::INVALID_CREDENTIAL;
        }
    }

    public function verifyProductionMode($token, $publicKey)
    {
        if(!empty($token['response']['is_test'])) {
            return self::INVALID_PRODUCTION_MODE;
        }

        if(!empty($publicKey['response']['is_test'])) {
            return self::INVALID_PRODUCTION_MODE;
        }
    }

    public function verifySandBoxMode($token, $publicKey)
    {
        if(empty($token['response']['is_test'])) {
            return self::INVALID_SANDBOX_MODE;
        }

        if(empty($publicKey['response']['is_test'])) {
            return self::INVALID_SANDBOX_MODE;
        }
    }

    /**
     * Get Validate Public Key.
     *
     * @param int $storeId
     *
     * @return array
     */
    public function getPublicKey($storeId): array
    {
        $publicKey = $this->mercadopagoConfig->getMerchantGatewayClientId($storeId);
        $uri = $this->mercadopagoConfig->getApiUrl();
        $clientConfigs = $this->mercadopagoConfig->getClientConfigs();

        $client = $this->httpClientFactory->create();
        $client->setMethod(ZendClient::GET);
        $client->setConfig($clientConfigs);
        $client->setUri($uri.'/plugins-credentials-wrapper/credentials?public_key='.$publicKey);

        try {
            $httpResponse = $client->request();
            $result = $httpResponse->getBody();
            $response = $this->json->unserialize($result);

            $this->logger->debug($this->logSanitizer->sanitize([
                'plugins-credentials-wrapper/credential?public_key=' => $result,
            ]));

            return [
                'success'    => true,
                'response'   => $response,
                'status'     => $httpResponse->getStatus(),
            ];
        } catch (Exception $exc) {
            $this->logger->debug(['error' => $exc->getMessage()]);

            return ['success' => false, 'error' =>  $exc->getMessage()];
        }
    }

    public function getAccessToken($storeId): array
    {
        $uri = $this->mercadopagoConfig->getApiUrl();
        $clientConfigs = $this->mercadopagoConfig->getClientConfigs();
        $clientHeaders = $this->mercadopagoConfig->getClientHeaders($storeId);

        $client = $this->httpClientFactory->create();
        $client->setMethod(ZendClient::GET);
        $client->setConfig($clientConfigs);
        $client->setHeaders($clientHeaders);
        $client->setUri($uri.'/plugins-credentials-wrapper/credentials');

        try {
            $httpResponse = $client->request();
            $result = $httpResponse->getBody();
            $response = $this->json->unserialize($result);

            $this->logger->debug($this->logSanitizer->sanitize(['plugins-credentials-wrapper/credential' => $result]));

            return [
                'success'    => true,
                'response'   => $response,
                'status'     => $httpResponse->getStatus(),
            ];
        } catch (Exception $exc) {
            $this->logger->debug(['error' => $exc->getMessage()]);

            return ['success' => false, 'error' =>  $exc->getMessage()];
        }
    }

    /**
     * Has User Data.
     *
     * Saves the account data of /users/me (site_id, id, email, name). When the call fails or the
     * response has no site_id or id, nothing is saved: the admin gets a warning and the failure is
     * logged, because without site_id the payment methods are not offered at checkout.
     *
     * @param int  $storeId
     * @param bool $storeIdIsDefault
     * @param int  $webSiteId
     *
     * @return bool Whether the account data was saved.
     */
    public function hasUserData(
        $storeId,
        $storeIdIsDefault,
        $webSiteId
    ) {
        $usersMe = $this->getUsersMe($storeId);
        $response = isset($usersMe['response']) && is_array($usersMe['response']) ? $usersMe['response'] : [];
        $siteId = $response['site_id'] ?? null;
        $userId = $response['id'] ?? null;

        if (empty($usersMe['success']) || !$this->isValidSiteId($siteId) || !$this->isValidUserId($userId)) {
            $this->logger->debug([
                'action'   => 'fetch_merchant_users_me',
                'store_id' => $storeId,
                'error'    => $this->getUsersMeError($usersMe, $response),
            ]);
            $this->messageManager->addWarning(__(self::USERS_ME_UNAVAILABLE, $storeId));

            return false;
        }

        $name = trim($this->textOf($response['first_name'] ?? null).' '.$this->textOf($response['last_name'] ?? null));
        $registreData = [
            'id'      => $userId,
            'site_id' => $siteId,
            'email'   => $this->textOf($response['email'] ?? null),
            'name'    => $name,
        ];

        $registreData = array_filter($registreData, [$this, 'hasValue']);
        $scopes = $this->getAccountScopes($storeIdIsDefault, $storeId, $webSiteId);

        // A different account: do not keep the email and name of the previous one in the same profile.
        $this->clearMissingOptionalData($registreData, $scopes, $storeId);

        $this->saveData($registreData, $storeIdIsDefault, $storeId, $webSiteId);

        $this->cacheTypeList->cleanType('config');

        return true;
    }

    /**
     * Scopes where the account data of a store is saved and its invalid credentials are cleared.
     *
     * The credentials are read at store view scope, so the data goes to the scope that owns them. A
     * store view with credentials of its own (different from its website) uses only its own scope: it
     * never writes nor clears the website, the default scope or the other store views that inherit
     * them. Otherwise the website is used and, for the default store, also the default scope, but only
     * when the website reads the same credentials as the default scope, so the default scope of another
     * account is not overwritten.
     *
     * @param bool $storeIdIsDefault
     * @param int  $storeId
     * @param int  $webSiteId
     *
     * @return array List of [scope, scope id].
     */
    private function getAccountScopes($storeIdIsDefault, $storeId, $webSiteId): array
    {
        $environment = $this->mercadopagoConfig->getEnvironmentMode($storeId);
        $store = [ScopeInterface::SCOPE_STORES, (int) $storeId];
        $website = [ScopeInterface::SCOPE_WEBSITES, (int) $webSiteId];

        if (!$this->hasSameCredentials($environment, $store, $website)) {
            return [$store];
        }

        if ($storeIdIsDefault && $this->hasSameCredentials($environment, $website, ['default', 0])) {
            return [['default', 0], $website];
        }

        return [$website];
    }

    /**
     * Whether a scope reads the same environment and credentials as its parent scope.
     *
     * @param string $environment
     * @param array  $scope       [scope, scope id]
     * @param array  $parent      [scope, scope id]
     *
     * @return bool
     */
    private function hasSameCredentials($environment, array $scope, array $parent): bool
    {
        foreach (['environment', 'client_id_'.$environment, 'client_secret_'.$environment] as $field) {
            $value = $this->mercadopagoConfig->getAddtionalValue($field, $scope[1], $scope[0]);
            $parentValue = $this->mercadopagoConfig->getAddtionalValue($field, $parent[1], $parent[0]);

            if ((string) $value !== (string) $parentValue) {
                return false;
            }
        }

        return true;
    }

    /**
     * Delete the account data saved at the scope of a store view that no longer has its own credentials,
     * so it reads the data of the website again instead of the data of its former account.
     *
     * @param int $storeId
     *
     * @return void
     */
    private function clearStoreAccountData($storeId)
    {
        $environment = $this->mercadopagoConfig->getEnvironmentMode($storeId);
        $paths = ['payment/mercadopago_adbpayment/site_id'];

        foreach (self::ACCOUNT_FIELDS as $field) {
            $paths[] = sprintf('payment/mercadopago_adbpayment/%s_%s', $field, $environment);
        }

        foreach ($paths as $path) {
            $this->config->deleteConfig($path, ScopeInterface::SCOPE_STORES, (int) $storeId);
        }
    }

    /**
     * Clear the optional account fields (email, name) that the new account did not return.
     *
     * Same scopes (getAccountScopes()) and environment as saveData(), and each scope is compared with its
     * own saved id: a scope that already has this account is kept, so the default scope of account A is
     * cleared even when the website already has account B. The website and the store view get an empty
     * value, so they do not inherit the parent scope of another account; the default scope is deleted.
     *
     * @param array $registreData
     * @param array $scopes       List of [scope, scope id].
     * @param int   $storeId
     *
     * @return void
     */
    private function clearMissingOptionalData(array $registreData, array $scopes, $storeId)
    {
        $environment = $this->mercadopagoConfig->getEnvironmentMode($storeId);

        foreach ($scopes as [$scope, $scopeId]) {
            $previousId = $this->mercadopagoConfig->getAddtionalValue('id_'.$environment, $scopeId, $scope);

            if (!$this->hasValue($previousId) || (string) $previousId === (string) $registreData['id']) {
                continue;
            }

            foreach (self::OPTIONAL_ACCOUNT_FIELDS as $field) {
                if (isset($registreData[$field])) {
                    continue;
                }

                $pathConfigId = sprintf('payment/mercadopago_adbpayment/%s_%s', $field, $environment);

                if ($scope === 'default') {
                    $this->config->deleteConfig($pathConfigId, 'default', 0);
                    continue;
                }

                // An empty value, not a delete: a deleted website (or store view) value falls back to the
                // parent scope, which may belong to another account.
                $this->config->saveConfig($pathConfigId, '', $scope, $scopeId);
            }
        }
    }

    /**
     * Whether a value from /users/me can be saved: an integer or a non-empty string.
     *
     * @param mixed $value
     *
     * @return bool
     */
    public function hasValue($value)
    {
        return is_int($value) || (is_string($value) && trim($value) !== '');
    }

    /**
     * Whether the site_id of /users/me is a Mercado Pago site code (for example MLB).
     *
     * @param mixed $value
     *
     * @return bool
     */
    private function isValidSiteId($value)
    {
        return is_string($value) && preg_match('/^[A-Z]{3}$/', $value) === 1;
    }

    /**
     * Whether the id of /users/me is a positive integer (or its digits as a string).
     *
     * @param mixed $value
     *
     * @return bool
     */
    private function isValidUserId($value)
    {
        if (is_int($value)) {
            return $value > 0;
        }

        return is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1;
    }

    /**
     * The value when it is a string, otherwise an empty string (the API may answer arrays or booleans).
     *
     * @param mixed $value
     *
     * @return string
     */
    private function textOf($value)
    {
        return is_string($value) ? $value : '';
    }

    /**
     * Reason why the /users/me data cannot be saved, for the log (no account data).
     *
     * @param array $usersMe
     * @param array $response
     *
     * @return string
     */
    private function getUsersMeError(array $usersMe, array $response)
    {
        // Fixed reasons: the error body of the API (message can be an array) is never cast nor logged.
        if (isset($usersMe['error'])) {
            return is_string($usersMe['error']) ? $usersMe['error'] : 'The /users/me request failed.';
        }

        if (isset($response['message'])) {
            return 'The /users/me response is an error.';
        }

        return 'The /users/me response has no valid site_id or id.';
    }

    /**
     * Get Users Me.
     *
     * @param int $storeId
     *
     * @return array
     */
    public function getUsersMe($storeId): array
    {
        $uri = $this->mercadopagoConfig->getApiUrl();
        $clientConfigs = $this->mercadopagoConfig->getClientConfigs();
        $clientHeaders = $this->mercadopagoConfig->getClientHeaders($storeId);

        $client = $this->httpClientFactory->create();
        $client->setUri($uri.'/users/me');
        $client->setConfig($clientConfigs);
        $client->setHeaders($clientHeaders);
        $client->setMethod(ZendClient::GET);

        try {
            $result = $client->request()->getBody();
            $response = $this->json->unserialize($result);

            // The body has the account email, name and document: log only what was returned.
            $this->logger->debug([
                'action'      => 'fetch_merchant_users_me',
                'success'     => !isset($response['message']),
                'has_site_id' => is_array($response) && !empty($response['site_id']),
                'has_id'      => is_array($response) && !empty($response['id']),
            ]);

            return [
                'success'    => isset($response['message']) ? false : true,
                'response'   => $response,
            ];
        } catch (Exception $exc) {
            $this->logger->debug(['error' => $exc->getMessage()]);

            return ['success' => false, 'error' =>  $exc->getMessage()];
        }
    }

    /**
     * Save Data, in the scopes that own the credentials of the store (see getAccountScopes()).
     *
     * @param array $data
     * @param bool  $storeIdIsDefault
     * @param int   $storeId
     * @param int   $webSiteId
     *
     * @return array
     */
    public function saveData(
        array $data,
        bool $storeIdIsDefault,
        int $storeId = 0,
        int $webSiteId = 0
    ): array {
        $environment = $this->mercadopagoConfig->getEnvironmentMode($storeId);
        $scopes = $this->getAccountScopes($storeIdIsDefault, $storeId, $webSiteId);

        foreach ($data as $field => $value) {
            $pathPattern = 'payment/mercadopago_adbpayment/%s_%s';
            $pathConfigId = sprintf($pathPattern, $field, $environment);

            if ($field === 'site_id') {
                $pathPattern = 'payment/mercadopago_adbpayment/%s';
                $pathConfigId = sprintf($pathPattern, $field);
            }

            foreach ($scopes as [$scope, $scopeId]) {
                $this->config->saveConfig(
                    $pathConfigId,
                    $value,
                    $scope,
                    $scopeId
                );
            }
        }

        return ['success' => true];
    }

    /**
     * Clear Data: delete the invalid credentials in the scopes that own them (see getAccountScopes()), so
     * a store view with invalid credentials of its own never deletes the credentials other stores inherit.
     *
     * @param bool $storeIdIsDefault
     * @param int  $storeId
     * @param int  $webSiteId
     *
     * @return array
     * @SuppressWarnings(PHPMD.UnusedLocalVariable)
     */
    public function clearData(
        bool $storeIdIsDefault,
        int $storeId = 0,
        int $webSiteId = 0
    ): array {
        $environment = $this->mercadopagoConfig->getEnvironmentMode($storeId);
        $scopes = $this->getAccountScopes($storeIdIsDefault, $storeId, $webSiteId);

        $data = ['client_id' => null, 'client_secret' => null];

        foreach ($data as $field => $value) {
            $pathPattern = 'payment/mercadopago_adbpayment/%s_%s';
            $pathConfigId = sprintf($pathPattern, $field, $environment);

            try {
                foreach ($scopes as [$scope, $scopeId]) {
                    $this->config->deleteConfig(
                        $pathConfigId,
                        $scope,
                        $scopeId
                    );
                }
            } catch (Exception $exc) {
                return ['success' => false, 'error' => $exc->getMessage()];
            }
        }

        return ['success' => true];
    }
}
