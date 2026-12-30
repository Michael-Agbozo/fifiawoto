<?php

use App\Enums\DonationStatus;
use App\Enums\SponsorshipStatus;
use App\Livewire\Site\SponsorshipCheckout;
use App\Mail\ContactFormReceived;
use App\Mail\DonationReceipt;
use App\Mail\SponsorshipActivated;
use App\Mail\SponsorshipPaymentFailed;
use App\Mail\SponsorshipReminder;
use App\Models\Beneficiary;
use App\Models\Donation;
use App\Models\Sponsorship;
use App\Models\User;
use App\Services\PaystackService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'app.currency' => 'GHS',
        'services.paystack.secret_key' => 'sk_test_sponsorships',
        'services.paystack.currency' => 'GHS',
    ]);
    Http::preventStrayRequests();
    Mail::fake();
});

function payableChild(): Beneficiary
{
    return Beneficiary::factory()->active()->create([
        'date_of_birth' => today()->subYears(9),
        'public_display_name' => 'Ama',
        'public_story' => 'Story.',
        'public_community_story' => 'Community.',
        'public_country_story' => 'Country.',
        'public_country' => 'Ghana',
        'public_photo_path' => 'sponsorship/approved.jpg',
        'guardian_consent_at' => now(),
        'guardian_consent_reference' => 'Record',
        'sponsorship_published' => true,
    ]);
}

function pledge(array $attributes = []): Sponsorship
{
    return Sponsorship::factory()->create($attributes + ['beneficiary_id' => payableChild()->id, 'currency' => 'GHS']);
}

/** An active pledge due today with a saved card. */
function autopayPledge(array $attributes = []): Sponsorship
{
    return pledge($attributes + [
        'status' => SponsorshipStatus::Active,
        'started_on' => today()->toDateString(),
        'next_due_on' => today()->toDateString(),
        'autopay_authorization' => 'AUTH_saved',
        'autopay_email' => 'payer@example.test',
        'autopay_card' => 'Visa ending 4081',
    ]);
}

function onlinePayment(Sponsorship $sponsorship, array $attributes = []): Donation
{
    return Donation::factory()->pending()->create($attributes + [
        'sponsorship_id' => $sponsorship->id,
        'months_covered' => 1,
        'donor_email' => $sponsorship->sponsor_email,
        'amount_cents' => $sponsorship->monthly_amount_cents,
        'currency' => 'GHS',
        'external_reference' => PaystackService::newReference(),
    ]);
}

function paidTransaction(Donation $donation, array $overrides = []): array
{
    return $overrides + [
        'status' => 'success',
        'reference' => $donation->external_reference,
        'amount' => $donation->amount_cents,
        'currency' => 'GHS',
        'channel' => 'card',
        'authorization' => ['authorization_code' => 'AUTH_new', 'reusable' => true, 'channel' => 'card', 'brand' => 'visa', 'last4' => '4081'],
    ];
}

function fakeCharge(string $status = 'success'): void
{
    Http::fake(['*/transaction/charge_authorization' => fn (Request $request) => Http::response(['status' => true, 'data' => [
        'status' => $status,
        'reference' => $request['reference'],
        'amount' => $request['amount'],
        'currency' => $request['currency'],
        'channel' => 'card',
    ]])]);
}

function checkoutToReview(Beneficiary $child)
{
    return Livewire::test(SponsorshipCheckout::class, ['profile' => $child->public_sponsorship_id])
        ->set('firstName', 'Akua')->set('lastName', 'Donor')->set('email', 'akua@example.test')->set('country', 'Ghana')
        ->set('monthlyAmount', '50')->set('addGift', true)->set('giftAmount', '30')
        ->call('review')->set('consent', true)
        ->tap(fn () => test()->travel(5)->seconds());
}

it('sends a new sponsor to Paystack for the first month plus their gift', function () {
    Http::fake(['*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc']])]);

    checkoutToReview(payableChild())->assertSee('Continue to secure payment')
        ->set('autopay', true)->call('submit')->assertRedirect('https://checkout.paystack.com/abc');

    $donation = Donation::query()->anyStatus()->sole();
    expect($donation->amount_cents)->toBe(8000)
        ->and($donation->status)->toBe(DonationStatus::Pending)
        ->and($donation->autopay_consent)->toBeTrue()
        ->and($donation->sponsorship->status)->toBe(SponsorshipStatus::Pending);
});

it('keeps the request and offers a retry when Paystack is down', function () {
    Http::fake(['*/transaction/initialize' => Http::response([], 500)]);

    checkoutToReview(payableChild())->call('submit')->assertNoRedirect()->assertSee('Try payment again');

    expect(Sponsorship::query()->sole()->status)->toBe(SponsorshipStatus::Pending)
        ->and(Donation::query()->anyStatus()->sole()->status)->toBe(DonationStatus::Failed);
});

