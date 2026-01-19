<div>
    @include('portal.ninja2020.gateways.includes.payment_details')

    <div id="cloudpayments-widget"></div>

    @include('portal.ninja2020.gateways.includes.pay_now')
</div>

<script src="https://widget.cloudpayments.ru/bundles/cloudpayments"></script>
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
                alert(reason);
                payNowButton.disabled = false;
                payNowButton.querySelector('#pay-now svg').classList.add('hidden');
                payNowButton.querySelector('#pay-now span').classList.remove('hidden');
            });
        });
    }
</script>
