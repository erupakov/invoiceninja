@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.credit_card'), 'card_title' => ctrans('texts.credit_card')])

@section('gateway_head')
    <meta name="contact-email" content="{{ $contact->email }}">
    <meta name="client-postal-code" content="{{ $contact->client->postal_code }}">
    <meta name="instant-payment" content="yes" />
    <script src="https://widget.cloudpayments.ru/bundles/cloudpayments"></script>
@endsection

@section('gateway_content')
    <div id="errors" class="alert alert-failure mb-4" hidden></div>

    @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.method')])
        {{ ctrans('texts.credit_card') }}
    @endcomponent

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

    <div id="cloudpayments-widget"></div>

    @include('portal.ninja2020.gateways.includes.pay_now')

@endsection

@section('gateway_footer')
<script>
    const publicId = '{{ $publicId }}';
    const amount = {{ $amount }};
    const currency = '{{ $currency }}';
    const invoiceId = '{{ $invoiceId }}';
    const description = '{{ $description }}';
    const returnUrl = '{{ $return_url }}';
    const paymentHash = '{{ $payment_hash }}';
    const companyGatewayId = {{ $gateway->company_gateway->id }};

    // Add click listeners to all token radio buttons
    Array.from(document.getElementsByClassName('toggle-payment-with-token'))
        .forEach((element) => {
            element.addEventListener('click', (e) => {
                const sourceInput = document.querySelector('input[name=payment-type]');
                if (sourceInput) {
                    sourceInput.value = e.target.dataset.token;
                }
            });
        });

    // Handle the pay now button click
    const payNowButton = document.getElementById('pay-now');
    if (payNowButton) {
        payNowButton.addEventListener('click', function(e) {
            e.preventDefault();
            
            const selectedToken = document.querySelector('input[name="payment-type"]:checked');
            
            if (selectedToken && selectedToken?.dataset?.token) {
                // Token payment
                window.location.href = "{{ route('client.payments.response') }}?token=" + selectedToken.dataset.token + "&payment_hash=" + paymentHash;
            } else {
                // New card payment using widget
                payNowButton.disabled = true;
                payNowButton.querySelector('#pay-now svg').classList.remove('hidden');
                payNowButton.querySelector('#pay-now span').classList.add('hidden');

                const widget = new cp.CloudPayments();
                widget.charge({
                    publicId: publicId,
                    description: description,
                    amount: amount,
                    currency: currency,
                    invoiceId: invoiceId,
                    accountId: '{{ $client->id }}',
                    email: '{{ $contact->email }}',
                    data: {
                        payment_hash: paymentHash,
                        company_gateway_id: companyGatewayId,
                        payment_method_id: 1
                    }
                },
                function (options) {
                    // Success
                    window.location.href = returnUrl + '?Success=true&TransactionId=' + options.transactionId + '&InvoiceId=' + invoiceId;
                },
                function (reason, options) {
                    // Failure
                    document.getElementById('errors').textContent = reason;
                    document.getElementById('errors').hidden = false;
                    payNowButton.disabled = false;
                    payNowButton.querySelector('#pay-now svg').classList.add('hidden');
                    payNowButton.querySelector('#pay-now span').classList.remove('hidden');
                });
            }
        });
    }
    
    // Auto-select the first payment option if it exists
    const first = document.querySelector('input[name="payment-type"]');
    if (first) {
        first.click();
    }
</script>
@endsection
