<x-mail::message>
# Thank you, {{ $sponsorship->sponsor_name }}

Your sponsorship of **{{ $childName }}** is now active. Your monthly pledge is **{{ \App\Support\Money::fromCents($sponsorship->monthly_amount_cents, 2) }}**.

@if ($sponsorship->hasAutopay())
We've received your first gift. After this, we'll charge your {{ $sponsorship->autopay_card }} automatically each month, starting on **{{ $sponsorship->next_due_on->format('F j, Y') }}**. You can stop automatic payments at any time.
@elseif ($hasPaid)
We've received your first gift. Your next one is due on **{{ $sponsorship->next_due_on->format('F j, Y') }}**.
@else
Your first gift is due on **{{ $sponsorship->next_due_on->format('F j, Y') }}**.
@endif

@if ($canPayOnline)
<x-mail::button :url="$sponsorship->manageUrl()">
Manage my payments
</x-mail::button>
@else
<x-mail::button :url="route('donate').'#how-to-give'">
See how to give
</x-mail::button>
@endif

We'll send you a short reminder a few days before each monthly gift. Reply to this email if anything changes.

With gratitude,<br>
{{ config('app.name') }}

<x-slot:subcopy>
Prefer not to get reminders? [Stop reminder emails]({{ $stopRemindersUrl }}).
</x-slot:subcopy>
</x-mail::message>
