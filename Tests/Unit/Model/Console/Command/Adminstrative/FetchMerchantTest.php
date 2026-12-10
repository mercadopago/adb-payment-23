<?php

namespace Tests\Unit\Model\Console\Command\Adminstrative;

use Exception;
use Magento\Config\Model\ResourceModel\Config as ResourceConfig;
use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\State;
use Magento\Framework\HTTP\ZendClient;
use Magento\Framework\HTTP\ZendClientFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Payment\Model\Method\Logger;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MercadoPago\AdbPayment\Gateway\Config\Config as MercadoPagoConfig;
use MercadoPago\AdbPayment\Gateway\Http\LogSanitizer;
use MercadoPago\AdbPayment\Model\Console\Command\Adminstrative\FetchMerchant;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FetchMerchantTest extends TestCase
{
    /** @var FetchMerchant */
    private $fetchMerchant;

    /** @var ResourceConfig|MockObject */
    private $resourceConfig;

    /** @var ManagerInterface|MockObject */
    private $messageManager;

    /** @var TypeListInterface|MockObject */
    private $cacheTypeList;

    /** @var StoreManagerInterface|MockObject */
    private $storeManager;

    /** @var MercadoPagoConfig|MockObject */
    private $mercadopagoConfig;

    /** @var array Response body, or Exception, per endpoint suffix. */
    private $responses = [];

    /** @var array HTTP status per endpoint suffix (200 when absent). */
    private $statuses = [];

    /** @var array */
    private $saved = [];

    /** @var array */
    private $warnings = [];

    /** @var array */
    private $logged = [];

    /** @var array Values already saved for the store, read through Config::getAddtionalValue(). */
    private $stored = [];

    /** @var array Values of a given scope (default, websites), when it differs from $stored. */
    private $storedByScope = [];

    /** @var array */
    private $deleted = [];

    /**
     * Simulated core_config_data, when set: rows[scope][scope id][path] = value, read with the Magento
     * fallback (store view -> website -> default) and changed by saveConfig() and deleteConfig().
     *
     * @var array|null
     */
    private $rows = null;

    /** @var array Website id of each store view, for the fallback of $rows. */
    private $storeWebsites = [];

    /** @var callable|null Called with the store id of each request, to answer per store view. */
    private $onClientHeaders = null;

    public function setUp(): void
    {
        $this->resourceConfig = $this->createMock(ResourceConfig::class);
        $this->resourceConfig->method('saveConfig')->willReturnCallback(
            function ($path, $value, $scope, $scopeId) {
                $this->saved[] = [$path, $value, $scope, $scopeId];

                if ($this->rows !== null) {
                    $this->rows[$scope][$scopeId][$path] = $value;
                }

                return $this->resourceConfig;
            }
        );

        $this->messageManager = $this->createMock(ManagerInterface::class);
        $this->messageManager->method('addWarning')->willReturnCallback(
            function ($message) {
                $this->warnings[] = (string) $message;

                return $this->messageManager;
            }
        );

        $logger = $this->createMock(Logger::class);
        $logger->method('debug')->willReturnCallback(
            function ($data) {
                $this->logged[] = $data;
            }
        );

        $this->mercadopagoConfig = $this->createMock(MercadoPagoConfig::class);
        $this->mercadopagoConfig->method('getApiUrl')->willReturn('https://api.example');
        $this->mercadopagoConfig->method('getClientConfigs')->willReturn([]);
        $this->mercadopagoConfig->method('getClientHeaders')->willReturnCallback(
            function ($storeId = null) {
                if ($this->onClientHeaders) {
                    ($this->onClientHeaders)($storeId);
                }

                return [];
            }
        );
        $this->mercadopagoConfig->method('getEnvironmentMode')->willReturn(FetchMerchant::ENVIRONMENT_PRODUCTION);
        $this->mercadopagoConfig->method('getAddtionalValue')->willReturnCallback(
            function ($field, $scopeId = null, $scope = 'store') {
                if ($this->rows !== null) {
                    return $this->effective('payment/mercadopago_adbpayment/'.$field, $scope, $scopeId);
                }

                return $this->storedByScope[$scope][$field] ?? $this->stored[$field] ?? null;
            }
        );

        $clientFactory = $this->createMock(ZendClientFactory::class);
        $clientFactory->method('create')->willReturnCallback(
            function () {
                return $this->client();
            }
        );

        $this->cacheTypeList = $this->createMock(TypeListInterface::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        $this->fetchMerchant = new FetchMerchant(
            $this->cacheTypeList,
            $this->createMock(Pool::class),
            $logger,
            $this->createMock(State::class),
            $this->mercadopagoConfig,
            $this->resourceConfig,
            $this->storeManager,
            new Json(),
            $clientFactory,
            $this->messageManager,
            new LogSanitizer()
        );
    }

    /**
     * PSW-5146: the credentials wrapper answers are logged sanitized, keeping what the checks read.
     */
    public function testLogsTheCredentialsAnswerWithoutSecrets()
    {
        $this->responses['/plugins-credentials-wrapper/credentials'] = '{"homologated":true,"client_id":321,'
            . '"is_test":false,"access_token":"APP_USR-0000FAKE0000-000000-fake","owner_email":"seller@example.com"}';

        $this->assertTrue($this->fetchMerchant->getAccessToken(1)['success']);

        $log = json_encode($this->logged);
        $this->assertStringNotContainsString('APP_USR-0000FAKE', $log);
        $this->assertStringNotContainsString('seller@example.com', $log);
        $this->assertStringContainsString('client_id', $log);
        $this->assertStringContainsString('homologated', $log);
    }

    public function testSavesTheAccountDataOfUsersMe()
    {
        $this->responses['/users/me'] = '{"id":123,"site_id":"MLB","email":"seller@example.com",'
            . '"first_name":"Ana","last_name":"Silva"}';
        $this->cacheTypeList->expects($this->once())->method('cleanType')->with('config');

        $this->assertTrue($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertContains(['payment/mercadopago_adbpayment/site_id', 'MLB', 'default', 0], $this->saved);
        $this->assertContains(['payment/mercadopago_adbpayment/site_id', 'MLB', 'websites', 1], $this->saved);
        $this->assertContains(['payment/mercadopago_adbpayment/id_production', 123, 'websites', 1], $this->saved);
        $this->assertContains(['payment/mercadopago_adbpayment/name_production', 'Ana Silva', 'websites', 1], $this->saved);
        $this->assertSame([], $this->warnings);
        // Review #42: the /users/me body (email, name, document) is not logged.
        $log = json_encode($this->logged);
        $this->assertStringNotContainsString('seller@example.com', $log);
        $this->assertStringNotContainsString('Silva', $log);
        $this->assertContains(
            ['action' => 'fetch_merchant_users_me', 'success' => true, 'has_site_id' => true, 'has_id' => true],
            $this->logged
        );
    }

    /**
     * Review #42: a new account without name and email must not keep the previous account's data.
     */
    public function testClearsTheOptionalFieldsOfThePreviousAccountWhenTheAccountChanges()
    {
        $this->stored = ['id_production' => '111', 'email_production' => 'old@example.com', 'name_production' => 'Old'];
        $this->responses['/users/me'] = '{"id":222,"site_id":"MLA"}';
        $this->recordDeletes();

        $this->assertTrue($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertContains(['payment/mercadopago_adbpayment/id_production', 222, 'websites', 1], $this->saved);
        $this->assertContains(['payment/mercadopago_adbpayment/site_id', 'MLA', 'websites', 1], $this->saved);
        $this->assertEqualsCanonicalizing(
            [
                ['payment/mercadopago_adbpayment/email_production', 'default', 0],
                ['payment/mercadopago_adbpayment/name_production', 'default', 0],
            ],
            $this->deletedOutsideStoreViews()
        );
        $this->assertContains(['payment/mercadopago_adbpayment/email_production', '', 'websites', 1], $this->saved);
        $this->assertContains(['payment/mercadopago_adbpayment/name_production', '', 'websites', 1], $this->saved);
    }

    /**
     * Review #42: on a secondary website, the cleared fields must not fall back to the default scope,
     * which belongs to another account; the default scope is preserved.
     */
    public function testSecondaryWebsiteDoesNotInheritTheDefaultProfileWhenTheAccountChanges()
    {
        $email = 'payment/mercadopago_adbpayment/email_production';
        $name = 'payment/mercadopago_adbpayment/name_production';
        // Rows of core_config_data: default = account 111, website 2 = account 333.
        $rows = [
            'default'  => [$email => 'default@example.com', $name => 'Default'],
            'websites' => [$email => 'w2@example.com', $name => 'W2'],
        ];
        $this->stored = ['id_production' => '333', 'email_production' => 'w2@example.com', 'name_production' => 'W2'];
        $this->responses['/users/me'] = '{"id":444,"site_id":"MLA"}';
        $this->recordDeletes();

        $this->assertTrue($this->fetchMerchant->hasUserData(2, false, 2));

        foreach ($this->saved as [$path, $value, $scope]) {
            $rows[$scope][$path] = $value;
        }
        foreach ($this->deletedOutsideStoreViews() as [$path, $scope]) {
            unset($rows[$scope][$path]);
        }
        // Magento fallback (store view -> website -> default): a website row, even empty, wins.
        $effective = function ($path) use ($rows) {
            return array_key_exists($path, $rows['websites']) ? $rows['websites'][$path] : $rows['default'][$path];
        };

        $this->assertSame('', $effective($email));
        $this->assertSame('', $effective($name));
        $this->assertSame('default@example.com', $rows['default'][$email]);
        $this->assertSame('Default', $rows['default'][$name]);
        $this->assertSame([], $this->deletedOutsideStoreViews());
    }

    /**
     * Review #42: each scope is compared with its own saved id. The default scope has account A and
     * the website already has B: B without name and email must clear the default scope of A.
     */
    public function testComparesTheAccountOfEachScope()
    {
        $this->stored = ['id_production' => '222'];
        $this->storedByScope['default'] = ['id_production' => '111'];
        $this->responses['/users/me'] = '{"id":222,"site_id":"MLA"}';
        $this->recordDeletes();

        $this->assertTrue($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertEqualsCanonicalizing(
            [
                ['payment/mercadopago_adbpayment/email_production', 'default', 0],
                ['payment/mercadopago_adbpayment/name_production', 'default', 0],
            ],
            $this->deletedOutsideStoreViews()
        );
        // The website already has account 222: its own email and name are kept.
        $this->assertNotContains(['payment/mercadopago_adbpayment/email_production', '', 'websites', 1], $this->saved);
        $this->assertNotContains(['payment/mercadopago_adbpayment/name_production', '', 'websites', 1], $this->saved);
        $this->assertContains(['payment/mercadopago_adbpayment/id_production', 222, 'default', 0], $this->saved);
    }

    public function testKeepsTheOptionalFieldsOfTheSameAccount()
    {
        $this->stored = ['id_production' => '123', 'email_production' => 'seller@example.com'];
        $this->responses['/users/me'] = '{"id":123,"site_id":"MLB"}';
        $this->recordDeletes();

        $this->assertTrue($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertSame([], $this->deletedOutsideStoreViews());
    }

    public function testKeepsTheOptionalFieldsWhenUsersMeFails()
    {
        $this->stored = ['id_production' => '111', 'email_production' => 'old@example.com'];
        $this->responses['/users/me'] = new Exception('Timeout');
        $this->recordDeletes();

        $this->assertFalse($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertSame([], $this->deleted);
        $this->assertSame([], $this->saved);
    }

    public function testDoesNotSaveEmptyOptionalFields()
    {
        $this->responses['/users/me'] = '{"id":123,"site_id":"MLA","first_name":"Ana"}';

        $this->assertTrue($this->fetchMerchant->hasUserData(1, false, 2));

        $this->assertSame(
            [
                ['payment/mercadopago_adbpayment/id_production', 123, 'websites', 2],
                ['payment/mercadopago_adbpayment/site_id', 'MLA', 'websites', 2],
                ['payment/mercadopago_adbpayment/name_production', 'Ana', 'websites', 2],
            ],
            $this->saved
        );
    }

    /**
     * Issue #1: a failed /users/me call used to save nothing without telling the admin.
     */
    public function testWarnsTheAdminWhenUsersMeFails()
    {
        $this->responses['/users/me'] = new Exception('Timeout');
        $this->cacheTypeList->expects($this->never())->method('cleanType');

        $this->assertFalse($this->fetchMerchant->hasUserData(3, true, 1));

        $this->assertSame([], $this->saved);
        $this->assertSame([__(FetchMerchant::USERS_ME_UNAVAILABLE, 3)->render()], $this->warnings);
        $this->assertSame(
            ['action' => 'fetch_merchant_users_me', 'store_id' => 3, 'error' => 'Timeout'],
            end($this->logged)
        );
    }

    public function testWarnsTheAdminWhenUsersMeAnswersAnError()
    {
        $this->responses['/users/me'] = '{"message":"invalid access token","status":401}';

        $this->assertFalse($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertSame([], $this->saved);
        $this->assertCount(1, $this->warnings);
        $this->assertSame('The /users/me response is an error.', end($this->logged)['error']);
    }

    /**
     * Review #42: an array message used to be cast to string ("Array to string conversion") before the
     * warning; the log gets a fixed reason.
     */
    public function testWarnsTheAdminWhenUsersMeAnswersAStructuredError()
    {
        $this->responses['/users/me'] = '{"message":{"code":"unauthorized","detail":"x"},"status":401}';

        $this->assertFalse($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertSame([], $this->saved);
        $this->assertSame([__(FetchMerchant::USERS_ME_UNAVAILABLE, 1)->render()], $this->warnings);
        $this->assertSame('The /users/me response is an error.', end($this->logged)['error']);
    }

    public function testIgnoresNameAndEmailThatAreNotText()
    {
        $this->responses['/users/me'] = '{"id":123,"site_id":"MLB","email":["a@b.c"],"first_name":{"x":1}}';

        $this->assertTrue($this->fetchMerchant->hasUserData(1, false, 2));

        $this->assertSame(
            [
                ['payment/mercadopago_adbpayment/id_production', 123, 'websites', 2],
                ['payment/mercadopago_adbpayment/site_id', 'MLB', 'websites', 2],
            ],
            $this->saved
        );
    }

    /**
     * @dataProvider incompleteUsersMeProvider
     */
    public function testWarnsTheAdminWhenUsersMeHasNoSiteOrId($body)
    {
        $this->responses['/users/me'] = $body;

        $this->assertFalse($this->fetchMerchant->hasUserData(1, true, 1));

        $this->assertSame([], $this->saved);
        $this->assertCount(1, $this->warnings);
        $this->assertSame('The /users/me response has no valid site_id or id.', end($this->logged)['error']);
    }

    public function incompleteUsersMeProvider()
    {
        return [
            'no site_id'    => ['{"id":123,"email":"seller@example.com"}'],
            'empty site_id' => ['{"id":123,"site_id":""}'],
            'null site_id'  => ['{"id":123,"site_id":null}'],
            'no id'         => ['{"site_id":"MLB"}'],
            'not an object' => ['"MLB"'],
            // Review #42: values of another type or format are refused like a missing one.
            'false site_id'     => ['{"id":123,"site_id":false}'],
            'true site_id'      => ['{"id":123,"site_id":true}'],
            'array site_id'     => ['{"id":123,"site_id":["MLB"]}'],
            'lowercase site_id' => ['{"id":123,"site_id":"mlb"}'],
            'long site_id'      => ['{"id":123,"site_id":"MLBX"}'],
            'boolean id'        => ['{"id":true,"site_id":"MLB"}'],
            'array id'          => ['{"id":[123],"site_id":"MLB"}'],
            'zero id'           => ['{"id":0,"site_id":"MLB"}'],
            'negative id'       => ['{"id":-5,"site_id":"MLB"}'],
            'text id'           => ['{"id":"abc","site_id":"MLB"}'],
            'float id'          => ['{"id":1.5,"site_id":"MLB"}'],
        ];
    }

    public function testFetchSavesTheAccountDataWhenTheCredentialsAreValid()
    {
        $this->validCredentials(false);
        $this->responses['/users/me'] = '{"id":123,"site_id":"MLB"}';
        $this->withStores();

        $this->fetchMerchant->fetch();

        $this->assertContains(['payment/mercadopago_adbpayment/site_id', 'MLB', 'default', 0], $this->saved);
        $this->assertSame([], $this->warnings);
    }

    /**
     * Review #42: a save at store view scope passes the store and used to fetch nothing, so the
     * site_id was not saved and the admin got no warning. Now that store is fetched.
     */
    public function testFetchWarnsTheAdminWhenAStoreViewIsSavedAndUsersMeFails()
    {
        $this->validCredentials(false);
        $this->responses['/users/me'] = new Exception('Timeout');
        $this->withStores();

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('getWebsiteId')->willReturn(2);
        $this->storeManager->expects($this->once())->method('getStore')->with('2')->willReturn($store);
        $this->storeManager->expects($this->never())->method('getStores');

        $this->fetchMerchant->fetch('2');

        $this->assertSame([], $this->saved);
        $this->assertSame([__(FetchMerchant::USERS_ME_UNAVAILABLE, 2)->render()], $this->warnings);
    }

    public function testFetchSavesTheAccountDataOfTheSavedStoreView()
    {
        $this->validCredentials(false);
        $this->responses['/users/me'] = '{"id":123,"site_id":"MLB"}';
        $this->withStores();

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(2);
        $store->method('getWebsiteId')->willReturn(2);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->fetchMerchant->fetch(2);

        $this->assertContains(['payment/mercadopago_adbpayment/site_id', 'MLB', 'websites', 2], $this->saved);
        $this->assertNotContains(['payment/mercadopago_adbpayment/site_id', 'MLB', 'default', 0], $this->saved);
        $this->assertSame([], $this->warnings);
    }

    public function testFetchClearsTheCredentialsWhenTheyAreInvalid()
    {
        $this->rejectedCredentials();
        $this->withStores();
        $this->recordDeletes();

        $this->fetchMerchant->fetch();

        $this->assertSame([], $this->saved);
        $this->assertSame([FetchMerchant::INVALID_CREDENTIAL], $this->warnings);
        $this->assertEqualsCanonicalizing(
            [
                ['payment/mercadopago_adbpayment/client_id_production', 'default', 0],
                ['payment/mercadopago_adbpayment/client_secret_production', 'default', 0],
                ['payment/mercadopago_adbpayment/client_id_production', 'websites', 1],
                ['payment/mercadopago_adbpayment/client_secret_production', 'websites', 1],
            ],
            $this->deletedOutsideStoreViews()
        );
    }

    /**
     * Review #42 (P1): a failed validation request (timeout, connection error, invalid body, HTTP 5xx
     * or 429) does not mean that the credentials are invalid. Two store views of the same website read
     * the credentials of the default scope: after the failure both keep them, whether the default store
     * view or the whole configuration was saved, and the admin is told to save again.
     *
     * @dataProvider failedCredentialsLookupProvider
     */
    public function testAFailedValidationKeepsTheInheritedCredentialsOfBothStoreViews($failure, $savedStoreId)
    {
        $this->withTwoStoreViews();
        $before = $this->rows;
        $this->failLookup($failure);
        $this->recordDeletes();

        $this->fetchMerchant->fetch($savedStoreId);

        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($before['websites'], $this->rows['websites']);
        $this->assertSame([], $this->deletedOutsideStoreViews());
        $this->assertSame([], $this->saved);
        foreach ([1, 2] as $storeId) {
            foreach ($this->credentialRows('A') as $path => $value) {
                $this->assertSame($value, $this->effective($path, 'stores', $storeId));
            }
            $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount($storeId));
        }
        $expected = $savedStoreId ? [1] : [1, 2];
        $this->assertSame(
            array_map(
                function ($storeId) {
                    return __(FetchMerchant::CREDENTIALS_NOT_VALIDATED, $storeId)->render();
                },
                $expected
            ),
            $this->warnings
        );
        $this->assertContains(
            [
                'action'   => 'fetch_merchant_credentials',
                'store_id' => 1,
                'error'    => strpos($failure, 'incomplete') === 0
                    ? 'The credentials response is incomplete, so they were kept.'
                    : 'The credentials could not be validated, so they were kept.',
            ],
            $this->logged
        );
    }

    public function failedCredentialsLookupProvider()
    {
        $cases = [];
        $failures = ['timeout', 'public key timeout', 'HTTP 503', 'HTTP 429', 'not JSON', 'not an object',
            // Review #42 (klucena_meli): an HTTP 200 without the fields the checks read is inconclusive.
            'incomplete []', 'incomplete [{}]', 'incomplete {}', 'incomplete error body with HTTP 200',
            'incomplete without is_test', 'incomplete public key'];
        foreach ($failures as $failure) {
            $cases[$failure.', default store view saved'] = [$failure, '1'];
            $cases[$failure.', whole configuration saved'] = [$failure, null];
        }

        return $cases;
    }

    /**
     * Review #42 (P1): a save at the scope of a store view that inherits its credentials never deletes
     * them, even when the API refuses them: the website and the default scope belong to the other store
     * views too. The admin gets the reason.
     */
    public function testAStoreViewSaveKeepsTheInheritedCredentialsWhenTheApiRefusesThem()
    {
        $this->withTwoStoreViews();
        $before = $this->rows;
        $this->rejectedCredentials();
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame([FetchMerchant::INVALID_CREDENTIAL], $this->warnings);
        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($before['websites'], $this->rows['websites']);
        $this->assertSame([], $this->deletedOutsideStoreViews());
        foreach ($this->credentialRows('A') as $path => $value) {
            $this->assertSame($value, $this->effective($path, 'stores', 2));
        }
    }

    /**
     * Review #42 (P1): a store view that had its own account (MLC) and reads the credentials of its
     * website (MLB) again drops the account data of its former credentials, even when /users/me or the
     * validation of the credentials fails: the country of the previous account must not hide Pix.
     *
     * @dataProvider failedLookupOfTheInheritedAccountProvider
     */
    public function testAStoreViewBackToInheritanceDropsTheAccountOfItsFormerCredentials($failure)
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][1] = $this->accountRows('MLC', '222', 'b@example.com', 'Bia');
        $before = $this->rows;
        $this->failLookup($failure);
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame([], $this->rows['stores'][1]);
        $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount(1));
        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($before['websites'], $this->rows['websites']);
        $this->assertCount(1, $this->warnings);
    }

    public function failedLookupOfTheInheritedAccountProvider()
    {
        return [
            '/users/me fails'  => ['users/me timeout'],
            'validation fails' => ['timeout'],
        ];
    }

    /**
     * Review #42 (P1): new credentials of its own that the API refuses are cleared at the store view, so
     * it reads the credentials of its website again; the account data of its former credentials (MLC)
     * goes with them, and the website, the default scope and the other store view are kept.
     */
    public function testRefusedOwnCredentialsOfAStoreViewDropItsAccountData()
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][1] = $this->credentialRows('B') + $this->accountRows('MLC', '222', 'b@example.com', 'Bia');
        $before = $this->rows;
        $this->rejectedCredentials();
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame([FetchMerchant::INVALID_CREDENTIAL], $this->warnings);
        $this->assertSame([], $this->rows['stores'][1]);
        $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount(1));
        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($before['websites'], $this->rows['websites']);
        $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount(2));
    }

    /**
     * Review #42 (P1): a store view that keeps its own credentials keeps their account data (MLC) during
     * a transient failure, of /users/me or of the validation of the credentials.
     *
     * @dataProvider failedLookupOfTheInheritedAccountProvider
     */
    public function testOwnCredentialsOfAStoreViewKeepTheirAccountDataDuringAFailure($failure)
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][1] = $this->credentialRows('B') + $this->accountRows('MLC', '222', 'b@example.com', 'Bia');
        $before = $this->rows;
        $this->failLookup($failure);
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame($before, $this->rows);
        $this->assertSame([], $this->deleted);
        $this->assertSame($this->accountOf('MLC', '222', 'b@example.com', 'Bia'), $this->effectiveAccount(1));
        $this->assertCount(1, $this->warnings);
    }

    public function testHasValidationStatusTokenIsTrueUnlessTheCredentialsAreValid()
    {
        $this->validCredentials(false);
        $this->assertFalse($this->fetchMerchant->hasValidationStatusToken(1, true, 1));

        $this->rejectedCredentials();
        $this->assertTrue($this->fetchMerchant->hasValidationStatusToken(1, true, 1));

        $this->responses['/plugins-credentials-wrapper/credentials'] = new Exception('Read timed out');
        $this->assertTrue($this->fetchMerchant->hasValidationStatusToken(1, true, 1));
    }

    /**
     * Review #42 (P1): two store views of the same website with different credentials. Invalid
     * credentials saved at the scope of one store view are cleared only there: the credentials of the
     * website and of the default scope, inherited by the other store view, are kept.
     */
    public function testInvalidCredentialsOfAStoreViewDoNotClearTheCredentialsOfTheOtherStores()
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][1] = $this->credentialRows('B');
        $before = $this->rows;
        $this->rejectedCredentials();
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame([FetchMerchant::INVALID_CREDENTIAL], $this->warnings);
        $this->assertEqualsCanonicalizing(
            [
                ['payment/mercadopago_adbpayment/client_id_production', 'stores', 1],
                ['payment/mercadopago_adbpayment/client_secret_production', 'stores', 1],
            ],
            array_values(array_filter(
                $this->deleted,
                function ($delete) {
                    return strpos($delete[0], '/client_') !== false;
                }
            ))
        );
        $this->assertSame([], $this->deletedOutsideStoreViews());
        $this->assertSame([], $this->saved);
        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($before['websites'], $this->rows['websites']);
        $credentials = $this->credentialRows('A');
        foreach ($credentials as $path => $value) {
            $this->assertSame($value, $this->effective($path, 'stores', 2));
        }
    }

    /**
     * Review #42 (P1): valid credentials of another account at the scope of one store view save the
     * account data only there, without overwriting the website, the default scope or the other view.
     */
    public function testValidCredentialsOfAStoreViewSaveTheAccountOnlyInThatStoreView()
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][1] = $this->credentialRows('B');
        $before = $this->rows;
        $this->validCredentials(false);
        $this->responses['/users/me'] = '{"id":222,"site_id":"MLA","email":"b@example.com","first_name":"Bia"}';
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame([], $this->warnings);
        $this->assertSame([], $this->deleted);
        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($before['websites'], $this->rows['websites']);
        $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount(2));
        $this->assertSame($this->accountOf('MLA', '222', 'b@example.com', 'Bia'), $this->effectiveAccount(1));
    }

    /**
     * Review #42 (P1): the same when the whole configuration is saved (all store views are fetched) and
     * the store view with its own credentials is not the default one.
     */
    public function testFetchOfAllStoresKeepsTheAccountOfEachScope()
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][2] = $this->credentialRows('B');
        $before = $this->rows;
        $this->validCredentials(false);
        $users = [
            'SECRET-A' => '{"id":111,"site_id":"MLB","email":"a@example.com","first_name":"Ana"}',
            'SECRET-B' => '{"id":222,"site_id":"MLA"}',
        ];
        $this->onClientHeaders = function ($storeId) use ($users) {
            $secret = $this->effective('payment/mercadopago_adbpayment/client_secret_production', 'stores', $storeId);
            $this->responses['/users/me'] = $users[$secret];
        };
        $this->recordDeletes();

        $this->fetchMerchant->fetch();

        $this->assertSame([], $this->warnings);
        // Account A is saved again in the default scope and in the website (the id as an integer).
        $this->assertEquals($before['default'], $this->rows['default']);
        $this->assertEquals($before['websites'], $this->rows['websites']);
        $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount(1));
        $this->assertSame($this->accountOf('MLA', '222', '', ''), $this->effectiveAccount(2));
    }

    /**
     * Review #42 (P1): a default store view that reads the credentials of its website, when they differ
     * from the default scope, saves the account in the website only, not in the default scope.
     */
    public function testValidCredentialsOfAWebsiteDoNotOverwriteTheDefaultScopeOfAnotherAccount()
    {
        $this->withTwoStoreViews();
        $this->rows['websites'][1] = $this->credentialRows('B') + $this->rows['websites'][1];
        $before = $this->rows;
        $this->validCredentials(false);
        $this->responses['/users/me'] = '{"id":222,"site_id":"MLA","email":"b@example.com","first_name":"Bia"}';
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame($before['default'], $this->rows['default']);
        $this->assertSame($this->accountOf('MLA', '222', 'b@example.com', 'Bia'), $this->effectiveAccount(1));
        $this->assertSame($this->accountOf('MLA', '222', 'b@example.com', 'Bia'), $this->effectiveAccount(2));
    }

    /**
     * Review #42 (P1): a store view that no longer has its own credentials drops the account data saved
     * for them and reads the account of its website again.
     */
    public function testStoreViewThatInheritsTheCredentialsAgainReadsTheAccountOfTheWebsite()
    {
        $this->withTwoStoreViews();
        $this->rows['stores'][1] = $this->accountRows('MLA', '222', 'b@example.com', 'Bia');
        $this->validCredentials(false);
        $this->responses['/users/me'] = '{"id":111,"site_id":"MLB","email":"a@example.com","first_name":"Ana"}';
        $this->recordDeletes();

        $this->fetchMerchant->fetch('1');

        $this->assertSame([], $this->rows['stores'][1]);
        $this->assertSame($this->accountOf('MLB', '111', 'a@example.com', 'Ana'), $this->effectiveAccount(1));
    }

    public function testFetchRefusesTestCredentialsInProductionMode()
    {
        $this->validCredentials(true);
        $this->withStores();

        $this->fetchMerchant->fetch();

        $this->assertSame([FetchMerchant::INVALID_PRODUCTION_MODE], $this->warnings);
    }

    /**
     * @dataProvider invalidCredentialsProvider
     */
    public function testVerifyCredentials($token, $publicKey, $expected)
    {
        $this->assertSame($expected, $this->fetchMerchant->verifyCredentials($token, $publicKey));
    }

    public function invalidCredentialsProvider()
    {
        $valid = ['success' => true, 'response' => ['homologated' => true, 'client_id' => 1]];

        return [
            'valid'            => [$valid, $valid, null],
            'error'            => [['error' => 'x'], $valid, FetchMerchant::INVALID_CREDENTIAL],
            'no success'       => [['response' => []], $valid, FetchMerchant::INVALID_CREDENTIAL],
            'not homologated'  => [
                ['success' => true, 'response' => ['homologated' => false, 'client_id' => 1]],
                $valid,
                FetchMerchant::INVALID_CREDENTIAL,
            ],
            'other client'     => [
                $valid,
                ['success' => true, 'response' => ['homologated' => true, 'client_id' => 2]],
                FetchMerchant::INVALID_CREDENTIAL,
            ],
            // Review #42: an error body has neither homologated nor client_id (no undefined index).
            'error body'       => [
                ['success' => true, 'response' => ['message' => 'invalid access token', 'status' => 401]],
                $valid,
                FetchMerchant::INVALID_CREDENTIAL,
            ],
            'public key error body' => [
                $valid,
                ['success' => true, 'response' => ['message' => 'invalid public key', 'status' => 400]],
                FetchMerchant::INVALID_CREDENTIAL,
            ],
        ];
    }

    public function testVerifyEnvironmentModes()
    {
        $test = ['response' => ['is_test' => true]];
        $production = ['response' => ['is_test' => false]];

        $this->assertNull($this->fetchMerchant->verifyProductionMode($production, $production));
        $this->assertSame(FetchMerchant::INVALID_PRODUCTION_MODE, $this->fetchMerchant->verifyProductionMode($test, $production));
        $this->assertSame(FetchMerchant::INVALID_PRODUCTION_MODE, $this->fetchMerchant->verifyProductionMode($production, $test));
        $this->assertNull($this->fetchMerchant->verifySandBoxMode($test, $test));
        $this->assertSame(FetchMerchant::INVALID_SANDBOX_MODE, $this->fetchMerchant->verifySandBoxMode($production, $test));
        $this->assertSame(FetchMerchant::INVALID_SANDBOX_MODE, $this->fetchMerchant->verifySandBoxMode($test, $production));
    }

    /**
     * @return void
     */
    private function recordDeletes()
    {
        $this->resourceConfig->method('deleteConfig')->willReturnCallback(
            function ($path, $scope, $scopeId) {
                $this->deleted[] = [$path, $scope, $scopeId];

                if ($this->rows !== null) {
                    unset($this->rows[$scope][$scopeId][$path]);
                }

                return $this->resourceConfig;
            }
        );
    }

    /**
     * Two store views of website 1 (store 1 is the default one), with credentials and account A saved
     * in the default scope and the account data of A in the website, as saveData() writes them.
     *
     * @return void
     */
    private function withTwoStoreViews()
    {
        $this->storeWebsites = [1 => 1, 2 => 1];
        $this->rows = [
            'default'  => [0 => $this->credentialRows('A') + $this->accountRows('MLB', '111', 'a@example.com', 'Ana')],
            'websites' => [1 => $this->accountRows('MLB', '111', 'a@example.com', 'Ana')],
            'stores'   => [],
        ];

        $stores = [];
        foreach ($this->storeWebsites as $storeId => $websiteId) {
            $store = $this->createMock(Store::class);
            $store->method('getId')->willReturn($storeId);
            $store->method('getWebsiteId')->willReturn($websiteId);
            $stores[$storeId] = $store;
        }

        $default = $this->createMock(StoreInterface::class);
        $default->method('getId')->willReturn(1);

        $this->storeManager->method('getStores')->willReturn(array_values($stores));
        $this->storeManager->method('getDefaultStoreView')->willReturn($default);
        $this->storeManager->method('getStore')->willReturnCallback(
            function ($storeId) use ($stores) {
                return $stores[(int) $storeId];
            }
        );
    }

    /**
     * @param string $account
     *
     * @return array
     */
    private function credentialRows($account)
    {
        return [
            'payment/mercadopago_adbpayment/client_id_production'     => 'PUBLIC-'.$account,
            'payment/mercadopago_adbpayment/client_secret_production' => 'SECRET-'.$account,
        ];
    }

    /**
     * @return array
     */
    private function accountRows($siteId, $userId, $email, $name)
    {
        return [
            'payment/mercadopago_adbpayment/site_id'          => $siteId,
            'payment/mercadopago_adbpayment/id_production'    => $userId,
            'payment/mercadopago_adbpayment/email_production' => $email,
            'payment/mercadopago_adbpayment/name_production'  => $name,
        ];
    }

    /**
     * @return array
     */
    private function accountOf($siteId, $userId, $email, $name)
    {
        return ['site_id' => $siteId, 'id' => $userId, 'email' => $email, 'name' => $name];
    }

    /**
     * Account data a store view reads.
     *
     * @param int $storeId
     *
     * @return array
     */
    private function effectiveAccount($storeId)
    {
        $read = function ($field) use ($storeId) {
            return $this->effective('payment/mercadopago_adbpayment/'.$field, 'stores', $storeId);
        };

        return [
            'site_id' => $read('site_id'),
            'id'      => $read('id_production'),
            'email'   => $read('email_production'),
            'name'    => $read('name_production'),
        ];
    }

    /**
     * Value read from $rows with the Magento fallback: store view -> website -> default.
     *
     * @param string          $path
     * @param string          $scope
     * @param int|string|null $scopeId
     *
     * @return string|null
     */
    private function effective($path, $scope, $scopeId)
    {
        $levels = [['default', 0]];

        if ($scope === 'store' || $scope === 'stores') {
            $levels = [['stores', (int) $scopeId], ['websites', $this->storeWebsites[(int) $scopeId]], ['default', 0]];
        }

        if ($scope === 'website' || $scope === 'websites') {
            $levels = [['websites', (int) $scopeId], ['default', 0]];
        }

        foreach ($levels as [$level, $levelId]) {
            if (isset($this->rows[$level][$levelId]) && array_key_exists($path, $this->rows[$level][$levelId])) {
                // Like core_config_data, the value is read as text.
                return (string) $this->rows[$level][$levelId][$path];
            }
        }

        return null;
    }

    /**
     * Deletes outside the store view scope (the account rows of a store view that inherits its
     * credentials are always deleted, see FetchMerchant::clearStoreAccountData()).
     *
     * @return array
     */
    private function deletedOutsideStoreViews()
    {
        return array_values(array_filter(
            $this->deleted,
            function ($delete) {
                return $delete[1] !== 'stores';
            }
        ));
    }

    /**
     * @param bool $isTest
     *
     * @return void
     */
    private function validCredentials($isTest)
    {
        $credential = json_encode(['homologated' => true, 'client_id' => 10, 'is_test' => $isTest]);
        $this->responses['/plugins-credentials-wrapper/credentials'] = $credential;
        $this->responses['/plugins-credentials-wrapper/credentials?public_key='] = $credential;
    }

    /**
     * The credentials wrapper answers and refuses the credentials (an error body, as for HTTP 401).
     *
     * @return void
     */
    private function rejectedCredentials()
    {
        $body = '{"message":"invalid access token","error":"unauthorized","status":401}';
        $this->responses['/plugins-credentials-wrapper/credentials'] = $body;
        $this->responses['/plugins-credentials-wrapper/credentials?public_key='] = $body;
        $this->statuses['/plugins-credentials-wrapper/credentials'] = 401;
        $this->statuses['/plugins-credentials-wrapper/credentials?public_key='] = 401;
    }

    /**
     * A request that fails instead of being answered, so nothing is confirmed about the credentials.
     *
     * @param string $failure
     *
     * @return void
     */
    private function failLookup($failure)
    {
        $token = '/plugins-credentials-wrapper/credentials';
        $publicKey = '/plugins-credentials-wrapper/credentials?public_key=';

        switch ($failure) {
            case 'timeout':
                $this->responses[$token] = new Exception('Read timed out');
                $this->responses[$publicKey] = new Exception('Read timed out');
                break;
            case 'public key timeout':
                $this->validCredentials(false);
                $this->responses[$publicKey] = new Exception('Read timed out');
                break;
            case 'HTTP 503':
                $this->rejectedCredentials();
                $this->statuses[$token] = 503;
                break;
            case 'HTTP 429':
                $this->rejectedCredentials();
                $this->statuses[$publicKey] = 429;
                break;
            case 'not JSON':
                $this->responses[$token] = '<html>Bad gateway</html>';
                $this->responses[$publicKey] = '<html>Bad gateway</html>';
                break;
            case 'not an object':
                $this->validCredentials(false);
                $this->responses[$token] = '"unavailable"';
                break;
            case 'incomplete []':
                $this->responses[$token] = '[]';
                $this->responses[$publicKey] = '[]';
                break;
            case 'incomplete [{}]':
                $this->responses[$token] = '[{}]';
                $this->responses[$publicKey] = '[{}]';
                break;
            case 'incomplete {}':
                $this->responses[$token] = '{}';
                $this->responses[$publicKey] = '{}';
                break;
            case 'incomplete error body with HTTP 200':
                $this->responses[$token] = '{"message":"internal error"}';
                $this->responses[$publicKey] = '{"message":"internal error"}';
                break;
            case 'incomplete without is_test':
                $this->responses[$token] = '{"homologated":true,"client_id":10}';
                $this->responses[$publicKey] = '{"homologated":true,"client_id":10}';
                break;
            case 'incomplete public key':
                $this->validCredentials(false);
                $this->responses[$publicKey] = '{"homologated":true}';
                break;
            case 'users/me timeout':
                $this->validCredentials(false);
                $this->responses['/users/me'] = new Exception('Read timed out');
                break;
        }
    }

    /**
     * @return void
     */
    private function withStores()
    {
        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(1);

        $default = $this->createMock(StoreInterface::class);
        $default->method('getId')->willReturn(1);

        $this->storeManager->method('getStores')->willReturn([$store]);
        $this->storeManager->method('getDefaultStoreView')->willReturn($default);
    }

    /**
     * HTTP client whose response depends on the URI it was given.
     *
     * @return ZendClient|MockObject
     */
    private function client()
    {
        $uri = null;
        $client = $this->createMock(ZendClient::class);
        $client->method('setUri')->willReturnCallback(
            function ($value) use (&$uri, $client) {
                $uri = $value;

                return $client;
            }
        );
        $client->method('request')->willReturnCallback(
            function () use (&$uri) {
                $suffix = substr($uri, strlen('https://api.example'));
                $body = $this->responses[$suffix] ?? '{}';

                if ($body instanceof Exception) {
                    throw $body;
                }

                $response = $this->createMock(\Zend_Http_Response::class);
                $response->method('getBody')->willReturn($body);
                $response->method('getStatus')->willReturn($this->statuses[$suffix] ?? 200);

                return $response;
            }
        );

        return $client;
    }
}
