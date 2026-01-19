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

namespace App\PaymentDrivers;

use App\Models\Payment;
use App\Models\SystemLog;
use App\Models\GatewayType;
use App\Models\PaymentHash;
use Illuminate\Http\Request;
use App\Utils\Traits\MakesHash;
use App\Models\ClientGatewayToken;
use App\PaymentDrivers\CloudPayments\Token;
use App\PaymentDrivers\CloudPayments\CreditCard;
use App\PaymentDrivers\CloudPayments\BankTransfer;
use App\Http\Requests\Payments\PaymentNotificationWebhookRequest;

class CloudPaymentsPaymentDriver extends BaseDriver
{
    use MakesHash;

    public $refundable = true;

    public $token_billing = true;

    public $can_authorise_credit_card = true;

    public $cloudpayments;

    public $payment_method;

    public static $methods = [
        GatewayType::CREDIT_CARD => CreditCard::class,
        GatewayType::BANK_TRANSFER => BankTransfer::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_CLOUDPAYMENTS;

    public function gatewayTypes(): array
    {
        $types = [];

        $types[] = GatewayType::CREDIT_CARD;
        $types[] = GatewayType::BANK_TRANSFER;

        return $types;
    }

    public function apiUrl()
    {
        if ($this->company_gateway->getConfigField('testMode')) {
            return 'https://api.cloudpayments.ru';
        }

        return 'https://api.cloudpayments.ru';
    }

    public function widgetUrl()
    {
        if ($this->company_gateway->getConfigField('testMode')) {
            return 'https://widget.cloudpayments.ru';
        }

        return 'https://widget.cloudpayments.ru';
    }

    public function init()
    {
        return $this;
    }

    public function setPaymentMethod($payment_method_id)
    {
        $class = self::$methods[$payment_method_id];
        $this->payment_method = new $class($this);

        return $this;
    }

    public function authorizeView(array $data)
    {
        return $this->payment_method->authorizeView($data);
    }

    public function authorizeResponse($request)
    {
        return $this->payment_method->authorizeResponse($request);
    }

    public function processPaymentView(array $data)
    {
        return $this->payment_method->paymentView($data);
    }

    public function processPaymentResponse($request)
    {
        return $this->payment_method->paymentResponse($request);
    }

    public function refund(Payment $payment, $amount, $return_client_response = false)
    {
        $publicId = $this->company_gateway->getConfigField('publicId');
        $apiKey = $this->company_gateway->getConfigField('apiKey');
        $transactionId = $payment->transaction_reference;

        $url = $this->apiUrl() . '/payments/refund';

        $params = [
            'TransactionId' => $transactionId,
            'Amount' => number_format($amount, 2, '.', ''),
        ];

        try {
            $client = new \GuzzleHttp\Client();
            $response = $client->post($url, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Basic ' . base64_encode($publicId . ':' . $apiKey),
                ],
                'json' => $params,
            ]);

            $body = json_decode($response->getBody()->getContents(), true);

            if (isset($body['Success']) && $body['Success'] === true) {
                $this->logSuccessfulGatewayResponse(['response' => $body, 'data' => $payment->toArray()], SystemLog::TYPE_CLOUDPAYMENTS);
                return true;
            }

            $this->logUnsuccessfulGatewayResponse(['response' => $body, 'data' => $payment->toArray()], SystemLog::TYPE_CLOUDPAYMENTS);
            return false;
        } catch (\Exception $e) {
            $this->logUnsuccessfulGatewayResponse(['error' => $e->getMessage(), 'data' => $payment->toArray()], SystemLog::TYPE_CLOUDPAYMENTS);
            return false;
        }
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        return (new Token($this))->tokenBilling($cgt, $payment_hash);
    }

    /**
     * Make API request to CloudPayments
     */
    public function makeApiRequest($endpoint, $params, $method = 'POST')
    {
        $publicId = $this->company_gateway->getConfigField('publicId');
        $apiKey = $this->company_gateway->getConfigField('apiKey');
        $url = $this->apiUrl() . $endpoint;

        $client = new \GuzzleHttp\Client();
        
        $options = [
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Basic ' . base64_encode($publicId . ':' . $apiKey),
            ],
        ];

        if ($method === 'POST') {
            $options['json'] = $params;
        } else {
            $options['query'] = $params;
        }

        $response = $client->request($method, $url, $options);

        return json_decode($response->getBody()->getContents(), true);
    }

    public function processWebhookRequest(PaymentNotificationWebhookRequest $request, Payment $payment = null)
    {
        $data = $request->all();

        // CloudPayments sends webhook with HMAC signature
        $publicId = $this->company_gateway->getConfigField('publicId');
        $apiKey = $this->company_gateway->getConfigField('apiKey');
        
        $content = $request->getContent();
        $signature = $request->header('Content-HMAC');

        // Verify HMAC signature
        $expectedSignature = base64_encode(hash_hmac('sha256', $content, $apiKey, true));
        
        if ($signature !== $expectedSignature) {
            return response('Invalid signature', 400);
        }

        $transactionId = $data['TransactionId'] ?? null;
        $status = $data['Status'] ?? null;

        if (!$transactionId) {
            return response('Missing TransactionId', 400);
        }

        $payment_hash = PaymentHash::where('hash', $data['InvoiceId'] ?? $transactionId)->first();

        if (!$payment_hash) {
            return response('Payment hash not found', 404);
        }

        $this->setPaymentHash($payment_hash)
             ->setPaymentMethod(GatewayType::CREDIT_CARD)
             ->processPaymentResponse($request);

        return response()->json(['code' => 0], 200);
    }
}
