@php
    use App\Enums\SponsorshipStatus;
    use App\Support\Money;
    use Illuminate\Support\Facades\URL;

    $childName = $sponsorship->beneficiary->public_display_name;
    $hasAutopay = $sponsorship->hasAutopay();
@endphp

<x-layouts::site :title="__('Your sponsorship')" :noindex="true">
    <section class="section" aria-labelledby="manage-heading">
        <div class="mx-auto max-w-xl px-4 sm:px-6 lg:px-8">
            <p class="eyebrow">{{ __('Sponsorship') }}</p>
            <h1 id="manage-heading" class="mt-3 font-serif text-3xl text-heading sm:text-4xl">{{ __('Your sponsorship of :v1', ['v1' => $childName]) }}</h1>

            @if (session('autopay_stopped'))
                <p role="status" class="mt-6 rounded-xl border border-brand-100 bg-brand-50 p-4 text-sm text-heading">{{ __('Automatic payments are off. We will not charge your card again. Your sponsorship itself has not changed.') }}</p>
            @endif
            @if (session('payment_error'))
                <p role="alert" class="mt-6 rounded-xl border border-gold-500/40 bg-gold-500/10 p-4 text-sm text-gold-600">{{ session('payment_error') }}</p>
            @endif

            <dl class="mt-8 space-y-4 rounded-2xl border border-cream-300 bg-surface p-6 text-sm text-heading-soft">
                <div class="flex justify-between gap-4"><dt>{{ __('Monthly pledge') }}</dt><dd class="font-semibold tabular-nums text-heading">{{ Money::fromCents($sponsorship->monthly_amount_cents, 2) }}</dd></div>
                @if ($sponsorship->status === SponsorshipStatus::Active && $sponsorship->next_due_on)
                    <div class="flex justify-between gap-4"><dt>{{ __('Next gift due') }}</dt><dd class="font-semibold text-heading">{{ $sponsorship->next_due_on->translatedFormat('F j, Y') }}</dd></div>
                    <div class="flex justify-between gap-4"><dt>{{ __('Automatic payments') }}</dt><dd class="text-right font-semibold text-heading">{{ $hasAutopay ? __('On').' · '.$sponsorship->autopay_card : __('Off') }}</dd></div>
                @endif
            </dl>

            @if ($canPay)
                <form method="POST" action="{{ URL::signedRoute('sponsorship.pay', ['sponsorship' => $sponsorship]) }}" class="mt-8">
                    @csrf
                    <label class="flex cursor-pointer items-start gap-3 text-sm leading-6 text-heading-soft">
                        <input type="checkbox" name="autopay" value="1" class="mt-0.5 size-5 shrink-0 rounded border-brand-200 accent-heading">
                        <span>{{ $hasAutopay ? __('Use this card for my automatic monthly payments from now on.') : __('Charge my card :v1 automatically every month. I can stop at any time.', ['v1' => Money::fromCents($sponsorship->monthly_amount_cents, 2)]) }} {{ __('Mobile Money payments cannot repeat automatically.') }}</span>
                    </label>
                    <button type="submit" class="btn btn-primary btn-lg mt-6 w-full">{{ __('Pay :v1 now', ['v1' => Money::fromCents($amountCents, 2)]) }}</button>
                    <p class="mt-3 text-center text-xs leading-5 text-ink-500">{{ __('This pays for one month. Payments are processed securely by Paystack.') }}</p>
                </form>
            @else
                <p class="mt-8 text-sm leading-relaxed text-ink-500">{{ __('Online payment is not available for this sponsorship right now. Please contact us and we will help you.') }}</p>
                <a href="{{ route('contact') }}" class="btn btn-primary mt-6" wire:navigate>{{ __('Contact the foundation') }}</a>
            @endif

            @if ($hasAutopay)
                <form method="POST" action="{{ URL::signedRoute('sponsorship.autopay.stop', ['sponsorship' => $sponsorship]) }}" class="mt-8 border-t border-cream-300 pt-6 text-center">
                    @csrf
                    <button type="submit" class="text-sm font-semibold text-label underline underline-offset-4">{{ __('Stop automatic payments') }}</button>
                </form>
            @endif
        </div>
    </section>
</x-layouts::site>
