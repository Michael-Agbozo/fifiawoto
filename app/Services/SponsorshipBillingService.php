<?php

namespace App\Services;

use App\Enums\DonationStatus;
use App\Enums\PaymentMethod;
use App\Enums\SponsorshipStatus;
use App\Mail\ContactFormReceived;
use App\Mail\SponsorshipActivated;
use App\Mail\SponsorshipPaymentFailed;
use App\Models\Beneficiary;
use App\Models\Donation;
use App\Models\Sponsorship;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Online sponsorship payments. Every payment is an ordinary donation linked to the pledge,
 * confirmed by PaystackService. A sponsor who agrees to automatic payments has their card
 * charged once per month that falls due.
 */
class SponsorshipBillingService
{
    /** Attempts per due month before automatic payments are switched off. */
    public const MAX_ATTEMPTS = 3;

    public const DAYS_BETWEEN_ATTEMPTS = 3;

    /** Never charge a card twice within this window, even if the pledge has fallen months behind. */
    public const MIN_DAYS_BETWEEN_CHARGES = 20;

    public function __construct(private PaystackService $paystack) {}

    /** A pledge can only be paid online in the currency it was made in and is shown in: amounts are never converted. */
    public static function acceptsCurrency(string $currency): bool
    {
        return PaystackService::isEnabled()
            && strtoupper($currency) === PaystackService::currency()
            && Money::baseCurrency() === PaystackService::currency();
    }

    public static function canPayOnline(Sponsorship $sponsorship): bool
    {
        if (! self::acceptsCurrency($sponsorship->currency) || $sponsorship->beneficiary->trashed()) {
            return false;
        }

        return match ($sponsorship->status) {
            SponsorshipStatus::Active => true,
            SponsorshipStatus::Pending => ! $sponsorship->beneficiary->isSponsored(),
            default => false,
        };
    }

    /** The first payment includes any one-time gift; later ones are the monthly pledge. */
    public static function nextAmountCents(Sponsorship $sponsorship): int
    {
        return $sponsorship->monthly_amount_cents
            + ($sponsorship->payments()->exists() ? 0 : $sponsorship->one_time_gift_cents);
    }

    /**
     * Start a payment and return the Paystack checkout URL.
     *
     * @throws Throwable when Paystack can't be reached
     */
    public function startPayment(Sponsorship $sponsorship, bool $autopay): string
    {
        $donation = $this->createPendingPayment($sponsorship, $sponsorship->sponsor_email, self::nextAmountCents($sponsorship), $autopay);

        try {
            return $this->paystack->initialize($donation, route('donate.callback'));
        } catch (Throwable $exception) {
            $donation->update(['status' => DonationStatus::Failed]);

            throw $exception;
        }
    }

    /**
     * Apply a confirmed payment to its pledge. Runs inside the transaction that marks the
     * donation received; the returned pledge state drives the emails sent after commit.
     *
     * @param  array<string, mixed>  $transaction
     * @return 'activated'|'needs_review'|null
     */
    public function applyPayment(Donation $donation, array $transaction): ?string
    {
        $sponsorship = Sponsorship::query()->lockForUpdate()->find($donation->sponsorship_id);

        if ($sponsorship === null) {
            return null;
        }

        $outcome = null;

        if ($sponsorship->status !== SponsorshipStatus::Active) {
            // Locking the child stops two sponsors who pay at the same moment both being activated.
            $child = Beneficiary::query()->lockForUpdate()->find($sponsorship->beneficiary_id);

            if ($sponsorship->status !== SponsorshipStatus::Pending || $child === null || $child->isSponsored()) {
                return 'needs_review';
            }

            $sponsorship->activate(today());
            $outcome = 'activated';
        }

        if ($donation->external_reference === $sponsorship->autopay_reference) {
            $sponsorship->update([
                'autopay_reference' => null,
                'autopay_attempts' => 0,
                'autopay_next_attempt_on' => null,
                'autopay_last_charged_on' => today(),
            ]);
        }

        if ($donation->autopay_consent) {
            $this->saveCard($sponsorship, $donation, $transaction);
        }

        return $outcome;
    }

    /** Emails that follow a confirmed payment. The donation receipt is sent separately. */
    public function notify(Donation $donation, ?string $outcome): void
    {
        $sponsorship = $donation->sponsorship()->with('beneficiary')->first();

        if ($sponsorship === null || $outcome === null) {
            return;
        }

        $amount = Money::fromCents($donation->amount_cents, 2);

        if ($outcome === 'activated') {
            Audit::record('sponsorship.activated', "{$sponsorship->sponsor_name}'s online payment activated their sponsorship of beneficiary #{$sponsorship->beneficiary_id}.", $sponsorship, [
                'beneficiary_id' => $sponsorship->beneficiary_id,
                'donation_id' => $donation->id,
            ]);
            Mail::to($sponsorship->sponsor_email)->queue(new SponsorshipActivated($sponsorship));
        }

        Mail::to(config('notifications.admin_email'))->queue(new ContactFormReceived(
            $sponsorship->sponsor_name,
            $sponsorship->sponsor_email,
            (string) $sponsorship->sponsor_phone,
            $outcome === 'activated' ? 'Sponsorship paid and active' : 'Sponsorship payment needs your attention',
            $outcome === 'activated'
                ? "{$sponsorship->sponsor_name} paid {$amount} online. Their sponsorship of {$sponsorship->beneficiary->public_display_name} is now active."
                : "{$sponsorship->sponsor_name} paid {$amount} online for {$sponsorship->beneficiary->public_display_name}, but the sponsorship could not be activated: the child already has a sponsor, or the request was closed. Please contact them to choose another child or arrange a refund. Reference: {$donation->external_reference}",
        ));
    }