it('only takes a pledge when the site and Paystack currencies differ', function () {
    config(['app.currency' => 'USD']);

    checkoutToReview(payableChild())->assertSee('Submit sponsorship request')->call('submit')->assertSee('No payment has been taken');

    expect(Donation::query()->anyStatus()->count())->toBe(0);
});

it('activates the sponsorship once and saves the card only with consent', function (bool $consent) {
    $sponsorship = pledge();
    $donation = onlinePayment($sponsorship, ['autopay_consent' => $consent]);

    app(PaystackService::class)->completeFromTransaction(paidTransaction($donation));
    app(PaystackService::class)->completeFromTransaction(paidTransaction($donation));

    $sponsorship->refresh();
    expect($sponsorship->status)->toBe(SponsorshipStatus::Active)
        ->and($sponsorship->next_due_on->toDateString())->toBe(today()->addMonthNoOverflow()->toDateString())
        ->and($sponsorship->hasAutopay())->toBe($consent);
    Mail::assertQueued(SponsorshipActivated::class, 1);
    Mail::assertQueued(DonationReceipt::class, 1);
    Mail::assertQueued(ContactFormReceived::class, 1);
})->with([true, false]);

it('stores the card token encrypted and never for Mobile Money', function () {
    $card = pledge();
    app(PaystackService::class)->completeFromTransaction(paidTransaction(onlinePayment($card, ['autopay_consent' => true])));
    $momo = pledge();
    app(PaystackService::class)->completeFromTransaction(paidTransaction(onlinePayment($momo, ['autopay_consent' => true]), [
        'channel' => 'mobile_money',
        'authorization' => ['authorization_code' => 'AUTH_momo', 'reusable' => false, 'channel' => 'mobile_money'],
    ]));

    expect(DB::table('sponsorships')->where('id', $card->id)->value('autopay_authorization'))->not->toContain('AUTH_new')
        ->and($card->fresh()->autopay_authorization)->toBe('AUTH_new')
        ->and($card->fresh()->toArray())->not->toHaveKey('autopay_authorization')
        ->and($momo->fresh()->status)->toBe(SponsorshipStatus::Active)
        ->and($momo->fresh()->hasAutopay())->toBeFalse();
});

it('records the money but does not activate a second sponsor for the same child', function () {
    $first = pledge();
    $second = pledge(['beneficiary_id' => $first->beneficiary_id]);
    $payments = [onlinePayment($first), onlinePayment($second, ['autopay_consent' => true])];

    foreach ($payments as $payment) {
        app(PaystackService::class)->completeFromTransaction(paidTransaction($payment));
    }

    expect($first->fresh()->status)->toBe(SponsorshipStatus::Active)
        ->and($second->fresh()->status)->toBe(SponsorshipStatus::Pending)
        ->and($second->fresh()->hasAutopay())->toBeFalse()
        ->and($payments[1]->fresh()->status)->toBe(DonationStatus::Succeeded);
    Mail::assertQueued(ContactFormReceived::class, fn ($mail) => $mail->subjectLine === 'Sponsorship payment needs your attention');
});

it('charges a due card once and moves the due date on', function () {
    fakeCharge();
    $sponsorship = autopayPledge();

    $this->artisan('sponsorships:charge-due')->assertSuccessful();
    $this->artisan('sponsorships:charge-due')->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['authorization_code'] === 'AUTH_saved'
        && $request['email'] === 'payer@example.test' && $request['amount'] === 5000);
    expect($sponsorship->fresh()->next_due_on->toDateString())->toBe(today()->addMonthNoOverflow()->toDateString());
    Mail::assertQueued(DonationReceipt::class, 1);
});

it('does not charge a card that is not due, ended, or was charged recently', function (array $attributes) {
    autopayPledge($attributes);

    $this->artisan('sponsorships:charge-due')->assertSuccessful();

    Http::assertNothingSent();
})->with([
    'not due' => fn () => ['next_due_on' => today()->addDay()->toDateString()],
    'ended' => fn () => ['status' => SponsorshipStatus::Ended],
    'months behind but just charged' => fn () => ['next_due_on' => today()->subMonths(3)->toDateString(), 'autopay_last_charged_on' => today()->subDays(2)->toDateString()],
]);

