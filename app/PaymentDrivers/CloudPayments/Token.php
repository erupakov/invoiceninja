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

namespace App\PaymentDrivers\CloudPayments;

use App\Models\Payment;
use App\Models\SystemLog;
use App\Models\GatewayType;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Jobs\Util\SystemLogger;
use App\Exceptions\PaymentFailed;
use App\Models\ClientGatewayToken;
use App\PaymentDrivers\CloudPaymentsPaymentDriver;

class Token
{
    public $cloudpayments;

    public function __construct(CloudPaymentsPaymentDriver $cloudpayments)
    {
        $this->cloudpayments = $cloudpayments;
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        $amount = array_sum(array_column($payment_hash->invoices(), 'amount')) + $payment_hash->fee_total;
        $amount = number_format($amount, 2, '.', '');

        $currency = $this->cloudpayments->client->currency()->code;
        $invoiceId = $payment_hash->hash;
        $description = ctrans('texts.invoices') . ': ' . collect($payment_hash->invoices())->pluck('invoice_number')->implode(', ');

        try {
            $params = [
                'Amount' => $amount,
                'Currency' => $currency,
                'InvoiceId' => $invoiceId,
                'Description' => $description,
                'AccountId' => (string)$this->cloudpayments->client->id,
                'Token' => $cgt->token,
            ];

            $response = $this->cloudpayments->makeApiRequest('/payments/tokens/charge', $params);

            if (isset($response['Success']) && $response['Success'] === true) {
                return $this->processSuccessfulPayment($response);
            }

            return $this->processUnsuccessfulPayment($response);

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

    private function processSuccessfulPayment(array $response)
    {
        $payment_record = [];
        $payment_record['amount'] = $response['Amount'] ?? array_sum(array_column($this->cloudpayments->payment_hash->invoices(), 'amount')) + $this->cloudpayments->payment_hash->fee_total;
        $payment_record['payment_type'] = PaymentType::CREDIT_CARD_OTHER;
        $payment_record['gateway_type_id'] = GatewayType::CREDIT_CARD;
        $payment_record['transaction_reference'] = $response['TransactionId'] ?? null;
        $payment_record['idempotency_key'] = ($response['TransactionId'] ?? '') . $this->cloudpayments->payment_hash->hash;

        $status = ($response['Status'] ?? '') === 'Authorized' 
            ? Payment::STATUS_PENDING 
            : Payment::STATUS_COMPLETED;

        $payment = $this->cloudpayments->createPayment($payment_record, $status);

        return $payment;
    }

    private function processUnsuccessfulPayment($response)
    {
        $error_message = is_array($response) && isset($response['Message']) 
            ? $response['Message'] 
            : 'Token billing failed';

        $this->cloudpayments->sendFailureMail($error_message);

        $message = [
            'server_response' => $response,
            'data' => $this->cloudpayments->payment_hash->data,
        ];

        SystemLogger::dispatch(
            $message,
            SystemLog::CATEGORY_GATEWAY_RESPONSE,
            SystemLog::EVENT_GATEWAY_FAILURE,
            SystemLog::TYPE_CLOUDPAYMENTS,
            $this->cloudpayments->client,
            $this->cloudpayments->client->company,
        );

        throw new PaymentFailed('Failed to process the payment.', 500);
    }
}
