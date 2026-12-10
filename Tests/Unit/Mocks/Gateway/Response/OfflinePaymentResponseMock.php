<?php

namespace MercadoPago\AdbPayment\Tests\Unit\Mocks\Gateway\Response;

/**
 * Responses of POST /v2/asgard/payments for the offline methods and Pix.
 *
 * The keys follow real responses of the Mercado Pago sandbox (payment.log of a Magento 2.3.7 store, PSW-5145);
 * every value is fake and there is no buyer data. Only the keys the response handlers read are kept.
 */
class OfflinePaymentResponseMock
{
    public const BARCODE = '23790000000000000000000000000000000000000000';

    public const TICKET_URL = 'https://www.mercadopago.com.br/sandbox/payments/1000000001/ticket';

    /**
     * Boleto (bolbradesco): transaction_details has no financial_institution.
     */
    public const BOLETO = [
        'id' => 1000000001,
        'date_of_expiration' => '2026-12-12T22:59:59.000-04:00',
        'operation_type' => 'regular_payment',
        'payment_method_id' => 'bolbradesco',
        'payment_type_id' => 'ticket',
        'status' => 'pending',
        'status_detail' => 'pending_waiting_payment',
        'currency_id' => 'BRL',
        'metadata' => [
            'site_id' => 'MLB',
            'checkout' => 'custom',
            'checkout_type' => 'payment_methods_off',
        ],
        'barcode' => [
            'content' => self::BARCODE,
        ],
        'transaction_amount' => 100,
        'transaction_details' => [
            'payment_method_reference_id' => '6000000001',
            'acquirer_reference' => '',
            'barcode' => [
                'content' => self::BARCODE,
            ],
            'digitable_line' => '23790000000000000000000000000000000000000000000',
            'verification_code' => '1000000001',
            'net_received_amount' => 0,
            'total_paid_amount' => 100,
            'overpaid_amount' => 0,
            'external_resource_url' => self::TICKET_URL,
            'installment_amount' => 0,
        ],
        'installments' => 1,
        'point_of_interaction' => [
            'type' => 'CHECKOUT',
            'application_data' => [],
            'transaction_data' => [],
        ],
        'payment_method' => [
            'id' => 'bolbradesco',
            'type' => 'ticket',
        ],
    ];

    /**
     * Pix: the QR code comes in point_of_interaction.transaction_data.
     */
    public const PIX = [
        'id' => 1000000002,
        'date_of_expiration' => '2026-12-10T22:59:59.000-04:00',
        'payment_method_id' => 'pix',
        'payment_type_id' => 'bank_transfer',
        'status' => 'pending',
        'status_detail' => 'pending_waiting_transfer',
        'currency_id' => 'BRL',
        'metadata' => [
            'site_id' => 'MLB',
        ],
        'transaction_details' => [
            'net_received_amount' => 0,
            'total_paid_amount' => 100,
            'overpaid_amount' => 0,
            'installment_amount' => 0,
        ],
        'point_of_interaction' => [
            'type' => 'CHECKOUT',
            'application_data' => [],
            'transaction_data' => [
                'qr_code' => '00020126000000000000000000000000',
                'qr_code_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==',
                'ticket_url' => 'https://www.mercadopago.com.br/sandbox/payments/1000000002/ticket',
            ],
        ],
    ];

    /**
     * PSE (MCO): the bank chosen in the checkout comes back in transaction_details.financial_institution.
     */
    public const PSE = [
        'id' => 1000000003,
        'payment_method_id' => 'pse',
        'payment_type_id' => 'bank_transfer',
        'status' => 'pending',
        'status_detail' => 'pending_waiting_transfer',
        'currency_id' => 'COP',
        'metadata' => [
            'site_id' => 'MCO',
        ],
        'transaction_details' => [
            'financial_institution' => '1007',
            'external_resource_url' => 'https://www.mercadopago.com.co/sandbox/payments/1000000003/pse',
        ],
    ];
}
