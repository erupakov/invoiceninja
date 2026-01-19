@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.authorize'), 'card_title' => ctrans('texts.authorize')])

@section('gateway_content')
    <form action="{{ $payment_endpoint_url }}" method="post" id="server_response">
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

    <div class="alert alert-failure mb-4" hidden id="errors"></div>

    @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.method')])
        {{ ctrans('texts.authorize') }}
    @endcomponent

    @include('portal.ninja2020.gateways.includes.pay_now')

   </form> 
@endsection

@section('gateway_footer')
<script>
    // Handle the pay now button click
    const payNowButton = document.getElementById('pay-now');
    if (payNowButton) {
        payNowButton.addEventListener('click', function(e) {
            e.preventDefault();
            
            payNowButton.disabled = true;
            payNowButton.querySelector('#pay-now svg').classList.remove('hidden');
            payNowButton.querySelector('#pay-now span').classList.add('hidden');

            const form = document.getElementById('server_response');
            form.action = "{{ $payment_endpoint_url }}";
            form.submit();
        });
    }
</script>
@endsection