it('retries a declined card three times, then switches automatic payments off', function () {
    fakeCharge('failed');
    $sponsorship = autopayPledge();

    foreach (range(1, 8) as $day) {
        $this->artisan('sponsorships:charge-due')->assertSuccessful();
        $this->travel(1)->days();
    }

    Http::assertSentCount(3);
    expect($sponsorship->fresh()->hasAutopay())->toBeFalse()
        ->and($sponsorship->fresh()->status)->toBe(SponsorshipStatus::Active)
        ->and(Donation::query()->count())->toBe(0);
    Mail::assertQueued(SponsorshipPaymentFailed::class, 2);
    Mail::assertQueued(SponsorshipPaymentFailed::class, fn ($mail) => $mail->isFinal);
});

it('checks an unconfirmed charge before trying again, so nobody pays twice', function () {
    $sponsorship = autopayPledge();
    Http::fake([
        '*/transaction/charge_authorization' => Http::response([], 504),
        '*/transaction/verify/*' => fn (Request $request) => Http::response(['status' => true, 'data' => paidTransaction(Donation::query()->anyStatus()->sole())]),
    ]);

    $this->artisan('sponsorships:charge-due')->assertSuccessful();
    expect(Donation::query()->anyStatus()->sole()->status)->toBe(DonationStatus::Pending);
    Mail::assertNothingQueued();

    $this->travel(3)->days();
    $this->artisan('sponsorships:charge-due')->assertSuccessful();

    expect(Donation::query()->anyStatus()->sole()->status)->toBe(DonationStatus::Succeeded)
        ->and($sponsorship->fresh()->autopay_attempts)->toBe(0);
    Http::assertSentCount(2);
});

it('switches automatic payments off when staff change the amount or end the sponsorship', function (array $change) {
    $sponsorship = autopayPledge();

    $sponsorship->update($change);

    expect($sponsorship->fresh()->hasAutopay())->toBeFalse();
})->with([
    'amount' => [['monthly_amount_cents' => 9000]],
    'ended' => [['status' => SponsorshipStatus::Ended]],
]);

it('lets a sponsor pay or stop automatic payments from their signed link only', function () {
    Http::fake(['*/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/xyz']])]);
    $sponsorship = autopayPledge();

    $this->get(route('sponsorship.manage', $sponsorship))->assertForbidden();
    $this->post(route('sponsorship.autopay.stop', $sponsorship))->assertForbidden();
    $this->get($sponsorship->manageUrl())->assertOk()->assertSee('Visa ending 4081')->assertDontSee('AUTH_saved');

    $this->post(URL::signedRoute('sponsorship.pay', $sponsorship))->assertRedirect('https://checkout.paystack.com/xyz');
    expect(Donation::query()->anyStatus()->sole()->autopay_consent)->toBeFalse();

    $this->post(URL::signedRoute('sponsorship.autopay.stop', $sponsorship))->assertRedirect($sponsorship->manageUrl());
    expect($sponsorship->fresh()->hasAutopay())->toBeFalse()
        ->and($sponsorship->fresh()->status)->toBe(SponsorshipStatus::Active);
});

it('refuses online payment for a declined request', function () {
    $sponsorship = pledge(['status' => SponsorshipStatus::Declined]);

    $this->post(URL::signedRoute('sponsorship.pay', $sponsorship))->assertRedirect($sponsorship->manageUrl());

    Http::assertNothingSent();
});

it('shows the sponsorship on the payment result page', function () {
    $sponsorship = pledge();
    $donation = onlinePayment($sponsorship, ['autopay_consent' => true]);
    Http::fake(['*/transaction/verify/*' => Http::response(['status' => true, 'data' => paidTransaction($donation)])]);

    $this->get(route('donate.callback', ['reference' => $donation->external_reference]))
        ->assertOk()->assertSee('Your sponsorship of Ama is active.')->assertSee('charged automatically from');
});

it('renders each payment email for its situation', function () {
    $autopay = autopayPledge(['next_due_on' => today()->addDays(2)->toDateString()])->load('beneficiary');
    $manual = pledge(['status' => SponsorshipStatus::Active, 'started_on' => today(), 'next_due_on' => today()->addDays(2)])->load('beneficiary');

    (new SponsorshipReminder($autopay))->assertSeeInHtml("We'll charge your Visa ending 4081", false);
    (new SponsorshipReminder($manual))->assertSeeInHtml('Pay online');
    (new SponsorshipActivated($autopay))->assertSeeInHtml('automatically each month');
    (new SponsorshipPaymentFailed($autopay, true))->assertSeeInHtml('switched off automatic payments');
});

it('lets staff with permission stop automatic payments', function () {
    $sponsorship = autopayPledge();

    $this->actingAs(User::factory()->superAdmin()->create());
    Livewire::test('admin.sponsorships')->assertSee('Stop automatic payments')->call('stopAutopay', $sponsorship->id);

    expect($sponsorship->fresh()->hasAutopay())->toBeFalse();
});
