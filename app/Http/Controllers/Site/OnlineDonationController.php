<?php

namespace App\Http\Controllers\Site;

use App\Enums\DonationStatus;
use App\Http\Controllers\Controller;
use App\Models\Donation;
use App\Services\PaystackService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Where Paystack sends donors back after paying (callback) and where it posts
 * payment events (webhook). Both confirm through PaystackService so a gift is
 * marked received, and receipted, once.
 */
class OnlineDonationController extends Controller
{
    /**
     * The donor's browser returns here with ?reference=… Never trust the redirect itself:
     * the transaction is confirmed with Paystack's Verify endpoint first.
     */
    public function callback(Request $request, PaystackService $paystack): View
    {
        abort_unless(PaystackService::isEnabled(), 404);

        $reference = (string) ($request->query('reference') ?: $request->query('trxref'));

        $donation = $reference === '' ? null : Donation::query()
            ->anyStatus()
            ->with(['event', 'sponsorship.beneficiary'])
            ->where('external_reference', $reference)
            ->first();

        if ($donation && $donation->status !== DonationStatus::Succeeded && ($transaction = $paystack->verify($reference))) {
            $donation = $paystack->completeFromTransaction($transaction) ?? $donation;
        }

        return view('site.donate-result', [
            'donation' => $donation,
            'status' => $donation?->status ?? DonationStatus::Failed,
            'sponsorship' => $donation?->sponsorship()->with('beneficiary')->first(),
            'retryUrl' => $donation?->sponsorship?->manageUrl()
                ?? route('donate', array_filter(['event' => $donation?->event?->slug])).'#give-online',
        ]);
    }

    /**
     * Paystack webhook. Only signed requests are processed; anything else gets 401.
     * Unknown events are acknowledged and ignored so Paystack stops retrying them.
     */
    public function webhook(Request $request, PaystackService $paystack): Response
    {
        if (! PaystackService::isEnabled() || ! $paystack->hasValidSignature($request->getContent(), $request->header('x-paystack-signature'))) {
            return response('Invalid signature.', 401);
        }

        $payload = json_decode($request->getContent(), true);

        if (is_array($payload) && ($payload['event'] ?? null) === 'charge.success' && is_array($payload['data'] ?? null)) {
            $paystack->completeFromTransaction($payload['data']);
        }

        return response('OK', 200);
    }
}
