<?php

use App\Concerns\DetectsSpamSubmissions;
use App\Enums\DonationStatus;
use App\Enums\PaymentMethod;
use App\Models\Donation;
use App\Models\Event;
use App\Services\PaystackService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Validate;
use Livewire\Component;

new class extends Component
{
    use DetectsSpamSubmissions;

    /** Smallest gift accepted online, in major units. */
    public const MINIMUM_AMOUNT = 5;

    /** Suggested amounts (major units) shown as quick-pick buttons. */
    public const PRESET_AMOUNTS = [50, 100, 200, 500];

    #[Validate]
    public string $amount = '100';

    #[Validate('required|string|max:120')]
    public string $donor_name = '';

    #[Validate('required|email|max:255')]
    public string $donor_email = '';

    #[Validate('nullable|integer')]
    public ?int $event_id = null;

    #[Validate('nullable|string|max:1000')]
    public string $message = '';

    #[Validate('accepted')]
    public bool $consent = false;

    /** Pre-select the campaign from links like /donate?event=slug. */
    public function mount(): void
    {
        $eventSlug = request()->query('event');

        if (is_string($eventSlug)) {
            $this->event_id = Event::query()->published()->where('slug', $eventSlug)->value('id');
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:'.self::MINIMUM_AMOUNT, 'max:100000'],
        ];
    }

    public function chooseAmount(int $amount): void
    {
        $this->amount = (string) $amount;
        $this->resetErrorBag('amount');
    }

    public function submit(PaystackService $paystack): void
    {
        abort_unless(PaystackService::isEnabled(), 404);

        $key = 'public-form:donate:'.(request()->ip() ?? 'anon');

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('rate', __('Too many attempts. Please wait :v1 seconds and try again.', ['v1' => RateLimiter::availableIn($key)]));

            return;
        }

        if ($this->isLikelySpam()) {
            RateLimiter::hit($key, 60);
            $this->addError('rate', __('We could not start the payment. Please try again.'));

            return;
        }

        $data = $this->validate();
        RateLimiter::hit($key, 60);

        $event = $data['event_id'] ? Event::query()->published()->find($data['event_id']) : null;

        $donation = Donation::query()->create([
            'donor_name' => $data['donor_name'],
            'donor_email' => $data['donor_email'],
            'amount_cents' => (int) round(((float) $data['amount']) * 100),
            'currency' => PaystackService::currency(),
            'payment_method' => PaymentMethod::Card->value,
            'external_reference' => PaystackService::newReference(),
            'status' => DonationStatus::Pending,
            'event_id' => $event?->id,
            'received_at' => now()->toDateString(),
            'notes' => filled($data['message']) ? 'Message from donor: '.$data['message'] : null,
        ]);

        try {
            $checkoutUrl = $paystack->initialize($donation, route('donate.callback'));
        } catch (Throwable $exception) {
            report($exception);
            $donation->update(['status' => DonationStatus::Failed]);
            $this->addError('rate', __('We could not reach the payment provider. Please try again in a moment.'));

            return;
        }

        $this->redirect($checkoutUrl);
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function eventOptions(): array
    {
        return Event::query()
            ->published()
            ->where(fn ($query) => $query->upcoming()->orWhere('id', $this->event_id))
            ->orderBy('starts_at')
            ->pluck('title', 'id')
            ->all();
    }
}; ?>

