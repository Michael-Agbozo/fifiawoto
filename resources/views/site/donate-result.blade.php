@php
    use App\Enums\DonationStatus;

    $heading = match ($status) {
        DonationStatus::Succeeded => 'Thank you for your gift',
        DonationStatus::Pending => 'We are confirming your payment',
        default => 'Your payment did not go through',
    };
@endphp

<x-layouts::site :title="__($heading)" :noindex="true">
    <section class="section" aria-labelledby="donate-result-heading">
        <div class="mx-auto max-w-xl px-4 text-center sm:px-6 lg:px-8">
            <p class="eyebrow">{{ __('Donate') }}</p>
            <h1 id="donate-result-heading" class="mt-3 font-serif text-3xl text-heading sm:text-4xl">{{ __($heading) }}</h1>

            @if ($status === DonationStatus::Succeeded)
                <p role="status" class="mt-4 text-sm leading-relaxed text-ink-500">
                    {{ __('We have received your gift of :v1. A receipt is on its way to your inbox.', ['v1' => $donation->currency.' '.number_format($donation->amount_cents / 100, 2)]) }}
                </p>
                @if ($donation->event)
                    <p class="mt-3 text-sm text-ink-500">{{ __('Your gift supports :v1.', ['v1' => $donation->event->title]) }}</p>
                @endif
                <p class="mt-3 text-xs text-ink-500">{{ __('Reference: :v1', ['v1' => $donation->external_reference]) }}</p>
                <a href="{{ route('home') }}" class="btn btn-primary mt-8" wire:navigate>{{ __('Back to the homepage') }}</a>
            @elseif ($status === DonationStatus::Pending)
                <p role="status" class="mt-4 text-sm leading-relaxed text-ink-500">
                    {{ __('We have not received confirmation of this payment yet. If you completed it, you will get an emailed receipt shortly. If you cancelled, you can try again.') }}
                </p>
                <a href="{{ $retryUrl }}" class="btn btn-primary mt-8">{{ __('Try again') }}</a>
            @else
                <p role="status" class="mt-4 text-sm leading-relaxed text-ink-500">
                    {{ __('This payment could not be completed or confirmed. Please try again. If money has left your account, contact us and quote the reference so we can sort it out.') }}
                </p>
                @if ($donation)
                    <p class="mt-3 text-xs text-ink-500">{{ __('Reference: :v1', ['v1' => $donation->external_reference]) }}</p>
                @endif
                <div class="mt-8 flex flex-wrap justify-center gap-3">
                    <a href="{{ $retryUrl }}" class="btn btn-primary">{{ __('Try again') }}</a>
                    <a href="{{ route('contact', ['subject' => 'donation']) }}" class="btn btn-ghost" wire:navigate>{{ __('Contact the foundation') }}</a>
                </div>
            @endif
        </div>
    </section>
</x-layouts::site>
