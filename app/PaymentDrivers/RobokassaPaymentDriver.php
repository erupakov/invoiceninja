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
use App\PaymentDrivers\Robokassa\Token;
use App\PaymentDrivers\Robokassa\CreditCard;
use App\PaymentDrivers\Robokassa\BankTransfer;
use App\Http\Requests\Payments\PaymentNotificationWebhookRequest;

class RobokassaPaymentDriver extends BaseDriver
{
    use MakesHash;

    public $refundable = true;

    public $token_billing = true;

    public $can_authorise_credit_card = true;

    public $robokassa;

    public $payment_method;

    public static $methods = [
        GatewayType::CREDIT_CARD => CreditCard::class,
        GatewayType::BANK_TRANSFER => BankTransfer::class,
    ];

    public const SYSTEM_LOG_TYPE = SystemLog::TYPE_ROBOKASSA;

    public function gatewayTypes(): array
    {
        $types = [];

        $types[] = GatewayType::CREDIT_CARD;
        $types[] = GatewayType::BANK_TRANSFER;

        return $types;
    }

    public function endpointUrl()
    {
        if ($this->company_gateway->getConfigField('testMode')) {
            return 'https://auth.robokassa.ru/Merchant/Index.aspx';
        }

        return 'https://auth.robokassa.ru/Merchant/Index.aspx';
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
        $merchantLogin = $this->company_gateway->getConfigField('merchantLogin');
        $password1 = $this->company_gateway->getConfigField('password1');
        $testMode = $this->company_gateway->getConfigField('testMode');

        $transactionId = $payment->transaction_reference;
        $refundAmount = number_format($amount, 2, '.', '');

        $signature = md5($merchantLogin . ':' . $refundAmount . ':' . $transactionId . ':' . $password1);

        $url = $testMode 
            ? 'https://auth.robokassa.ru/Merchant/WebService/Service.asmx/OpState'
            : 'https://auth.robokassa.ru/Merchant/WebService/Service.asmx/OpState';

        $params = [
            'MerchantLogin' => $merchantLogin,
            'InvoiceID' => $transactionId,
            'Signature' => $signature,
        ];

        try {
            $client = new \GuzzleHttp\Client();
            $response = $client->post($url, [
                'form_params' => $params,
            ]);

            $body = $response->getBody()->getContents();
            $xml = simplexml_load_string($body);

            if (isset($xml->Result->Code) && (string)$xml->Result->Code === '0') {
                $this->logSuccessfulGatewayResponse(['response' => $body, 'data' => $payment->toArray()], SystemLog::TYPE_ROBOKASSA);
                return true;
            }

            $this->logUnsuccessfulGatewayResponse(['response' => $body, 'data' => $payment->toArray()], SystemLog::TYPE_ROBOKASSA);
            return false;
        } catch (\Exception $e) {
            $this->logUnsuccessfulGatewayResponse(['error' => $e->getMessage(), 'data' => $payment->toArray()], SystemLog::TYPE_ROBOKASSA);
            return false;
        }
    }

    public function tokenBilling(ClientGatewayToken $cgt, PaymentHash $payment_hash)
    {
        return (new Token($this))->tokenBilling($cgt, $payment_hash);
    }

    /**
     * Generate signature for payment request
     * Format: MerchantLogin:OutSum:InvId:Password1
     */
    public function generateSignature($merchantLogin, $outSum, $invId, $password1, $algorithm = 'md5')
    {
        $signatureString = $merchantLogin . ':' . $outSum . ':' . $invId . ':' . $password1;

        if ($algorithm === 'sha256') {
            return strtoupper(hash('sha256', $signatureString));
        }

        return strtoupper(md5($signatureString));
    }

    /**
     * Verify signature from callback
     * Format: OutSum:InvId:Password2
     */
    public function verifySignature($outSum, $invId, $signature, $password2, $algorithm = 'md5')
    {
        $signatureString = $outSum . ':' . $invId . ':' . $password2;

        $expectedSignature = $algorithm === 'sha256' 
            ? strtoupper(hash('sha256', $signatureString))
            : strtoupper(md5($signatureString));

        return strtoupper($signature) === $expectedSignature;
    }

    public function processWebhookRequest(PaymentNotificationWebhookRequest $request, Payment $payment = null)
    {
        $data = $request->all();

        $merchantLogin = $this->company_gateway->getConfigField('merchantLogin');
        $password2 = $this->company_gateway->getConfigField('password2');

        $outSum = $data['OutSum'] ?? null;
        $invId = $data['InvId'] ?? null;
        $signature = $data['SignatureValue'] ?? null;

        if (!$outSum || !$invId || !$signature) {
            return response('Missing required parameters', 400);
        }

        if (!$this->verifySignature($outSum, $invId, $signature, $password2)) {
            return response('Invalid signature', 400);
        }

        $payment_hash = PaymentHash::where('hash', $invId)->first();

        if (!$payment_hash) {
            return response('Payment hash not found', 404);
        }

        $this->setPaymentHash($payment_hash)
             ->setPaymentMethod(GatewayType::CREDIT_CARD)
             ->processPaymentResponse($request);

        return response('OK' . $invId, 200);
    }
}
