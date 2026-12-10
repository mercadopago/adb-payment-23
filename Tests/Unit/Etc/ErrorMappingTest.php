<?php

namespace Tests\Unit\Etc;

use DOMDocument;
use Magento\Framework\Config\Dom\UrnResolver;
use Magento\Payment\Gateway\ErrorMapper\XmlToArrayConverter;
use PHPUnit\Framework\TestCase;

/**
 * PSW-5147: etc/mercadopago_error_mapping.xml must validate against the error_mapping.xsd of Magento_Payment.
 * In developer mode Magento validates the file when it reads it, and an invalid file makes the checkout show the
 * schema error ("Invalid Document Element 'message'...") instead of the mapped message of a declined card.
 */
class ErrorMappingTest extends TestCase
{
    /**
     * Locales with a translation of the storefront messages (i18n/not_collectable.csv is not one).
     */
    private const LOCALES = ['en_US', 'es_AR', 'es_CL', 'es_CO', 'es_MX', 'es_PE', 'es_UY', 'pt_BR'];

    /**
     * Load the error mapping of the module.
     *
     * @return DOMDocument
     */
    private function loadErrorMapping(): DOMDocument
    {
        $dom = new DOMDocument();
        $this->assertTrue($dom->load(dirname(__DIR__, 3).'/etc/mercadopago_error_mapping.xml'));

        return $dom;
    }

    public function testTheErrorMappingIsValidAgainstTheSchemaOfMagentoPayment()
    {
        $dom = $this->loadErrorMapping();
        $urn = $dom->documentElement->getAttributeNS(
            'http://www.w3.org/2001/XMLSchema-instance',
            'noNamespaceSchemaLocation'
        );
        $this->assertSame('urn:magento:module:Magento_Payment:etc/error_mapping.xsd', $urn);

        // The same schema Magento uses when it reads the file: the XSD of the installed Magento_Payment.
        $schema = (new UrnResolver())->getRealPath($urn);
        $this->assertFileExists($schema);

        $useInternalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $valid = $dom->schemaValidate($schema);
        $errors = array_map(function ($error) {
            return 'line '.$error->line.': '.trim($error->message);
        }, libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($useInternalErrors);

        $this->assertTrue($valid, implode(PHP_EOL, $errors));
        $this->assertSame([], $errors);
    }

    public function testEveryMessageHasItsOwnCodeInTheMappingOfMagento()
    {
        $dom = $this->loadErrorMapping();
        $messages = $dom->getElementsByTagName('message');
        $mapping = (new XmlToArrayConverter())->convert($dom);

        $this->assertSame(25, $messages->length);
        $this->assertCount($messages->length, $mapping);
        $this->assertArrayNotHasKey('', $mapping);
        $this->assertSame('Something went wrong. Please try again.', $mapping['cc_rejected_other_reason']);
        $this->assertSame('The card details are incorrect.', $mapping['cc_rejected_bad_filled_security_code']);

        $apiError = 'It was not possible to complete the payment due to a communication error. Please try again later.';
        $this->assertSame($apiError, $mapping[$apiError]);
    }

    public function testEveryMessageIsInTheTranslationOfEachLocale()
    {
        $messages = array_unique(array_values((new XmlToArrayConverter())->convert($this->loadErrorMapping())));

        foreach (self::LOCALES as $locale) {
            $file = dirname(__DIR__, 3).'/i18n/'.$locale.'.csv';
            $this->assertFileExists($file);

            $translations = [];
            $handle = fopen($file, 'r');
            while (($row = fgetcsv($handle)) !== false) {
                if (isset($row[0], $row[1])) {
                    $translations[$row[0]] = $row[1];
                }
            }
            fclose($handle);

            foreach ($messages as $message) {
                $this->assertArrayHasKey($message, $translations, $locale);
                $this->assertNotSame('', $translations[$message], $locale.': '.$message);
            }
        }
    }
}
