<x-mail::message>
# Hello {{ $sponsorship->sponsor_name }}

We couldn't confirm your automatic monthly gift of **{{ \App\Support\Money::fromCents($sponsorship->monthly_amount_cents, 2) }}** for **{{ $childName }}**. This often happens when a card has expired or been replaced.

@if ($isFinal)
We've switched off automatic payments and won't try your card again. Your sponsorship is still in place. You can pay this month, or set up automatic payments with another card, using the button below.
@else
We'll try again in {{ \App\Services\SponsorshipBillingService::DAYS_BETWEEN_ATTEMPTS }} days. If you'd rather use another card, you can pay now instead.
@endif

<x-mail::button :url="$sponsorship->manageUrl()">
Manage my payments
</x-mail::button>

If your circumstances have changed, just reply to this email.

With gratitude,<br>
{{ config('app.name') }}
</x-mail::message>
