<?php

use App\Enums\UserRole;
use App\Mail\GivingStatementMail;
use App\Models\AuditLog;
use App\Models\Donation;
use App\Models\User;
use App\Services\GivingStatementService;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

it('totals only that year\'s completed gifts for the donor email, ignoring case', function () {
    Donation::factory()->create(['donor_email' => 'Ama@Example.test', 'amount_cents' => 10000, 'currency' => 'GHS', 'received_at' => '2025-03-01']);
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'amount_cents' => 5000, 'currency' => 'GHS', 'received_at' => '2025-12-31']);
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'amount_cents' => 70000, 'currency' => 'GHS', 'received_at' => '2024-12-31']);
    Donation::factory()->pending()->create(['donor_email' => 'ama@example.test', 'amount_cents' => 30000, 'received_at' => '2025-06-01']);
    Donation::factory()->failed()->create(['donor_email' => 'ama@example.test', 'amount_cents' => 40000, 'received_at' => '2025-06-01']);
    Donation::factory()->create(['donor_email' => 'kofi@example.test', 'amount_cents' => 2500, 'currency' => 'GHS', 'received_at' => '2025-05-01']);

    $statements = app(GivingStatementService::class);
    $ama = $statements->donors(2025)->firstWhere('email', 'ama@example.test');

    expect($ama['totals'])->toBe(['GHS' => 15000])
        ->and($ama['gift_count'])->toBe(2)
        ->and($statements->gifts('AMA@example.test', 2025))->toHaveCount(2)
        ->and($statements->donors(2025))->toHaveCount(2);
});

it('downloads a donor\'s statement as a PDF', function () {
    $this->actingAs(User::factory()->superAdmin()->create());
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'received_at' => '2025-03-01']);

    Livewire::test('admin.donations')
        ->call('openStatements')
        ->set('statementYear', 2025)
        ->assertSee('ama@example.test')
        ->call('downloadStatement', 'ama@example.test')
        ->assertFileDownloaded('giving-statement-2025-ama.pdf');
});

it('queues one statement email per donor and audits it', function () {
    Mail::fake();
    $this->actingAs(User::factory()->superAdmin()->create());
    Donation::factory()->count(2)->create(['donor_email' => 'ama@example.test', 'received_at' => '2025-03-01']);
    Donation::factory()->create(['donor_email' => 'KOFI@example.test', 'received_at' => '2025-04-01']);
    Donation::factory()->create(['donor_email' => null, 'received_at' => '2025-04-01']);
    Donation::factory()->create(['donor_email' => 'old@example.test', 'received_at' => '2024-04-01']);

    Livewire::test('admin.donations')
        ->set('statementYear', 2025)
        ->call('emailAllStatements')
        ->assertHasNoErrors();

    Mail::assertQueuedCount(2);
    Mail::assertQueued(GivingStatementMail::class, fn (GivingStatementMail $mail) => $mail->hasTo('ama@example.test') && $mail->year === 2025);
    Mail::assertQueued(GivingStatementMail::class, fn (GivingStatementMail $mail) => $mail->hasTo('kofi@example.test'));
    expect(AuditLog::query()->where('action', 'donation.statements_emailed')->sole()->properties['recipients'])->toBe(2);
});

it('attaches the statement PDF to the email', function () {
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'donor_name' => 'Ama Mensah', 'received_at' => '2025-03-01']);

    $attachment = (new GivingStatementMail('ama@example.test', 'Ama Mensah', 2025))->attachments()[0];
    $pdf = $attachment->attachWith(fn () => null, fn (Closure $data) => $data());

    expect($attachment->as)->toBe('giving-statement-2025-ama.pdf')
        ->and($pdf)->toStartWith('%PDF');
});

it('forbids emailing statements without donations.update', function () {
    Mail::fake();
    $this->actingAs(User::factory()->create(['role' => UserRole::Volunteer, 'permissions' => ['donations.view']]));
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'received_at' => '2025-03-01']);

    Livewire::test('admin.donations')
        ->set('statementYear', 2025)
        ->call('emailAllStatements')
        ->assertForbidden();

    Livewire::test('admin.donations')
        ->set('statementYear', 2025)
        ->call('emailStatement', 'ama@example.test')
        ->assertForbidden();

    Mail::assertNothingQueued();
});

it('keeps roles without donations.view away from statements', function () {
    $this->actingAs(User::factory()->withRole(UserRole::MediaManager)->create());

    $this->get(route('admin.donations.index'))->assertForbidden();
    Livewire::test('admin.donations')->assertForbidden();
});

it('defaults the statement year to one that is offered when all gifts are from this year', function () {
    $this->travelTo('2026-12-06');
    $this->actingAs(User::factory()->superAdmin()->create());
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'received_at' => '2026-03-01']);

    Livewire::test('admin.donations')
        ->assertSet('statementYear', 2026)
        ->call('openStatements')
        ->assertSee('ama@example.test');
});

it('defaults the statement year to last year when it is offered', function () {
    $this->travelTo('2026-12-06');
    $this->actingAs(User::factory()->superAdmin()->create());
    Donation::factory()->create(['donor_email' => 'ama@example.test', 'received_at' => '2025-03-01']);

    Livewire::test('admin.donations')->assertSet('statementYear', 2025);
});
