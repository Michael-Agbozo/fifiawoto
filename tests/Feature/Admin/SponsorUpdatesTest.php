<?php

use App\Enums\SponsorshipStatus;
use App\Enums\SponsorshipUpdateStatus;
use App\Enums\UserRole;
use App\Mail\SponsorUpdate;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Sponsorship;
use App\Models\SponsorshipPhoto;
use App\Models\SponsorshipUpdate;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
    Storage::fake('public');
});

function consentedSponsorship(array $childAttributes = []): Sponsorship
{
    $child = Beneficiary::factory()->active()->create(array_merge([
        'full_name' => 'Ama Serwaa Mensah',
        'public_display_name' => 'Ama S.',
        'guardian_consent_at' => now()->subMonth(),
        'guardian_consent_reference' => 'Signed consent form 42',
    ], $childAttributes));

    return Sponsorship::factory()->active()->create([
        'beneficiary_id' => $child->id,
        'sponsor_name' => 'Kofi Boateng',
        'sponsor_email' => 'kofi@example.org',
    ]);
}

function galleryPhoto(Beneficiary $child, bool $sensitive = false): SponsorshipPhoto
{
    $path = UploadedFile::fake()->image('photo.jpg')->store('sponsorship/gallery', 'public');

    return SponsorshipPhoto::factory()->for($child)->create(['path' => $path, 'is_sensitive' => $sensitive]);
}

it('emails a sponsor an update with the chosen photos and records it', function () {
    $staff = User::factory()->foundationStaff()->create();
    $sponsorship = consentedSponsorship();
    $first = galleryPhoto($sponsorship->beneficiary);
    $second = galleryPhoto($sponsorship->beneficiary);
    galleryPhoto($sponsorship->beneficiary);
    $this->actingAs($staff);

    Livewire::test('admin.sponsorships')
        ->call('startUpdate', $sponsorship->id)
        ->assertSet('update_subject', 'An update on Ama')
        ->set('update_message', 'Ama passed her exams this term.')
        ->set('update_photo_ids', [$first->id, $second->id])
        ->call('previewUpdate')
        ->assertSet('update_previewing', true)
        ->call('sendUpdate')
        ->assertHasNoErrors()
        ->assertSet('updatingId', null);

    $update = SponsorshipUpdate::query()->sole();
    expect($update)
        ->sponsorship_id->toBe($sponsorship->id)
        ->subject->toBe('An update on Ama')
        ->message->toBe('Ama passed her exams this term.')
        ->photo_ids->toBe([$first->id, $second->id])
        ->sent_by->toBe($staff->id)
        ->status->toBe(SponsorshipUpdateStatus::Sent);
    expect($update->sent_at)->not->toBeNull();
    Mail::assertQueued(SponsorUpdate::class, function (SponsorUpdate $mail) use ($update, $first, $second) {
        return $mail->hasTo('kofi@example.org')
            && $mail->update->is($update)
            && count($mail->attachments()) === 2
            && $mail->hasAttachment(Attachment::fromStorageDisk('public', $first->path)->as('Ama-1.jpg')->withMime('image/jpeg'))
            && $mail->hasAttachment(Attachment::fromStorageDisk('public', $second->path)->as('Ama-2.jpg')->withMime('image/jpeg'));
    });
    $audit = AuditLog::query()->where('action', 'sponsorship.update_sent')->sole();
    expect($audit)
        ->user_id->toBe($staff->id)
        ->subject_id->toBe($sponsorship->id);
    expect($audit->properties)->toMatchArray(['sponsorship_update_id' => $update->id, 'photo_count' => 2]);
});

it('names the child by first name only in the email', function () {
    $sponsorship = consentedSponsorship();
    $update = SponsorshipUpdate::factory()->for($sponsorship)->create(['message' => 'Doing well at school.']);

    $html = (new SponsorUpdate($update))->render();

    expect($html)
        ->toContain('Doing well at school.')
        ->toContain('you sponsor Ama.')
        ->not->toContain('Ama S.')
        ->not->toContain('Mensah')
        ->not->toContain('sponsorship-reminders/stop');
});

