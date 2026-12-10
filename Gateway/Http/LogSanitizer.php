<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Gateway\Http;

/**
 * Removes secrets and masks the buyer's personal data before a request, a response or headers go to the log.
 *
 * Every point that logs a call to Mercado Pago (Gateway/Http/Client, Model/MPApi, Model/Api, Model/Console,
 * Model/Adminhtml) passes the data through here. What stays in the log is what support needs: ids, status,
 * status_detail, amounts, dates, payment method and the last digits of the document, phone and card token.
 *
 * - Headers: Authorization and any header that carries a token, a secret, a key or a cookie are removed.
 * - Secrets in a body (access_token, client_secret, password...) are replaced with [REDACTED]; the card token
 *   keeps only its last 4 characters and security_code is fully masked.
 * - Personal data: e-mail (first letter and domain), document (last 2 digits), names (first letter),
 *   phone (last 2 digits), address (fully masked) and IP address.
 * - Any text value, including a body that is not JSON, has Bearer tokens, Mercado Pago access tokens and
 *   e-mails masked.
 */
class LogSanitizer
{
    /**
     * Mask of a value that is fully hidden.
     */
    public const MASK = '***';

    /**
     * Mask of a secret.
     */
    public const REDACTED = '[REDACTED]';

    /**
     * Keys (normalized: lower case, without "_" and "-") of secrets, fully replaced.
     */
    private const SECRET_KEYS = [
        'authorization',
        'accesstoken',
        'refreshtoken',
        'clientsecret',
        'secret',
        'password',
        'apikey',
        'cookie',
        'setcookie',
    ];

    /**
     * Keys of card verification data, fully masked.
     */
    private const SECURITY_CODE_KEYS = ['securitycode', 'cvv', 'cvc', 'esc'];

    /**
     * Keys of a card token, masked keeping the last 4 characters.
     */
    private const CARD_TOKEN_KEYS = ['token', 'cardtoken', 'cardtokenid'];

    /**
     * Keys of a full card number, masked keeping the last 4 digits.
     */
    private const CARD_NUMBER_KEYS = ['cardnumber', 'pan'];

    /**
     * Keys of a document number, masked keeping the last 2 digits.
     */
    private const DOCUMENT_KEYS = [
        'identificationnumber',
        'docnumber',
        'documentnumber',
        'document',
        'cpf',
        'cnpj',
    ];

    /**
     * Keys of an e-mail, masked keeping the first letter and the domain.
     */
    private const EMAIL_KEYS = ['email', 'payeremail', 'customeremail'];

    /**
     * Keys of a person name, masked keeping the first letter.
     */
    private const NAME_KEYS = [
        'firstname',
        'lastname',
        'surname',
        'fullname',
        'cardholdername',
        'accountholdername',
    ];

    /**
     * Keys of a phone number, masked keeping the last 2 digits.
     */
    private const PHONE_KEYS = ['phonenumber', 'telephone', 'mobile'];

    /**
     * Keys of an address or a network address, fully masked.
     */
    private const ADDRESS_KEYS = [
        'streetname',
        'streetnumber',
        'streetcomplement',
        'complement',
        'neighborhood',
        'zipcode',
        'postcode',
        'city',
        'cityname',
        'floor',
        'apartment',
        'ipaddress',
    ];

    /**
     * Containers of a person: inside them, "name" is a person name.
     */
    private const PERSON_CONTAINERS = [
        'payer',
        'cardholder',
        'customer',
        'receiveraddress',
        'address',
        'shipments',
        'billingaddress',
        'shippingaddress',
    ];

    /**
     * Parts of a header name (normalized) that carry a secret, as in Authorization or X-Access-Token.
     */
    private const SECRET_HEADER_PARTS = ['authorization', 'token', 'secret', 'apikey', 'cookie', 'password'];

    /**
     * Sanitize a value to be logged, keeping its type.
     *
     * An array or an object is sanitized key by key (an object comes back as an array). A string holding a
     * JSON object or list comes back as JSON, sanitized; any other string is scrubbed of tokens and e-mails.
     *
     * @param mixed $data
     *
     * @return mixed
     */
    public function sanitize($data)
    {
        if (is_object($data)) {
            $data = json_decode((string) json_encode($data), true);
        }

        if (is_array($data)) {
            return $this->sanitizeArray($data, []);
        }

        if (is_string($data)) {
            return $this->sanitizeString($data);
        }

        return $data;
    }

    /**
     * Headers to be logged: without Authorization nor any header that carries a token, a secret or a cookie.
     *
     * Accepts both a map (name => value) and a list of "Name: value" lines.
     *
     * @param array $headers
     *
     * @return array
     */
    public function sanitizeHeaders(array $headers): array
    {
        $sanitized = [];

        foreach ($headers as $name => $value) {
            $headerName = $name;

            if (is_int($name) && is_string($value) && strpos($value, ':') !== false) {
                $headerName = substr($value, 0, (int) strpos($value, ':'));
            }

            if ($this->isSecretHeader((string) $headerName)) {
                continue;
            }

            $sanitized[$name] = is_string($value) ? $this->scrubText($value) : $value;
        }

        return $sanitized;
    }

