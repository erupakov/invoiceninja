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

use App\Exceptions\PaymentFailed;
use App\Jobs\Util\SystemLogger;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\CloudPaymentsPaymentDriver;
use Illuminate\Http\Request;

class BankTransfer implements LivewireMethodInterface
{
    public $cloudpayments;

    public function __construct(CloudPaymentsPaymentDriver $cloudpayments)
    {
        $this->cloudpayments = $cloudpayments;
    }

    public function authorizeView($data)
    {
        return response()->json(['error' => 'Authorization not supported for bank transfers'], 400);
    }

    public function authorizeResponse($request)
    {
        return response()->json(['error' => 'Authorization not supported for bank transfers'], 400);
    }

    public function paymentView($data)
    {
        $data = $this->paymentData($data);

        return render('gateways.cloudpayments.bank_transfer.pay', array_merge($data));
    }

    public function paymentResponse(Request $request)
    {
        $response_array = $request->all();

        $state = [
            'server_response' => $request->all(),
            'payment_hash' => $request->input('InvoiceId'),
        ];

        $this->cloudpayments->payment_hash->data = array_merge((array) $this->cloudpayments->payment_hash->data, $state);
        $this->cloudpayments->payment_hash->save();

        $success = $response_array['Success'] ?? false;
        $status = $response_array['Status'] ?? null;

        if ($success && ($status === 'Completed' || $status === 'Pending')) {
            $this->cloudpayments->logSuccessfulGatewayResponse(['response' => $response_array, 'data' => $this->cloudpayments->payment_hash->data], SystemLog::TYPE_CLOUDPAYMENTS);

            return $this->processSuccessfulPayment($response_array);
        }

        $this->processUnsuccessfulPayment($response_array);
    }

    private function processSuccessfulPayment($response_array)
    {
        $payment_record = [];
        $payment_record['amount'] = $response_array['Amount'] ?? $response_array['amount'] ?? 0;
        $payment_record['payment_type'] = PaymentType::BANK_TRANSFER;
        $payment_record['gateway_type_id'] = GatewayType::BANK_TRANSFER;
        $payment_record['transaction_reference'] = $response_array['TransactionId'] ?? $response_array['transaction_id'] ?? null;

        $payment = $this->cloudpayments->createPayment($payment_record, Payment::STATUS_PENDING);

        return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
    }

    private function processUnsuccessfulPayment($server_response)
    {
        $error = is_array($server_response) 
            ? ($server_response['Message'] ?? $server_response['message'] ?? 'Payment failed') 
            : 'Payment failed';

        $this->cloudpayments->sendFailureMail($error);

        $message = [
            'server_response' => $server_response,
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

    /**
     * @inheritDoc
     */
    public function livewirePaymentView(array $data): string
    {
        return 'gateways.cloudpayments.bank_transfer.pay_livewire';
    }

    /**
     * @inheritDoc
     */
    public function paymentData(array $data): array
    {
        $publicId = $this->cloudpayments->company_gateway->getConfigField('publicId');
        $amount = $data['amount_with_fee'];
        $currency = $this->cloudpayments->client->currency()->code;
        $invoiceId = $data['payment_hash'];
        $description = ctrans('texts.invoices') . ': ' . collect($data['invoices'])->pluck('invoice_number')->implode(', ');

        $cloudpayments_data = [
            'publicId' => $publicId,
            'amount' => $amount,
            'currency' => $currency,
            'invoiceId' => $invoiceId,
            'description' => $description,
            'return_url' => route('client.invoice.show', ['invoice' => $this->cloudpayments->payment_hash->fee_invoice->hashed_id]),
            'widget_url' => $this->cloudpayments->widgetUrl(),
            'api_url' => $this->cloudpayments->apiUrl(),
            'payment_method' => 'bank',
        ];

        $cloudpayments_data['gateway'] = $this->cloudpayments;

        return array_merge($data, $cloudpayments_data);
    }
}