it('forbids sending updates without sponsorship update permission', function (string $method) {
    $sponsorship = consentedSponsorship();
    $this->actingAs(User::factory()->create(['role' => UserRole::MediaManager, 'permissions' => ['sponsorships.view']]));

    Livewire::test('admin.sponsorships')
        ->set('updatingId', $sponsorship->id)
        ->set('update_subject', 'Hello')
        ->set('update_message', 'Hello')
        ->call($method, $sponsorship->id)
        ->assertForbidden();

    expect(SponsorshipUpdate::query()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with(['startUpdate', 'sendUpdate']);

it('cannot send an update to an inactive sponsorship or one without an email', function (array $attributes) {
    $sponsorship = consentedSponsorship();
    $this->actingAs(User::factory()->superAdmin()->create());
    $component = Livewire::test('admin.sponsorships')
        ->call('startUpdate', $sponsorship->id)
        ->set('update_message', 'An update.');
    $sponsorship->forceFill($attributes)->save();

    $component->call('sendUpdate')->assertSet('updatingId', null);

    Livewire::test('admin.sponsorships')
        ->call('startUpdate', $sponsorship->id)
        ->assertSet('updatingId', null)
        ->assertSet('errorMessage', 'Updates can only be sent to active sponsors with an email address.');
    expect(SponsorshipUpdate::query()->count())->toBe(0);
    Mail::assertNothingQueued();
})->with([
    'ended' => [['status' => SponsorshipStatus::Ended]],
    'pending' => [['status' => SponsorshipStatus::Pending]],
    'no email' => [['sponsor_email' => '']],
]);

it('leaves out sensitive photos unless staff choose to include them', function () {
    $sponsorship = consentedSponsorship();
    $regular = galleryPhoto($sponsorship->beneficiary);
    $sensitive = galleryPhoto($sponsorship->beneficiary, sensitive: true);
    $this->actingAs(User::factory()->superAdmin()->create());

    $component = Livewire::test('admin.sponsorships')->call('startUpdate', $sponsorship->id);
    expect($component->get('updatePhotos')->modelKeys())->toBe([$regular->id]);
    $component->set('update_message', 'An update.')
        ->set('update_photo_ids', [$regular->id, $sensitive->id])
        ->call('sendUpdate');

    expect(SponsorshipUpdate::query()->sole()->photo_ids)->toBe([$regular->id]);

    Livewire::test('admin.sponsorships')
        ->call('startUpdate', $sponsorship->id)
        ->set('update_include_sensitive', true)
        ->set('update_message', 'Another update.')
        ->set('update_photo_ids', [$sensitive->id])
        ->call('sendUpdate');

    expect(SponsorshipUpdate::query()->latest('id')->first()->photo_ids)->toBe([$sensitive->id]);
});

it('offers and sends no photos when guardian consent is not on record', function () {
    $sponsorship = consentedSponsorship(['guardian_consent_at' => null, 'guardian_consent_reference' => null]);
    $photo = galleryPhoto($sponsorship->beneficiary);
    $this->actingAs(User::factory()->superAdmin()->create());

    $component = Livewire::test('admin.sponsorships')
        ->call('startUpdate', $sponsorship->id)
        ->assertSee('No guardian consent is on record');
    expect($component->get('updatePhotos'))->toBeEmpty();
    $component->set('update_message', 'An update.')
        ->set('update_include_sensitive', true)
        ->set('update_photo_ids', [$photo->id])
        ->call('sendUpdate');

    expect(SponsorshipUpdate::query()->sole()->photo_ids)->toBe([]);
    Mail::assertQueued(SponsorUpdate::class, fn (SponsorUpdate $mail) => $mail->attachments() === []);
});

it('drops queued photos if consent is withdrawn before the email goes out', function () {
    $sponsorship = consentedSponsorship();
    $photo = galleryPhoto($sponsorship->beneficiary);
    $update = SponsorshipUpdate::factory()->for($sponsorship)->create(['photo_ids' => [$photo->id]]);

    $sponsorship->beneficiary->update(['guardian_consent_at' => null, 'guardian_consent_reference' => null]);

    expect((new SponsorUpdate($update->fresh()))->attachments())->toBe([]);
});

it('marks the update failed when the email job fails', function () {
    $update = SponsorshipUpdate::factory()->create();

    (new SponsorUpdate($update))->failed(new RuntimeException('SMTP down'));

    expect($update->refresh()->status)->toBe(SponsorshipUpdateStatus::Failed);
});

it('lists the last update date and flags sponsors not written to in 90 days', function () {
    $this->travelTo('2026-12-05 10:00:00');
    $recent = consentedSponsorship();
    SponsorshipUpdate::factory()->for($recent)->create(['sent_at' => '2026-11-20 09:00:00']);
    $stale = Sponsorship::factory()->active('2026-01-10')->create();
    SponsorshipUpdate::factory()->for($stale)->create(['sent_at' => '2026-08-01 09:00:00']);
    SponsorshipUpdate::factory()->for($stale)->create(['sent_at' => '2026-11-30 09:00:00', 'status' => SponsorshipUpdateStatus::Failed]);
    $this->actingAs(User::factory()->superAdmin()->create());

    $sponsorships = Livewire::test('admin.sponsorships')
        ->assertSee('Nov 20, 2026')
        ->assertSee('Aug 1, 2026')
        ->get('sponsorships')
        ->keyBy('id');

    expect($sponsorships[$recent->id]->isAwaitingUpdate())->toBeFalse()
        ->and($sponsorships[$stale->id]->isAwaitingUpdate())->toBeTrue();
});

it('shows the history of updates sent in the sponsor details', function () {
    $sender = User::factory()->foundationStaff()->create(['name' => 'Efua Owusu']);
    $sponsorship = consentedSponsorship();
    SponsorshipUpdate::factory()->for($sponsorship)->create(['subject' => 'Term report', 'sent_by' => $sender->id, 'sent_at' => '2026-10-02 12:00:00']);
    $this->actingAs(User::factory()->superAdmin()->create());

    Livewire::test('admin.sponsorships')
        ->call('showDetails', $sponsorship->id)
        ->assertSee('Updates sent')
        ->assertSee('Oct 2, 2026')
        ->assertSee('Term report')
        ->assertSee('Efua Owusu');
});

it('refuses photos too large to email together', function () {
    $sponsorship = consentedSponsorship();
    $photoIds = collect(['one', 'two'])->map(function (string $name) use ($sponsorship) {
        Storage::disk('public')->put("sponsorship/gallery/{$name}.jpg", str_repeat('x', 8 * 1024 * 1024));

        return SponsorshipPhoto::factory()->for($sponsorship->beneficiary)->create(['path' => "sponsorship/gallery/{$name}.jpg"])->id;
    })->all();
    $this->actingAs(User::factory()->superAdmin()->create());

    Livewire::test('admin.sponsorships')
        ->call('startUpdate', $sponsorship->id)
        ->set('update_message', 'An update.')
        ->set('update_photo_ids', $photoIds)
        ->call('sendUpdate')
        ->assertHasErrors('update_photo_ids');

    expect(SponsorshipUpdate::query()->count())->toBe(0);
    Mail::assertNothingQueued();
});
