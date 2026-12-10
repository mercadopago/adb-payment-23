<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\Notification;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * The posted notification payload is invalid (not a JSON object, or no usable notification_id).
 *
 * Only the input validation of the notification controllers throws it, and only it is answered with
 * HTTP 400 and its message. Any other exception, including a Magento InputException raised while the
 * notification is processed, is answered with a generic HTTP 500. It does not extend InputException
 * on purpose, so code that catches InputException never takes it for an internal failure or the
 * other way around.
 */
class InvalidNotificationException extends LocalizedException
{
    /**
     * Log reason: the body is not a JSON object.
     */
    public const REASON_INVALID_PAYLOAD = 'invalid_payload';

    /**
     * Log reason: the body has no notification_id (absent, null or empty).
     */
    public const REASON_MISSING_NOTIFICATION_ID = 'missing_notification_id';

    /**
     * Log reason: the notification_id is present but outside the accepted format.
     */
    public const REASON_INVALID_NOTIFICATION_ID = 'invalid_notification_id';

    /**
     * @var string
     */
    private $reason;

    /**
     * @var array
     */
    private $logContext;

    /**
     * Constructor.
     *
     * @param Phrase $phrase     Fixed message returned to the caller (never built from the payload).
     * @param string $reason     One of the REASON_* constants, for the log.
     * @param array  $logContext Extra log fields without payload values (for example type and length).
     */
    public function __construct(Phrase $phrase, string $reason, array $logContext = [])
    {
        parent::__construct($phrase);
        $this->reason = $reason;
        $this->logContext = $logContext;
    }

    /**
     * Controlled reason of the refusal, for the log.
     *
     * @return string
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * Extra log fields of the refusal (no payload values).
     *
     * @return array
     */
    public function getLogContext(): array
    {
        return $this->logContext;
    }
}
