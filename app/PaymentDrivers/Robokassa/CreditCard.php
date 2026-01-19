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

use App\Exceptions\PaymentFailed;
use App\Jobs\Util\SystemLogger;
use App\Models\GatewayType;
use App\Models\Payment;
use App\Models\PaymentType;
use App\Models\SystemLog;
use App\PaymentDrivers\Common\LivewireMethodInterface;
use App\PaymentDrivers\RobokassaPaymentDriver;
use Illuminate\Http\Request;

class CreditCard implements LivewireMethodInterface
{
    public $robokassa;

    public function __construct(RobokassaPaymentDriver $robokassa)
    {
        $this->robokassa = $robokassa;
    }

    public function authorizeView($data)
    {
        $hash = \Illuminate\Support\Str::random(32);

        \Illuminate\Support\Facades\Cache::put($hash, 'cc_auth', 300);

        $merchantLogin = $this->robokassa->company_gateway->getConfigField('merchantLogin');
        $password1 = $this->robokassa->company_gateway->getConfigField('password1');
        $outSum = 5.00; // Pre-authorization amount
        $invId = $hash;
        $signature = $this->robokassa->generateSignature($merchantLogin, $outSum, $invId, $password1);

        $data = [
            'MerchantLogin' => $merchantLogin,
            'OutSum' => $outSum,
            'InvId' => $invId,
            'Description' => 'Credit Card Pre Authorization',
            'SignatureValue' => $signature,
            'IsTest' => $this->robokassa->company_gateway->getConfigField('testMode') ? 1 : 0,
            'return_url' => route('client.payment_methods.index'),
            'cancel_url' => route('client.payment_methods.index'),
            'notify_url' => $this->robokassa->genericWebhookUrl(),
        ];

        $data['gateway'] = $this->robokassa;
        $data['payment_endpoint_url'] = $this->robokassa->endpointUrl();

        return render('gateways.robokassa.authorize', $data);
    }

    public function authorizeResponse($request)
    {
        $data = $request->all();

        $cgt = [];
        $cgt['token'] = $data['InvId'] ?? \Illuminate\Support\Str::random(32);
        $cgt['payment_method_id'] = GatewayType::CREDIT_CARD;

        $payment_meta = new \stdClass();
        $payment_meta->exp_month = 'xx';
        $payment_meta->exp_year = 'xx';
        $payment_meta->brand = 'CC';
        $payment_meta->last4 = 'xxxx';
        $payment_meta->type = GatewayType::CREDIT_CARD;

        $cgt['payment_meta'] = $payment_meta;

        $token = $this->robokassa->storeGatewayToken($cgt, []);

        return response()->json([], 200);
    }

    public function paymentView($data)
    {
        $data = $this->paymentData($data);

        return render('gateways.robokassa.credit_card.pay', array_merge($data));
    }

    public function paymentResponse(Request $request)
    {
        if ($request->token) {
            return $this->processTokenPayment($request->token, $request->payment_hash);
        }

        $response_array = $request->all();

        $state = [
            'server_response' => $request->all(),
            'payment_hash' => $request->input('InvId'),
        ];

        $this->robokassa->payment_hash->data = array_merge((array) $this->robokassa->payment_hash->data, $state);
        $this->robokassa->payment_hash->save();

        $outSum = $response_array['OutSum'] ?? null;
        $invId = $response_array['InvId'] ?? null;
        $signature = $response_array['SignatureValue'] ?? null;

        if ($outSum && $invId && $signature) {
            $password2 = $this->robokassa->company_gateway->getConfigField('password2');
            
            if ($this->robokassa->verifySignature($outSum, $invId, $signature, $password2)) {
                $this->robokassa->logSuccessfulGatewayResponse(['response' => $response_array, 'data' => $this->robokassa->payment_hash->data], SystemLog::TYPE_ROBOKASSA);

                return $this->processSuccessfulPayment($response_array);
            }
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

        $payment = $this->robokassa->tokenBilling($client_gateway_token, $payment_hash);

        return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
    }

    private function processSuccessfulPayment($response_array)
    {
        $payment_record = [];
        $payment_record['amount'] = $response_array['OutSum'];
        $payment_record['payment_type'] = PaymentType::CREDIT_CARD_OTHER;
        $payment_record['gateway_type_id'] = GatewayType::CREDIT_CARD;
        $payment_record['transaction_reference'] = $response_array['InvId'];

        $payment = $this->robokassa->createPayment($payment_record, Payment::STATUS_COMPLETED);

        return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
    }

    private function processUnsuccessfulPayment($server_response)
    {
        $error = is_array($server_response) ? ($server_response['error'] ?? 'Payment failed') : 'Payment failed';

        $this->robokassa->sendFailureMail($error);

        $message = [
            'server_response' => $server_response,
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

    /**
     * @inheritDoc
     */
    public function livewirePaymentView(array $data): string
    {
        return 'gateways.robokassa.credit_card.pay_livewire';
    }

    /**
     * @inheritDoc
     */
    public function paymentData(array $data): array
    {
        $merchantLogin = $this->robokassa->company_gateway->getConfigField('merchantLogin');
        $password1 = $this->robokassa->company_gateway->getConfigField('password1');
        $outSum = $data['amount_with_fee'];
        $invId = $data['payment_hash'];
        $signature = $this->robokassa->generateSignature($merchantLogin, $outSum, $invId, $password1);

        $robokassa_data = [
            'MerchantLogin' => $merchantLogin,
            'OutSum' => $outSum,
            'InvId' => $invId,
            'Description' => ctrans('texts.invoices') . ': ' . collect($data['invoices'])->pluck('invoice_number')->implode(', '),
            'SignatureValue' => $signature,
            'IsTest' => $this->robokassa->company_gateway->getConfigField('testMode') ? 1 : 0,
            'return_url' => route('client.invoice.show', ['invoice' => $this->robokassa->payment_hash->fee_invoice->hashed_id]),
            'cancel_url' => route('client.invoice.show', ['invoice' => $this->robokassa->payment_hash->fee_invoice->hashed_id]),
            'notify_url' => $this->robokassa->genericWebhookUrl(),
        ];

        $robokassa_data['gateway'] = $this->robokassa;
        $robokassa_data['payment_endpoint_url'] = $this->robokassa->endpointUrl();

        return array_merge($data, $robokassa_data);
    }
}
