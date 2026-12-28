<?php

namespace App\Services;

use App\Enums\DonationStatus;
use App\Enums\PaymentMethod;
use App\Mail\DonationReceipt;
use App\Models\Donation;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Online donations through Paystack: starting a payment, confirming it and
 * marking the gift as received. The callback and the webhook both go through
 * completeFromTransaction(), so a gift is marked (and receipted) exactly once.
 */
class PaystackService
{
    public static function isEnabled(): bool
    {
        return filled(config('services.paystack.secret_key'));
    }

    public static function currency(): string
    {
        return (string) config('services.paystack.currency', 'GHS');
    }

    /**
     * A unique reference for a new online gift, stored in donations.external_reference.
     */
    public static function newReference(): string
    {
        return 'FDN-'.Str::upper(Str::random(16));
    }

    /**
     * Start a payment for a pending donation and return the Paystack checkout URL.
     *
     * @throws RuntimeException when Paystack is unreachable or refuses the request
     */
    public function initialize(Donation $donation, string $callbackUrl): string
    {
        $response = $this->client()->post('/transaction/initialize', [
            'email' => $donation->donor_email,
            'amount' => $donation->amount_cents,
            'currency' => $donation->currency,
            'reference' => $donation->external_reference,
            'callback_url' => $callbackUrl,
            'metadata' => [
                'donation_id' => $donation->id,
                'event_id' => $donation->event_id,
            ],
        ]);

        $url = $response->json('data.authorization_url');

        if (! $response->successful() || $response->json('status') !== true || ! is_string($url)) {
            Log::warning('Paystack initialize failed.', [
                'donation_id' => $donation->id,
                'http_status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            throw new RuntimeException('Paystack could not start the payment.');
        }

        return $url;
    }

    /**
     * Fetch a transaction from Paystack's Verify endpoint.
     *
     * @return array<string, mixed>|null the transaction data, or null if it could not be fetched
     */
    public function verify(string $reference): ?array
    {
        try {
            $response = $this->client()->get('/transaction/verify/'.rawurlencode($reference));
        } catch (Throwable $exception) {
            Log::warning('Paystack verify request failed.', ['reference' => $reference, 'error' => $exception->getMessage()]);

            return null;
        }

        $data = $response->json('data');

        return $response->successful() && $response->json('status') === true && is_array($data) ? $data : null;
    }

    /**
     * Charge a saved card for a pending donation, with nobody at a checkout page.
     *
     * @return array<string, mixed>|null the transaction data, or null if the outcome is unknown
     */
    public function chargeAuthorization(Donation $donation, string $authorizationCode): ?array
    {
        try {
            $response = $this->client()->timeout(30)->post('/transaction/charge_authorization', [
                'email' => $donation->donor_email,
                'amount' => $donation->amount_cents,
                'currency' => $donation->currency,
                'authorization_code' => $authorizationCode,
                'reference' => $donation->external_reference,
                'metadata' => [
                    'donation_id' => $donation->id,
                    'sponsorship_id' => $donation->sponsorship_id,
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Paystack saved-card charge request failed.', ['donation_id' => $donation->id, 'error' => $exception->getMessage()]);

            return null;
        }

        $data = $response->json('data');

        if (! $response->successful() || $response->json('status') !== true || ! is_array($data)) {
            Log::warning('Paystack saved-card charge was refused.', [
                'donation_id' => $donation->id,
                'http_status' => $response->status(),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        return $data;
    }

    /**
     * Check a webhook's x-paystack-signature: an HMAC SHA512 of the raw body keyed with the secret key.
     */
    public function hasValidSignature(string $rawBody, ?string $signature): bool
    {
        $secret = (string) config('services.paystack.secret_key');

        if ($secret === '' || blank($signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $rawBody, $secret), strtolower($signature));
    }

    /**
     * Apply a Paystack transaction to the matching donation. Marks it completed only when the
     * transaction succeeded and the amount, currency and reference all match what was stored;
     * otherwise it is marked failed. Already-completed gifts are left alone, so repeated
     * callbacks/webhooks never send a second receipt.
     *
     * @param  array<string, mixed>  $transaction
     * @return Donation|null the donation, or null if the reference isn't one of ours
     */
    public function completeFromTransaction(array $transaction): ?Donation
    {
        $reference = $transaction['reference'] ?? null;

        if (! is_string($reference) || $reference === '') {
            return null;
        }

        $newlyCompleted = false;
        $sponsorshipOutcome = null;

        $donation = DB::transaction(function () use ($transaction, $reference, &$newlyCompleted, &$sponsorshipOutcome): ?Donation {
            $donation = Donation::query()
                ->anyStatus()
                ->where('external_reference', $reference)
                ->lockForUpdate()
                ->first();

            if ($donation === null || $donation->status === DonationStatus::Succeeded) {
                return $donation;
            }

            if (! $this->matches($donation, $transaction)) {
                if (($transaction['status'] ?? null) === 'success') {
                    Log::warning('Paystack transaction did not match the stored donation.', [
                        'donation_id' => $donation->id,
                        'reference' => $reference,
                    ]);
                }

                // An abandoned/ongoing attempt can still be paid later; only a definite outcome fails it.
                if (in_array($transaction['status'] ?? null, ['success', 'failed', 'reversed'], true)) {
                    $donation->update(['status' => DonationStatus::Failed]);
                }

                return $donation;
            }

            $paidAt = $this->paidAt($transaction);

            $donation->update([
                'status' => DonationStatus::Succeeded,
                'paid_at' => $paidAt,
                'received_at' => $paidAt->toDateString(),
                'payment_method' => ($transaction['channel'] ?? null) === 'mobile_money'
                    ? PaymentMethod::MobileMoney->value
                    : PaymentMethod::Card->value,
            ]);

            if ($donation->sponsorship_id !== null) {
                $sponsorshipOutcome = app(SponsorshipBillingService::class)->applyPayment($donation, $transaction);
            }

            $newlyCompleted = true;

            return $donation;
        });

        if ($newlyCompleted && filled($donation->donor_email)) {
            Mail::queue(new DonationReceipt($donation->fresh('event')));
        }

        if ($newlyCompleted && $donation->sponsorship_id !== null) {
            app(SponsorshipBillingService::class)->notify($donation, $sponsorshipOutcome);
        }

        return $donation;
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    protected function matches(Donation $donation, array $transaction): bool
    {
        return ($transaction['status'] ?? null) === 'success'
            && ($transaction['reference'] ?? null) === $donation->external_reference
            && (int) ($transaction['amount'] ?? -1) === $donation->amount_cents
            && strtoupper((string) ($transaction['currency'] ?? '')) === strtoupper($donation->currency);
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    protected function paidAt(array $transaction): CarbonInterface
    {
        try {
            return filled($transaction['paid_at'] ?? null)
                ? Carbon::parse($transaction['paid_at'])->setTimezone(config('app.timezone'))
                : now();
        } catch (Throwable) {
            return now();
        }
    }

    protected function client(): PendingRequest
    {
        return Http::baseUrl((string) config('services.paystack.base_url', 'https://api.paystack.co'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);
    }
}