    /**
     * Charge the saved card for the month that is due.
     *
     * @return bool|null true when paid, false when it failed, null when there was nothing to do or it is unconfirmed
     */
    public function chargeDue(Sponsorship $sponsorship): ?bool
    {
        [$sponsorship, $donation, $isRetry] = $this->claimAttempt($sponsorship) ?? [null, null, false];

        if ($donation === null) {
            return null;
        }

        // An earlier attempt with no known result is looked up first. Charging again with the same
        // reference is safe because Paystack rejects a reference it has already used.
        $transaction = ($isRetry ? $this->paystack->verify($donation->external_reference) : null)
            ?? $this->paystack->chargeAuthorization($donation, $sponsorship->autopay_authorization);

        if ($transaction !== null) {
            $this->paystack->completeFromTransaction($transaction);

            // Nobody is at a checkout page to finish an abandoned automatic charge.
            if (($transaction['status'] ?? null) === 'abandoned') {
                Donation::query()->anyStatus()->whereKey($donation->id)
                    ->where('status', DonationStatus::Pending->value)
                    ->update(['status' => DonationStatus::Failed]);
            }
        }

        $status = Donation::query()->anyStatus()->findOrFail($donation->id)->status;

        if ($status === DonationStatus::Succeeded) {
            return true;
        }

        $sponsorship->refresh();
        $isFinal = $sponsorship->autopay_attempts >= self::MAX_ATTEMPTS;

        if ($isFinal) {
            $sponsorship->clearAutopay();
            Audit::record('sponsorship.autopay_stopped', "Automatic payments for {$sponsorship->sponsor_name} were switched off after repeated failures.", $sponsorship);
        }

        if ($isFinal || ($status === DonationStatus::Failed && $sponsorship->autopay_attempts === 1)) {
            Mail::to($sponsorship->sponsor_email)->queue(new SponsorshipPaymentFailed($sponsorship->load('beneficiary'), $isFinal));
        }

        return $status === DonationStatus::Failed || $isFinal ? false : null;
    }

    /**
     * Reserve this attempt under a lock, so overlapping runs can't both charge the card.
     *
     * @return array{0: Sponsorship, 1: Donation, 2: bool}|null
     */
    private function claimAttempt(Sponsorship $sponsorship): ?array
    {
        return DB::transaction(function () use ($sponsorship): ?array {
            $sponsorship = Sponsorship::query()->autopayDue()->lockForUpdate()->find($sponsorship->id);

            if ($sponsorship === null || ! self::acceptsCurrency($sponsorship->currency)) {
                return null;
            }

            $open = $sponsorship->autopay_reference
                ? $sponsorship->payments()->anyStatus()
                    ->where('external_reference', $sponsorship->autopay_reference)
                    ->where('status', DonationStatus::Pending->value)
                    ->first()
                : null;

            $donation = $open ?? $this->createPendingPayment(
                $sponsorship,
                $sponsorship->autopay_email ?? $sponsorship->sponsor_email,
                $sponsorship->monthly_amount_cents,
            );

            $sponsorship->update([
                'autopay_reference' => $donation->external_reference,
                'autopay_attempts' => $sponsorship->autopay_attempts + 1,
                'autopay_next_attempt_on' => today()->addDays(self::DAYS_BETWEEN_ATTEMPTS),
            ]);

            return [$sponsorship, $donation, $open !== null];
        });
    }

    private function createPendingPayment(Sponsorship $sponsorship, string $email, int $amountCents, bool $autopay = false): Donation
    {
        return Donation::query()->create([
            'sponsorship_id' => $sponsorship->id,
            'months_covered' => 1,
            'donor_name' => $sponsorship->sponsor_name,
            'donor_email' => $email,
            'amount_cents' => $amountCents,
            'currency' => $sponsorship->currency,
            'payment_method' => PaymentMethod::Card->value,
            'external_reference' => PaystackService::newReference(),
            'status' => DonationStatus::Pending,
            'received_at' => today()->toDateString(),
            'notes' => 'Sponsorship of '.$sponsorship->beneficiary->public_display_name,
            'autopay_consent' => $autopay,
        ]);
    }

    /**
     * Only cards Paystack marks reusable can be charged again; Mobile Money can't.
     *
     * @param  array<string, mixed>  $transaction
     */
    private function saveCard(Sponsorship $sponsorship, Donation $donation, array $transaction): void
    {
        $authorization = $transaction['authorization'] ?? null;

        if (! is_array($authorization)
            || ($authorization['reusable'] ?? false) !== true
            || ($authorization['channel'] ?? null) !== 'card'
            || blank($authorization['authorization_code'] ?? null)) {
            return;
        }

        $sponsorship->update([
            'autopay_authorization' => $authorization['authorization_code'],
            'autopay_email' => $donation->donor_email,
            'autopay_card' => trim(ucfirst(trim((string) ($authorization['brand'] ?? 'card'))).' ending '.($authorization['last4'] ?? '')),
            'autopay_reference' => null,
            'autopay_attempts' => 0,
            'autopay_next_attempt_on' => null,
            'autopay_last_charged_on' => today(),
        ]);
    }
}