<div id="give-online" class="scroll-mt-28 rounded-3xl bg-surface p-7 shadow-[0_4px_20px_-10px_rgba(0,4,78,0.12)] ring-1 ring-brand-100 sm:p-10">
    <div class="flex items-center gap-3">
        <span class="grid size-11 place-items-center rounded-xl bg-gold-500/10 text-gold-500">
            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2.5" y="6" width="19" height="12" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 10h19"/></svg>
        </span>
        <div>
            <p class="eyebrow">{{ __('Card or Mobile Money') }}</p>
            <h3 class="font-serif text-2xl font-bold text-heading">{{ __('Give online') }}</h3>
        </div>
    </div>
    <p class="mt-4 text-sm leading-relaxed text-ink-500">
        {{ __('Payments are processed securely by Paystack. You will receive an emailed receipt as soon as your gift is confirmed.') }}
    </p>

    <form wire:submit="submit" class="mt-6 space-y-5">
        @include('components.site.partials.honeypot')
        @error('rate')
            <div role="alert" class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</div>
        @enderror

        <fieldset>
            <legend class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">{{ __('Amount (:v1)', ['v1' => \App\Services\PaystackService::currency()]) }}</legend>
            <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                @foreach ($this::PRESET_AMOUNTS as $preset)
                    <button type="button" wire:click="chooseAmount({{ $preset }})"
                        @class([
                            'rounded-xl px-3 py-2.5 text-sm font-bold ring-1 transition',
                            'bg-brand-900 text-white ring-brand-900' => (string) $preset === $amount,
                            'bg-cream-50 text-heading ring-brand-200 hover:ring-brand-500' => (string) $preset !== $amount,
                        ])
                        aria-pressed="{{ (string) $preset === $amount ? 'true' : 'false' }}">
                        {{ number_format($preset) }}
                    </button>
                @endforeach
            </div>
            <label for="donate-amount" class="mt-3 block text-xs text-ink-500">{{ __('Or enter another amount (minimum :v1)', ['v1' => $this::MINIMUM_AMOUNT]) }}</label>
            <input id="donate-amount" type="number" inputmode="decimal" step="0.01" min="{{ $this::MINIMUM_AMOUNT }}" wire:model.live.debounce.400ms="amount" required
                class="mt-1 w-full rounded-md border border-brand-200 bg-cream-50 px-3 py-2.5 text-sm text-heading focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500">
            @error('amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </fieldset>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="donate-name" class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">{{ __('Full name') }}</label>
                <input id="donate-name" type="text" wire:model="donor_name" required autocomplete="name"
                    class="mt-2 w-full rounded-md border border-brand-200 bg-cream-50 px-3 py-2.5 text-sm text-heading focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500">
                @error('donor_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="donate-email" class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">{{ __('Email address') }}</label>
                <input id="donate-email" type="email" wire:model="donor_email" required autocomplete="email"
                    class="mt-2 w-full rounded-md border border-brand-200 bg-cream-50 px-3 py-2.5 text-sm text-heading focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500">
                @error('donor_email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        @if ($this->eventOptions)
            <div>
                <label for="donate-event" class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">{{ __('Support a campaign') }} <span class="font-normal normal-case tracking-normal text-brand-500">{{ __('(optional)') }}</span></label>
                <select id="donate-event" wire:model="event_id"
                    class="mt-2 w-full rounded-md border border-brand-200 bg-cream-50 px-3 py-2.5 text-sm text-heading focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500">
                    <option value="">{{ __('Where it is needed most') }}</option>
                    @foreach ($this->eventOptions as $id => $title)
                        <option value="{{ $id }}">{{ $title }}</option>
                    @endforeach
                </select>
            </div>
        @endif

        <div>
            <label for="donate-message" class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">{{ __('Message') }} <span class="font-normal normal-case tracking-normal text-brand-500">{{ __('(optional)') }}</span></label>
            <textarea id="donate-message" wire:model="message" rows="3"
                class="mt-2 w-full rounded-md border border-brand-200 bg-cream-50 px-3 py-2.5 text-sm text-heading focus:border-brand-500 focus:outline-none focus:ring-1 focus:ring-brand-500"></textarea>
            @error('message') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>

        <label class="flex items-start gap-3 text-sm text-heading-soft">
            <input type="checkbox" wire:model="consent" class="mt-1 rounded border-brand-300 text-label focus:ring-brand-500" required>
            <span>{{ __('I agree that the foundation may store my details to process this gift and send me a receipt.') }}</span>
        </label>
        @error('consent') <p class="-mt-3 text-xs text-red-600">{{ $message }}</p> @enderror

        <button type="submit" class="btn btn-primary w-full disabled:opacity-60 sm:w-auto" wire:loading.attr="disabled">
            <span wire:loading.remove wire:target="submit">{{ __('Continue to secure payment') }}</span>
            <span wire:loading wire:target="submit">{{ __('Connecting…') }}</span>
        </button>
    </form>
</div>
