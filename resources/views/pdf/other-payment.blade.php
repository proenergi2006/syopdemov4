<!DOCTYPE html>
<html lang="{{ $bahasa ?? 'id' }}">
<head>
    <meta charset="UTF-8">
    <title>{{ trans('other_payment_print.title', [], $bahasa ?? 'id') }} {{ $otherPayment->other_payment_number }}</title>

    <style>
        @include('pdf.partials.other-payment-styles')
    </style>
</head>

<body>
    @include('pdf.partials.other-payment-body')
</body>
</html>
