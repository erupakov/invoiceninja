@extends('portal.ninja2020.layout.payments', ['gateway_title' => ctrans('texts.bank_transfer'), 'card_title' => ctrans('texts.bank_transfer')])

@section('gateway_head')
    <meta name="contact-email" content="{{ $contact->email }}">
    <meta name="instant-payment" content="yes" />
    <script src="https://widget.cloudpayments.ru/bundles/cloudpayments"></script>
@endsection

@section('gateway_content')
    <div id="errors" class="alert alert-failure mb-4" hidden></div>

    @component('portal.ninja2020.components.general.card-element', ['title' => ctrans('texts.method')])
        {{ ctrans('texts.bank_transfer') }}
    @endcomponent

    @include('portal.ninja2020.gateways.includes.payment_details')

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

    // Handle the pay now button click
    const payNowButton = document.getElementById('pay-now');
    if (payNowButton) {
        payNowButton.addEventListener('click', function(e) {
            e.preventDefault();
            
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
                paymentMethod: 'bank',
                data: {
                    payment_hash: paymentHash,
                    company_gateway_id: companyGatewayId,
                    payment_method_id: 2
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
        });
    }
</script>
@endsection
