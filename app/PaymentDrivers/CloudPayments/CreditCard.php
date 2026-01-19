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

class CreditCard implements LivewireMethodInterface
{
    public $cloudpayments;

    public function __construct(CloudPaymentsPaymentDriver $cloudpayments)
    {
        $this->cloudpayments = $cloudpayments;
    }

    public function authorizeView($data)
    {
        $publicId = $this->cloudpayments->company_gateway->getConfigField('publicId');
        
        $data = [
            'publicId' => $publicId,
            'amount' => 5.00,
            'currency' => $this->cloudpayments->client->currency()->code,
            'invoiceId' => \Illuminate\Support\Str::random(32),
            'description' => 'Credit Card Pre Authorization',
            'return_url' => route('client.payment_methods.index'),
            'widget_url' => $this->cloudpayments->widgetUrl(),
        ];

        $data['gateway'] = $this->cloudpayments;

        return render('gateways.cloudpayments.authorize', $data);
    }

    public function authorizeResponse($request)
    {
        $data = $request->all();

        $cgt = [];
        $cgt['token'] = $data['Token'] ?? \Illuminate\Support\Str::random(32);
        $cgt['payment_method_id'] = GatewayType::CREDIT_CARD;

        $payment_meta = new \stdClass();
        $payment_meta->exp_month = $data['CardExpDateMonth'] ?? 'xx';
        $payment_meta->exp_year = $data['CardExpDateYear'] ?? 'xx';
        $payment_meta->brand = $data['CardType'] ?? 'CC';
        $payment_meta->last4 = $data['CardLastFour'] ?? 'xxxx';
        $payment_meta->type = GatewayType::CREDIT_CARD;

        $cgt['payment_meta'] = $payment_meta;

        $token = $this->cloudpayments->storeGatewayToken($cgt, []);

        return response()->json([], 200);
    }

    public function paymentView($data)
    {
        $data = $this->paymentData($data);

        return render('gateways.cloudpayments.credit_card.pay', array_merge($data));
    }

    public function paymentResponse(Request $request)
    {
        if ($request->token) {
            return $this->processTokenPayment($request->token, $request->payment_hash);
        }

        $response_array = $request->all();

        $state = [
            'server_response' => $request->all(),
            'payment_hash' => $request->input('InvoiceId'),
        ];

        $this->cloudpayments->payment_hash->data = array_merge((array) $this->cloudpayments->payment_hash->data, $state);
        $this->cloudpayments->payment_hash->save();

        $success = $response_array['Success'] ?? false;
        $status = $response_array['Status'] ?? null;

        if ($success && ($status === 'Completed' || $status === 'Authorized')) {
            $this->cloudpayments->logSuccessfulGatewayResponse(['response' => $response_array, 'data' => $this->cloudpayments->payment_hash->data], SystemLog::TYPE_CLOUDPAYMENTS);

            return $this->processSuccessfulPayment($response_array);
        }

        $this->processUnsuccessfulPayment($response_array);
    }

    private function processTokenPayment(string $token, string $payment_hash)
    {
        $client_gateway_token = \App\Models\ClientGatewayToken::query()
            ->where('token', $token)
            ->where('company_id', auth()->guard('contact')->user()->client->company_id)
            ->first();

        if (!$client_gateway_token) {
            throw new PaymentFailed(ctrans('texts.payment_token_not_found'), 401);
        }

        $payment_hash = \App\Models\PaymentHash::with('fee_invoice')->where('hash', $payment_hash)->firstOrFail();

        $payment = $this->cloudpayments->tokenBilling($client_gateway_token, $payment_hash);

        return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
    }

    private function processSuccessfulPayment($response_array)
    {
        $payment_record = [];
        $payment_record['amount'] = $response_array['Amount'] ?? $response_array['amount'] ?? 0;
        $payment_record['payment_type'] = PaymentType::CREDIT_CARD_OTHER;
        $payment_record['gateway_type_id'] = GatewayType::CREDIT_CARD;
        $payment_record['transaction_reference'] = $response_array['TransactionId'] ?? $response_array['transaction_id'] ?? null;

        $status = ($response_array['Status'] ?? $response_array['status'] ?? '') === 'Authorized' 
            ? Payment::STATUS_PENDING 
            : Payment::STATUS_COMPLETED;

        $payment = $this->cloudpayments->createPayment($payment_record, $status);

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
        return 'gateways.cloudpayments.credit_card.pay_livewire';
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
        ];

        $cloudpayments_data['gateway'] = $this->cloudpayments;

        return array_merge($data, $cloudpayments_data);
    }
}