    /**
     * Sanitize an array, key by key.
     *
     * @param array $data
     * @param array $path normalized keys of the parents
     *
     * @return array
     */
    private function sanitizeArray(array $data, array $path): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = $this->sanitizeValue(is_int($key) ? '' : $this->normalize((string) $key), $value, $path);
        }

        return $data;
    }

    /**
     * Sanitize one value according to its key and its parents.
     *
     * @param string $key  normalized key, empty for a list item
     * @param mixed  $value
     * @param array  $path normalized keys of the parents
     *
     * @return mixed
     */
    private function sanitizeValue(string $key, $value, array $path)
    {
        if (is_object($value)) {
            $value = json_decode((string) json_encode($value), true);
        }

        if (is_array($value)) {
            if ($this->isSecretKey($key)) {
                return self::REDACTED;
            }

            return $this->sanitizeArray($value, $key === '' ? $path : array_merge($path, [$key]));
        }

        if ($value === null || $value === '' || is_bool($value)) {
            return $value;
        }

        $parent = $path ? end($path) : '';
        $masked = $this->maskByKey($key, $parent, $path, (string) $value);

        if ($masked !== null) {
            return $masked;
        }

        return is_string($value) ? $this->sanitizeString($value) : $value;
    }

    /**
     * The masked value when the key is sensitive, otherwise null.
     *
     * @param string $key
     * @param string $parent normalized key of the parent
     * @param array  $path   normalized keys of the parents
     * @param string $value
     *
     * @return string|null
     */
    private function maskByKey(string $key, string $parent, array $path, string $value): ?string
    {
        if ($this->isSecretKey($key)) {
            return self::REDACTED;
        }

        if (in_array($key, self::SECURITY_CODE_KEYS, true)) {
            return self::MASK;
        }

        if (in_array($key, self::CARD_TOKEN_KEYS, true)) {
            return $this->keepLast($value, 4);
        }

        if (in_array($key, self::CARD_NUMBER_KEYS, true)) {
            return $this->keepLast($value, 4);
        }

        if (in_array($key, self::DOCUMENT_KEYS, true) || ($key === 'number' && $parent === 'identification')) {
            return $this->keepLast($value, 2);
        }

        if (in_array($key, self::PHONE_KEYS, true) || ($key === 'number' && $parent === 'phone')) {
            return $this->keepLast($value, 2);
        }

        if (in_array($key, self::EMAIL_KEYS, true)) {
            return $this->maskEmail($value);
        }

        if (in_array($key, self::NAME_KEYS, true)
            || ($key === 'name' && array_intersect($path, self::PERSON_CONTAINERS))
        ) {
            return $this->maskName($value);
        }

        if (in_array($key, self::ADDRESS_KEYS, true)) {
            return self::MASK;
        }

        return null;
    }

    /**
     * A string to be logged: a JSON object or list is sanitized and encoded again, any other text is scrubbed.
     *
     * @param string $value
     *
     * @return string
     */
    private function sanitizeString(string $value): string
    {
        $trimmed = ltrim($value);

        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return (string) json_encode(
                    $this->sanitizeArray($decoded, []),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
            }
        }

        return $this->scrubText($value);
    }

    /**
     * Mask tokens and e-mails found in a free text (an error message or a body that is not JSON).
     *
     * @param string $value
     *
     * @return string
     */
    private function scrubText(string $value): string
    {
        $value = (string) preg_replace('/\bBearer\s+[^\s"\'\\\\,;]+/i', 'Bearer '.self::REDACTED, $value);
        $value = (string) preg_replace('/\b(APP_USR|TEST)-[A-Za-z0-9_-]{8,}/', '$1-'.self::REDACTED, $value);

        return (string) preg_replace_callback(
            '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
            function (array $match) {
                return $this->maskEmail($match[0]);
            },
            $value
        );
    }

    /**
     * Whether a body key (normalized) holds a secret: a listed secret, or any token, secret or password
     * other than the card token. A key such as authorization_code (the card authorization) is kept.
     *
     * @param string $key
     *
     * @return bool
     */
    private function isSecretKey(string $key): bool
    {
        if (in_array($key, self::SECRET_KEYS, true)) {
            return true;
        }

        if (in_array($key, self::CARD_TOKEN_KEYS, true)) {
            return false;
        }

        return strpos($key, 'token') !== false
            || strpos($key, 'secret') !== false
            || strpos($key, 'password') !== false;
    }

    /**
     * Whether a header name carries a secret.
     *
     * @param string $name
     *
     * @return bool
     */
    private function isSecretHeader(string $name): bool
    {
        $normalized = $this->normalize($name);

        foreach (self::SECRET_HEADER_PARTS as $part) {
            if (strpos($normalized, $part) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mask a value keeping its last characters.
     *
     * @param string $value
     * @param int    $last
     *
     * @return string
     */
    private function keepLast(string $value, int $last): string
    {
        if (strlen($value) <= $last * 2) {
            return self::MASK;
        }

        return self::MASK.substr($value, -$last);
    }

    /**
     * Mask an e-mail keeping the first letter and the domain.
     *
     * @param string $value
     *
     * @return string
     */
    private function maskEmail(string $value): string
    {
        $at = strrpos($value, '@');

        if ($at === false || $at === 0) {
            return self::MASK;
        }

        return substr($value, 0, 1).self::MASK.substr($value, $at);
    }

    /**
     * Mask a name keeping the first letter.
     *
     * @param string $value
     *
     * @return string
     */
    private function maskName(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return $value;
        }

        return mb_substr($trimmed, 0, 1).self::MASK;
    }

    /**
     * Normalize a key: lower case, without "_", "-" and spaces.
     *
     * @param string $key
     *
     * @return string
     */
    private function normalize(string $key): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
    }
}
