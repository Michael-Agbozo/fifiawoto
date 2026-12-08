<?php

use App\Enums\PostCategory;
use App\Enums\PostStatus;
use App\Models\AuditLog;
use App\Models\Post;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('lets a media manager write and publish a story with a cover image', function () {
    Storage::fake('public');
    $author = User::factory()->mediaManager()->create();
    $this->actingAs($author);

    Livewire::test('admin.posts')
        ->call('startCreate')
        ->set('title', 'Back to school in Ho')
        ->set('excerpt', 'Ten families received supplies.')
        ->set('body', 'A longer story about the day.')
        ->set('category', PostCategory::EventRecap->value)
        ->set('status', PostStatus::Published->value)
        ->set('cover_image_upload', UploadedFile::fake()->image('cover.jpg', 1600, 900))
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('showForm', false);

    $post = Post::query()->sole();

    expect($post)
        ->slug->toBe('back-to-school-in-ho')
        ->user_id->toBe($author->id)
        ->status->toBe(PostStatus::Published)
        ->and($post->published_at)->not->toBeNull()
        ->and($post->isLive())->toBeTrue();
    Storage::disk('public')->assertExists($post->cover_image_path);
    expect(AuditLog::query()->where('action', 'post.created')->where('subject_id', $post->id)->exists())->toBeTrue();
});

it('validates required fields and the category', function () {
    $this->actingAs(User::factory()->foundationStaff()->create());

    Livewire::test('admin.posts')
        ->call('startCreate')
        ->set('title', '')
        ->set('body', '')
        ->set('category', 'gossip')
        ->call('save')
        ->assertHasErrors(['title', 'body', 'category']);

    expect(Post::query()->count())->toBe(0);
});

it('gives a duplicate title its own slug', function () {
    Post::factory()->create(['slug' => 'monthly-update']);
    $this->actingAs(User::factory()->superAdmin()->create());

    Livewire::test('admin.posts')
        ->call('startCreate')
        ->set('title', 'Monthly update')
        ->set('body', 'News from the month.')
        ->call('save')
        ->assertHasNoErrors();

    expect(Post::query()->where('title', 'Monthly update')->sole()->slug)->toStartWith('monthly-update-');
});

it('updates and deletes a story with audit entries', function () {
    Storage::fake('public');
    Storage::disk('public')->put('posts/old.jpg', 'x');
    $post = Post::factory()->create(['title' => 'Old title', 'cover_image_path' => 'posts/old.jpg']);
    $this->actingAs(User::factory()->superAdmin()->create());

    Livewire::test('admin.posts')
        ->call('startEdit', $post->id)
        ->set('title', 'New title')
        ->call('save')
        ->assertHasNoErrors()
        ->call('delete', $post->id);

    expect(Post::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'post.updated')->value('properties')['after']['title'] ?? null)->toBe('New title')
        ->and(AuditLog::query()->where('action', 'post.deleted')->exists())->toBeTrue();
    Storage::disk('public')->assertMissing('posts/old.jpg');
});

it('does not let staff or media managers delete stories', function (string $role) {
    $post = Post::factory()->create();
    $this->actingAs(User::factory()->{$role}()->create());

    Livewire::test('admin.posts')
        ->assertDontSeeHtml('wire:click="askDelete(')
        ->call('delete', $post->id)
        ->assertForbidden();

    expect(Post::query()->whereKey($post->id)->exists())->toBeTrue();
})->with(['foundationStaff', 'mediaManager']);

it('blocks a volunteer coordinator from the page and every action', function () {
    $this->actingAs(User::factory()->volunteerCoordinator()->create());

    $this->get(route('admin.posts.index'))->assertForbidden();
    Livewire::test('admin.posts')->assertForbidden();
});

it('blocks creating a story without posts.create', function () {
    $this->actingAs(User::factory()->volunteerCoordinator()->create(['permissions' => ['posts.view']]));

    Livewire::test('admin.posts')
        ->set('title', 'Sneaky')
        ->set('body', 'Should not save.')
        ->call('save')
        ->assertForbidden();

    expect(Post::query()->count())->toBe(0);
});

it('starts a newsletter draft from a published story', function () {
    $post = Post::factory()->create(['title' => 'Clinic day recap', 'excerpt' => 'Two hundred people were seen.']);
    $this->actingAs(User::factory()->mediaManager()->create());

    Livewire::withQueryParams(['post' => $post->id])
        ->test('admin.newsletter-campaigns')
        ->assertSet('showForm', true)
        ->assertSet('subject', 'Clinic day recap')
        ->assertSet('body', fn (string $body) => str_contains($body, 'Two hundred people were seen.') && str_contains($body, route('posts.show', $post)));
});

it('does not prefill a newsletter from a draft story', function () {
    $post = Post::factory()->draft()->create();
    $this->actingAs(User::factory()->mediaManager()->create());

    Livewire::withQueryParams(['post' => $post->id])
        ->test('admin.newsletter-campaigns')
        ->assertSet('showForm', false)
        ->assertSet('subject', '');
});
