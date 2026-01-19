<div>
    @include('portal.ninja2020.gateways.includes.payment_details')

    @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.pay_with')])
      <ul class="list-none space-y-2">
        @if(count($tokens) > 0)
            @foreach($tokens as $token)
             <li class="py-2 hover:bg-gray-100 rounded transition-colors duration-150">
                <label class="flex items-center cursor-pointer px-2">
                    <input
                        type="radio"
                        data-token="{{ $token->token }}"
                        name="payment-type"
                        class="form-radio text-indigo-600 rounded-full cursor-pointer toggle-payment-with-token"/>
                    <span class="ml-2 cursor-pointer">**** {{ $token->meta?->last4 }}</span>
                </label>
            </li>
            @endforeach
        @endisset

        <li class="py-2 hover:bg-gray-100 rounded transition-colors duration-150">
            <label class="flex items-center cursor-pointer px-2">
                <input
                    type="radio"
                    id="toggle-payment-with-credit-card"
                    class="form-radio text-indigo-600 rounded-full cursor-pointer"
                    name="payment-type"
                    checked/>
                <span class="ml-2 cursor-pointer">{{ __('texts.new_card') }}</span>
            </label>
        </li>
    </ul>
    @endcomponent

    @include('portal.ninja2020.gateways.includes.save_card')

    <form action="{{ $payment_endpoint_url }}" method="post" id="robokassa_form">
        @csrf
        <input type="hidden" name="MerchantLogin" value="{{ $MerchantLogin }}">
        <input type="hidden" name="OutSum" value="{{ $OutSum }}">
        <input type="hidden" name="InvId" value="{{ $InvId }}">
        <input type="hidden" name="Description" value="{{ $Description }}">
        <input type="hidden" name="SignatureValue" value="{{ $SignatureValue }}">
        <input type="hidden" name="IsTest" value="{{ $IsTest }}">
        <input type="hidden" name="return_url" value="{{ $return_url }}">
        <input type="hidden" name="cancel_url" value="{{ $cancel_url }}">
        <input type="hidden" name="notify_url" value="{{ $notify_url }}">
        <input type="hidden" name="payment_hash" value="{{ $payment_hash }}">
        <input type="hidden" name="token" id="token">
    </form>

    @include('portal.ninja2020.gateways.includes.pay_now')
</div>
