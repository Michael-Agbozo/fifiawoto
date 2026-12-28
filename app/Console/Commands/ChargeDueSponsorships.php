<?php

namespace App\Console\Commands;

use App\Models\Sponsorship;
use App\Services\PaystackService;
use App\Services\SponsorshipBillingService;
use Illuminate\Console\Command;
use Throwable;

class ChargeDueSponsorships extends Command
{
    protected $signature = 'sponsorships:charge-due';

    protected $description = 'Charge the saved cards of sponsors on automatic payments whose monthly pledge is due';

    public function handle(SponsorshipBillingService $billing): int
    {
        if (! PaystackService::isEnabled()) {
            $this->info('Paystack is not configured (PAYSTACK_SECRET_KEY is empty) — skipping.');

            return self::SUCCESS;
        }

        $paid = 0;
        $failed = 0;

        Sponsorship::query()->autopayDue()->eachById(function (Sponsorship $sponsorship) use ($billing, &$paid, &$failed): void {
            try {
                $result = $billing->chargeDue($sponsorship);
            } catch (Throwable $exception) {
                // One bad record must not stop the other sponsors being charged.
                report($exception);
                $result = false;
            }

            $paid += $result === true ? 1 : 0;
            $failed += $result === false ? 1 : 0;
        });

        $this->info("Charged {$paid} sponsor(s), {$failed} failed.");

        return self::SUCCESS;
    }
}
