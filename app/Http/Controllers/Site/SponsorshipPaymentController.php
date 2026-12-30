<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Sponsorship;
use App\Services\SponsorshipBillingService;
use App\Support\Audit;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The sponsor's own page, reached by a signed link in their emails: pay a month
 * online, or switch automatic payments on or off. GET never changes anything.
 */
class SponsorshipPaymentController extends Controller
{
    public function show(Sponsorship $sponsorship): View
    {
        return view('site.sponsorship-manage', [
            'sponsorship' => $sponsorship->load('beneficiary'),
            'canPay' => SponsorshipBillingService::canPayOnline($sponsorship),
            'amountCents' => SponsorshipBillingService::nextAmountCents($sponsorship),
        ]);
    }

    public function pay(Request $request, Sponsorship $sponsorship, SponsorshipBillingService $billing): RedirectResponse
    {
        if (! SponsorshipBillingService::canPayOnline($sponsorship)) {
            return redirect()->to($sponsorship->manageUrl());
        }

        try {
            return redirect()->away($billing->startPayment($sponsorship, $request->boolean('autopay')));
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->to($sponsorship->manageUrl())
                ->with('payment_error', __('We could not reach the payment provider. Please try again in a moment.'));
        }
    }

    public function stopAutopay(Sponsorship $sponsorship): RedirectResponse
    {
        if ($sponsorship->hasAutopay()) {
            $sponsorship->clearAutopay();
            Audit::record('sponsorship.autopay_stopped', "{$sponsorship->sponsor_name} switched off automatic payments.", $sponsorship);
        }

        return redirect()->to($sponsorship->manageUrl())->with('autopay_stopped', true);
    }
}
