<?php
/**
 * Copyright © MercadoPago. All rights reserved.
 *
 * @author      Mercado Pago
 * @license     See LICENSE for license details.
 */

namespace MercadoPago\AdbPayment\Model\MPApi;

use Exception;

/**
 * Mercado Pago does not know the notification id (HTTP 404, e.g. CPP_NT_0602004 for a payment of another seller
 * or environment). A failure of that order only, not of the integration: the reconciliation crons do not count it
 * in the failures in a row that stop a run.
 */
class NotificationNotFoundException extends Exception
{
}
