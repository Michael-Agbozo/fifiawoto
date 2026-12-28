<?php

namespace App\Livewire\Site;

use App\Concerns\DetectsSpamSubmissions;
use App\Enums\ContactMessageStatus;
use App\Enums\ContactSubject;
use App\Enums\SponsorshipStatus;
use App\Mail\ContactFormReceived;
use App\Models\Beneficiary;
use App\Models\ContactMessage;
use App\Models\Sponsorship;
use App\Services\SponsorshipBillingService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\SiteAnalytics;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class SponsorshipCheckout extends Component
{
    use DetectsSpamSubmissions;

    #[Locked]
    public string $profile;

    #[Locked]
    public string $step = 'summary';

    #[Locked]
    public string $requestId;

    /** @var array<string, string|int|bool> */
    #[Locked]
    public array $reviewedDetails = [];

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $phone = '';

    public string $address = '';

    public string $addressLine2 = '';

    public string $country = '';

    public string $city = '';

    public string $region = '';

    public string $postalCode = '';

    public string $monthlyAmount = '50';

    public bool $addGift = false;

    public string $giftAmount = '30';

    public bool $consent = false;

    /** Agreement to have the card charged every month. Only offered when paying online. */
    public bool $autopay = false;

    /** Set when the request was saved but Paystack couldn't be reached. */
    #[Locked]
    public ?string $payUrl = null;

    public function mount(string $profile): void
    {
        $this->profile = $profile;
        $this->requestId = (string) Str::uuid();
        $this->child();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $amountRules = ['required', 'string', 'regex:/^\d{1,5}(?:\.\d{1,2})?$/', 'numeric', 'min:1', 'max:10000'];

        return [
            'firstName' => ['required', 'string', 'max:60'],
            'lastName' => ['required', 'string', 'max:60'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:180'],
            'addressLine2' => ['nullable', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:80'],
            'city' => ['nullable', 'string', 'max:80'],
            'region' => ['nullable', 'string', 'max:80'],
            'postalCode' => ['nullable', 'string', 'max:30'],
            'monthlyAmount' => $amountRules,
            'addGift' => ['boolean'],
            'autopay' => ['boolean'],
            'giftAmount' => ['exclude_unless:addGift,true', ...$amountRules],
        ];
    }

    public function review(): void
    {
        if ($this->step === 'complete') {
            return;
        }

        $this->child();
        $this->reviewedDetails = $this->validatedDetails();
        $this->resetErrorBag();
        $this->step = 'review';
    }

    public function edit(): void
    {
        if ($this->step === 'complete') {
            return;
        }

        $this->step = 'summary';
        $this->consent = false;
        $this->autopay = false;
        $this->resetErrorBag();
    }

    public function submit(): void
    {
        if ($this->step === 'complete') {
            return;
        }

        if ($this->child()->isSponsored()) {
            $this->addAlreadySponsoredError();

            return;
        }

        if ($this->step !== 'review') {
            $this->addError('review', __('Please review your details before submitting your request.'));

            return;
        }

        $details = $this->validatedDetails();

        if ($details !== $this->reviewedDetails) {
            $this->step = 'summary';
            $this->addError('review', __('Your details have changed. Please review them again before submitting.'));

            return;
        }

        $this->validate(['consent' => ['accepted']]);
        $rateKey = 'public-form:sponsorship-checkout:'.(request()->ip() ?? 'anon');

        if (RateLimiter::tooManyAttempts($rateKey, 3)) {
            $this->addError('rate', __('Too many requests. Please wait a minute and try again.'));

            return;
        }

        RateLimiter::hit($rateKey, 60);

        if ($this->isLikelySpam()) {
            $this->step = 'complete';

            return;
        }

        $handled = Cache::lock('sponsorship-checkout:'.$this->requestId, 10)->get(function () use ($details): bool {
            $completedKey = 'sponsorship-checkout:completed:'.$this->requestId;

            if (Cache::has($completedKey)) {
                $this->step = 'complete';

                return true;
            }

            $payOnline = SponsorshipBillingService::acceptsCurrency($details['currency']);

            $sponsorship = DB::transaction(function () use ($details, $payOnline): ?Sponsorship {
                $child = Beneficiary::query()->publicSponsorship()->where('public_sponsorship_id', $this->profile)->lockForUpdate()->firstOrFail();

                if ($child->isSponsored()) {
                    return null;
                }

                $messageBody = implode("\n", [
                    $payOnline
                        ? 'Pending sponsorship request — the sponsor was sent to Paystack to pay. You will get another email if the payment goes through.'
                        : 'Pending sponsorship request — no payment taken or subscription created.',
                    'Child: '.$child->public_display_name.' ('.$child->public_sponsorship_id.')',
                    'Monthly pledge: '.$details['currency'].' '.number_format($details['monthly_cents'] / 100, 2, '.', ''),
                    'One-time gift: '.$details['currency'].' '.number_format($details['gift_cents'] / 100, 2, '.', ''),
                    'First-month pledge: '.$details['currency'].' '.number_format(($details['monthly_cents'] + $details['gift_cents']) / 100, 2, '.', ''),
                    'Country: '.$details['country'],
                    'Mailing address (optional): '.$details['address'],
                    'Address line 2: '.$details['addressLine2'],
                    'City: '.$details['city'],
                    'Region/state: '.$details['region'],
                    'Postal code: '.$details['postalCode'],
                ]);
                $name = trim($details['firstName'].' '.$details['lastName']);

                $message = ContactMessage::query()->create([
                    'full_name' => $name,
                    'email' => $details['email'],
                    'phone' => $details['phone'] ?: null,
                    'subject' => ContactSubject::Sponsorship,
                    'message' => $messageBody,
                    'consented_at' => now(),
                    'status' => ContactMessageStatus::New,
                ]);

                $sponsorship = Sponsorship::query()->create([
                    'beneficiary_id' => $child->id,
                    'contact_message_id' => $message->id,
                    'sponsor_name' => $name,
                    'sponsor_email' => $details['email'],
                    'sponsor_phone' => $details['phone'] ?: null,
                    'country' => $details['country'],
                    'mailing_address' => collect([$details['address'], $details['addressLine2'], $details['city'], $details['region'], $details['postalCode']])->filter()->implode(', ') ?: null,
                    'monthly_amount_cents' => $details['monthly_cents'],
                    'one_time_gift_cents' => $details['gift_cents'],
                    'currency' => $details['currency'],
                    'status' => SponsorshipStatus::Pending,
                ]);

                Audit::record('sponsorship.requested', "{$name} asked on the website to sponsor {$child->public_display_name}.", $sponsorship, [
                    'beneficiary_id' => $child->id,
                    'monthly_amount_cents' => $sponsorship->monthly_amount_cents,
                ]);

                Mail::to(config('notifications.admin_email'))->queue(
                    (new ContactFormReceived($name, $details['email'], $details['phone'], 'Sponsorship request', $messageBody))->afterCommit()
                );

                return $sponsorship;
            });

            if ($sponsorship === null) {
                $this->addAlreadySponsoredError();

                return true;
            }

            SiteAnalytics::conversion('sponsorship_request');
            Cache::put($completedKey, true, now()->addDay());
            $this->step = 'complete';

            if ($payOnline) {
                $this->sendToPayment($sponsorship);
            }

            return true;
        });

        if (! $handled) {
            $this->addError('rate', __('Your request is being processed. Please try again shortly.'));
        }
    }

    public function render(): View
    {
        $monthlyCents = $this->amountInCents($this->monthlyAmount);
        $giftCents = $this->addGift ? $this->amountInCents($this->giftAmount) : 0;

        return view('livewire.site.sponsorship-checkout', [
            'child' => $this->child(),
            'monthlyCents' => $monthlyCents,
            'giftCents' => $giftCents,
            'firstMonthCents' => $monthlyCents + $giftCents,
            'currency' => Money::baseCurrency(),
            'payOnline' => SponsorshipBillingService::acceptsCurrency(Money::baseCurrency()),
        ]);
    }

    /** The request is already saved, so if Paystack is down the sponsor can pay later from a link. */
    private function sendToPayment(Sponsorship $sponsorship): void
    {
        try {
            $this->redirect(app(SponsorshipBillingService::class)->startPayment($sponsorship, $this->autopay));
        } catch (Throwable $exception) {
            report($exception);
            $this->payUrl = $sponsorship->manageUrl();
        }
    }

    private function addAlreadySponsoredError(): void
    {
        $this->addError('review', __('This child has just been sponsored. Please choose another child, or contact our team.'));
    }

    private function child(): Beneficiary
    {
        return Beneficiary::query()->publicSponsorship()->where('public_sponsorship_id', $this->profile)->firstOrFail();
    }

    /** @return array<string, string|int|bool> */
    private function validatedDetails(): array
    {
        $details = $this->validate();
        // Chosen on the review step, so it isn't one of the details being reviewed.
        unset($details['autopay']);

        foreach ($details as $field => $value) {
            if (is_string($value)) {
                $details[$field] = trim($value);
            }
        }

        $details['email'] = Str::lower($details['email']);
        $details['monthly_cents'] = $this->amountInCents($details['monthlyAmount']);
        $details['gift_cents'] = $this->addGift ? $this->amountInCents($details['giftAmount']) : 0;
        $details['currency'] = Money::baseCurrency();

        return $details;
    }

    private function amountInCents(string $amount): int
    {
        if (! preg_match('/^\d{1,5}(?:\.\d{1,2})?$/', $amount)) {
            return 0;
        }

        [$major, $minor] = array_pad(explode('.', $amount, 2), 2, '');

        return ((int) $major * 100) + (int) str_pad($minor, 2, '0');
    }
}
