<?php

use App\Enums\DonationStatus;
use App\Enums\PaymentMethod;
use App\Mail\DonationReceipt;
use App\Models\Donation;
use App\Models\Event;
use App\Services\ImpactMetricService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

const PAYSTACK_TEST_SECRET = 'sk_test_fifiawoto_secret';

beforeEach(function () {
    config([
        'app.currency' => 'GHS',
        'services.paystack.secret_key' => PAYSTACK_TEST_SECRET,
        'services.paystack.currency' => 'GHS',
    ]);
    Http::preventStrayRequests();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paystackTransaction(Donation $donation, array $overrides = []): array
{
    return array_merge([
        'status' => 'success',
        'reference' => $donation->external_reference,
        'amount' => $donation->amount_cents,
        'currency' => $donation->currency,
        'channel' => 'card',
        'paid_at' => '2026-12-05T10:15:02.000Z',
    ], $overrides);
}

function fakePaystackVerify(Donation $donation, array $overrides = []): void
{
    Http::fake([
        'api.paystack.co/transaction/verify/'.$donation->external_reference => Http::response([
            'status' => true,
            'message' => 'Verification successful',
            'data' => paystackTransaction($donation, $overrides),
        ]),
    ]);
}

function signedWebhook(array $payload, string $secret = PAYSTACK_TEST_SECRET): array
{
    $body = json_encode($payload);

    return [$body, ['x-paystack-signature' => hash_hmac('sha512', $body, $secret), 'Content-Type' => 'application/json']];
}

it('hides the online form when no Paystack secret key is set', function () {
    config(['services.paystack.secret_key' => null]);

    $this->get(route('donate'))
        ->assertOk()
        ->assertDontSee('Give online')
        ->assertSee('Card / online');
});

it('shows the online form when Paystack is configured', function () {
    $this->get(route('donate'))
        ->assertOk()
        ->assertSee('Give online')
        ->assertDontSee('Get notified when it\'s live');
});

it('creates a pending donation and redirects to the Paystack checkout', function () {
    $event = Event::factory()->create(['slug' => 'back-to-school']);

    Http::fake([
        'api.paystack.co/transaction/initialize' => Http::response([
            'status' => true,
            'message' => 'Authorization URL created',
            'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'access_code' => 'abc123', 'reference' => 'ignored'],
        ]),
    ]);

    Livewire::withQueryParams(['event' => 'back-to-school'])
        ->test('site.online-donation-form')
        ->assertSet('event_id', $event->id)
        ->set('amount', '150')
        ->set('donor_name', 'Ama Mensah')
        ->set('donor_email', 'ama@example.test')
        ->set('consent', true)
        ->tap(fn () => $this->travel(5)->seconds())
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect('https://checkout.paystack.com/abc123');

    $donation = Donation::query()->anyStatus()->sole();

    expect($donation->status)->toBe(DonationStatus::Pending)
        ->and($donation->amount_cents)->toBe(15000)
        ->and($donation->currency)->toBe('GHS')
        ->and($donation->event_id)->toBe($event->id);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.paystack.co/transaction/initialize'
        && $request->hasHeader('Authorization', 'Bearer '.PAYSTACK_TEST_SECRET)
        && $request['amount'] === 15000
        && $request['currency'] === 'GHS'
        && $request['reference'] === $donation->external_reference
        && $request['callback_url'] === route('donate.callback')
        && $request['metadata']['donation_id'] === $donation->id);
});

it('rejects online gifts below the minimum amount', function () {
    Livewire::test('site.online-donation-form')
        ->set('amount', '2')
        ->set('donor_name', 'Ama Mensah')
        ->set('donor_email', 'ama@example.test')
        ->set('consent', true)
        ->tap(fn () => $this->travel(5)->seconds())
        ->call('submit')
        ->assertHasErrors(['amount']);

    expect(Donation::query()->anyStatus()->count())->toBe(0);
});

it('marks the gift paid once on callback and emails one receipt', function () {
    Mail::fake();
    $donation = Donation::factory()->pending()->create(['amount_cents' => 15000]);
    fakePaystackVerify($donation, ['channel' => 'mobile_money']);

    $this->get(route('donate.callback', ['reference' => $donation->external_reference]))
        ->assertOk()
        ->assertSee('Thank you for your gift');
    $this->get(route('donate.callback', ['reference' => $donation->external_reference]))
        ->assertOk()
        ->assertSee('Thank you for your gift');

    $donation->refresh();
    expect($donation->status)->toBe(DonationStatus::Succeeded)
        ->and($donation->payment_method)->toBe(PaymentMethod::MobileMoney->value)
        ->and($donation->paid_at)->not->toBeNull();

    Mail::assertQueuedCount(1);
    Mail::assertQueued(DonationReceipt::class, fn (DonationReceipt $mail) => $mail->donation->is($donation));
});

it('rejects a callback whose paid amount does not match the donation', function () {
    Mail::fake();
    $donation = Donation::factory()->pending()->create(['amount_cents' => 15000]);
    fakePaystackVerify($donation, ['amount' => 500]);

    $this->get(route('donate.callback', ['reference' => $donation->external_reference]))
        ->assertOk()
        ->assertSee('Your payment did not go through')
        ->assertSee('Try again');

    expect($donation->refresh()->status)->toBe(DonationStatus::Failed);
    Mail::assertNothingQueued();
});

it('rejects a callback whose currency does not match the donation', function () {
    Mail::fake();
    $donation = Donation::factory()->pending()->create();
    fakePaystackVerify($donation, ['currency' => 'NGN']);

    $this->get(route('donate.callback', ['reference' => $donation->external_reference]))->assertOk();

    expect($donation->refresh()->status)->toBe(DonationStatus::Failed);
    Mail::assertNothingQueued();
});

it('leaves an abandoned payment pending and offers a retry', function () {
    $donation = Donation::factory()->pending()->create();
    fakePaystackVerify($donation, ['status' => 'abandoned']);

    $this->get(route('donate.callback', ['reference' => $donation->external_reference]))
        ->assertOk()
        ->assertSee('We are confirming your payment')
        ->assertSee('Try again');

    expect($donation->refresh()->status)->toBe(DonationStatus::Pending);
});

it('refuses webhooks with a bad signature', function () {
    Mail::fake();
    $donation = Donation::factory()->pending()->create();
    [$body] = signedWebhook(['event' => 'charge.success', 'data' => paystackTransaction($donation)]);
    [, $headers] = signedWebhook(['event' => 'charge.success', 'data' => paystackTransaction($donation)], 'sk_test_wrong');

    $this->call('POST', route('webhooks.paystack'), server: $this->transformHeadersToServerVars($headers), content: $body)
        ->assertUnauthorized();

    expect($donation->refresh()->status)->toBe(DonationStatus::Pending);
    Mail::assertNothingQueued();
});

it('marks the gift paid from a signed charge.success webhook, only once', function () {
    Mail::fake();
    $donation = Donation::factory()->pending()->create();
    [$body, $headers] = signedWebhook(['event' => 'charge.success', 'data' => paystackTransaction($donation)]);

    $this->call('POST', route('webhooks.paystack'), server: $this->transformHeadersToServerVars($headers), content: $body)->assertOk();
    $this->call('POST', route('webhooks.paystack'), server: $this->transformHeadersToServerVars($headers), content: $body)->assertOk();

    expect($donation->refresh()->status)->toBe(DonationStatus::Succeeded)
        ->and($donation->payment_method)->toBe(PaymentMethod::Card->value);
    Mail::assertQueuedCount(1);
});

it('acknowledges and ignores other webhook events', function () {
    $donation = Donation::factory()->pending()->create();
    [$body, $headers] = signedWebhook(['event' => 'refund.processed', 'data' => paystackTransaction($donation)]);

    $this->call('POST', route('webhooks.paystack'), server: $this->transformHeadersToServerVars($headers), content: $body)->assertOk();

    expect($donation->refresh()->status)->toBe(DonationStatus::Pending);
});

it('leaves pending and failed gifts out of totals and event progress', function () {
    $event = Event::factory()->create(['goal_cents' => 100000]);
    Donation::factory()->for($event)->create(['amount_cents' => 10000, 'currency' => 'GHS']);
    Donation::factory()->for($event)->pending()->create(['amount_cents' => 20000]);
    Donation::factory()->for($event)->failed()->create(['amount_cents' => 40000]);

    expect($event->raisedCents())->toBe(10000)
        ->and(app(ImpactMetricService::class)->totalDonationsCents())->toBe(10000)
        ->and(Donation::query()->count())->toBe(1)
        ->and(Donation::query()->anyStatus()->count())->toBe(3);
});
