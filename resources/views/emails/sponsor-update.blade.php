<x-mail::message>
# Dear {{ $sponsorName }},

{!! nl2br(e($bodyText)) !!}

@if ($photoCount > 0)
We've attached {{ $photoCount === 1 ? 'a photo' : $photoCount.' photos' }} of {{ $childName }}. Please keep them private, and don't post them online.
@endif

With gratitude,<br>
{{ config('app.name') }}

<x-slot:subcopy>
You're receiving this because you sponsor {{ $childName }}. To reply or ask a question, simply reply to this email or [contact us]({{ $contactUrl }}).
</x-slot:subcopy>
</x-mail::message>
