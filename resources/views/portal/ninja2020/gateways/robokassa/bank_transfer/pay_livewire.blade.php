<div>
    @include('portal.ninja2020.gateways.includes.payment_details')

    <form action="{{ $payment_endpoint_url }}" method="post" id="robokassa_form">
        @csrf
        <input type="hidden" name="MerchantLogin" value="{{ $MerchantLogin }}">
        <input type="hidden" name="OutSum" value="{{ $OutSum }}">
        <input type="hidden" name="InvId" value="{{ $InvId }}">
        <input type="hidden" name="Description" value="{{ $Description }}">
        <input type="hidden" name="SignatureValue" value="{{ $SignatureValue }}">
        <input type="hidden" name="IsTest" value="{{ $IsTest }}">
        <input type="hidden" name="PaymentMethod" value="{{ $PaymentMethod }}">
        <input type="hidden" name="return_url" value="{{ $return_url }}">
        <input type="hidden" name="cancel_url" value="{{ $cancel_url }}">
        <input type="hidden" name="notify_url" value="{{ $notify_url }}">
        <input type="hidden" name="payment_hash" value="{{ $payment_hash }}">
    </form>

    @include('portal.ninja2020.gateways.includes.pay_now')
</div>
