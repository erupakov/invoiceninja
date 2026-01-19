<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2025. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\PaymentDrivers\Robokassa;

use App\Models\Payment;
use App\Models\SystemLog;
use App\Models\GatewayType;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Jobs\Util\SystemLogger;
use App\Exceptions\PaymentFailed;
use App\Models\ClientGatewayToken;
use App\PaymentDrivers\RobokassaPaymentDriver;

class Token
{
    public $robokassa;

    public function __construct(RobokassaPaymentDriver $robokassa)
    {
        $this->robokassa = $robokassa;
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        $amount = array_sum(array_column($payment_hash->invoices(), 'amount')) + $payment_hash->fee_total;
        $amount = number_format($amount, 2, '.', '');

        $merchantLogin = $this->robokassa->company_gateway->getConfigField('merchantLogin');
        $password1 = $this->robokassa->company_gateway->getConfigField('password1');
        $invId = $payment_hash->hash;
        $signature = $this->robokassa->generateSignature($merchantLogin, $amount, $invId, $password1);

        try {
            // For Robokassa, we initiate a payment using the stored token
            // The token represents a previously authorized payment method
            $url = $this->robokassa->endpointUrl();
            
            $params = [
                'MerchantLogin' => $merchantLogin,
                'OutSum' => $amount,
                'InvId' => $invId,
                'Description' => ctrans('texts.invoices') . ': ' . collect($payment_hash->invoices())->pluck('invoice_number')->implode(', '),
                'SignatureValue' => $signature,
                'IsTest' => $this->robokassa->company_gateway->getConfigField('testMode') ? 1 : 0,
                'Recurring' => 1,
                'RecurringToken' => $cgt->token,
            ];

            // For token billing, we create a payment record that will be completed via webhook
            // The actual payment processing happens on Robokassa's side
            $payment_record = [];
            $payment_record['amount'] = $amount;
            $payment_record['payment_type'] = PaymentType::CREDIT_CARD_OTHER;
            $payment_record['gateway_type_id'] = GatewayType::CREDIT_CARD;
            $payment_record['transaction_reference'] = $invId;
            $payment_record['idempotency_key'] = $invId . $payment_hash->hash;

            $payment = $this->robokassa->createPayment($payment_record, Payment::STATUS_PENDING);

            // Log the token billing attempt
            SystemLogger::dispatch(
                [
                    'token_billing' => true,
                    'params' => $params,
                    'payment_hash' => $payment_hash->hash,
                ],
                SystemLog::CATEGORY_GATEWAY_RESPONSE,
                SystemLog::EVENT_GATEWAY_SUCCESS,
                SystemLog::TYPE_ROBOKASSA,
                $this->robokassa->client,
                $this->robokassa->client->company,
            );

            return $payment;

        } catch (\Exception $e) {
            $data = [
                'data' => [
                    'message' => $e->getMessage(),
                ],
                'code' => 500,
            ];
            return $this->processUnsuccessfulPayment($data);
        }
    }

    private function processUnsuccessfulPayment($response)
    {
        $error_message = is_array($response) && isset($response['data']['message']) 
            ? $response['data']['message'] 
            : 'Token billing failed';

        $this->robokassa->sendFailureMail($error_message);

        $message = [
            'server_response' => $response,
            'data' => $this->robokassa->payment_hash->data,
        ];

        SystemLogger::dispatch(
            $message,
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_FAILURE,
            SystemLog::TYPE_ROBOKASSA,
            $this->robokassa->client,
            $this->robokassa->client->company,
        );

        throw new PaymentFailed('Failed to process the payment.', 500);
    }
}
