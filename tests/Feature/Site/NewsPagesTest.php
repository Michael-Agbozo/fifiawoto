<?php

use App\Enums\PostCategory;
use App\Models\Post;

it('lists only live posts, newest first', function () {
    $older = Post::factory()->create(['title' => 'Older live story', 'published_at' => now()->subWeek()]);
    $newer = Post::factory()->create(['title' => 'Newer live story', 'published_at' => now()->subDay()]);
    Post::factory()->draft()->create(['title' => 'Unpublished draft story']);
    Post::factory()->scheduled()->create(['title' => 'Scheduled future story']);

    $this->get(route('posts.index'))
        ->assertOk()
        ->assertSeeInOrder([$newer->title, $older->title])
        ->assertDontSee('Unpublished draft story')
        ->assertDontSee('Scheduled future story');
});

it('filters the list by category', function () {
    Post::factory()->create(['title' => 'A recap story', 'category' => PostCategory::EventRecap]);
    Post::factory()->create(['title' => 'A news item', 'category' => PostCategory::News]);

    $this->get(route('posts.index', ['category' => PostCategory::EventRecap->value]))
        ->assertOk()
        ->assertSee('A recap story')
        ->assertDontSee('A news item');
});

it('shows a live post with its description meta and sanitised body', function () {
    $post = Post::factory()->create([
        'excerpt' => 'Ten families received school supplies in Ho.',
        'body' => "## Back to school\n\nThanks to **you**.\n\n<script>alert('x')</script>\n\n[bad](javascript:alert(1))",
    ]);

    $this->get(route('posts.show', $post))
        ->assertOk()
        ->assertSee('<meta name="description" content="Ten families received school supplies in Ho.">', false)
        ->assertSee('<h2>Back to school</h2>', false)
        ->assertSee('<strong>you</strong>', false)
        ->assertDontSee('<script>alert', false)
        ->assertDontSee('javascript:alert', false);
});

it('returns 404 for drafts and scheduled posts', function (string $state) {
    $post = Post::factory()->{$state}()->create();

    $this->get(route('posts.show', $post))->assertNotFound();
})->with(['draft', 'scheduled']);

it('shows the latest stories strip on the home page only when posts are live', function () {
    Post::factory()->draft()->create();

    $this->get(route('home'))->assertOk()->assertDontSee('latest-stories-heading', false);

    $post = Post::factory()->create(['title' => 'Home page story']);

    $this->get(route('home'))->assertOk()->assertSee('latest-stories-heading', false)->assertSee($post->title);
});

it('lists live posts in the sitemap', function () {
    $live = Post::factory()->create();
    $draft = Post::factory()->draft()->create();
    $scheduled = Post::factory()->scheduled()->create();

    $this->get(route('sitemap'))
        ->assertOk()
        ->assertSee('<loc>'.route('posts.index').'</loc>', false)
        ->assertSee('<loc>'.route('posts.show', $live).'</loc>', false)
        ->assertDontSee(route('posts.show', $draft), false)
        ->assertDontSee(route('posts.show', $scheduled), false);
});

it('renders the news pages in French', function () {
    $post = Post::factory()->create();

    $this->withSession(['locale' => 'fr'])->get(route('posts.index'))->assertOk()->assertSee('Actualités et récits');
    $this->withSession(['locale' => 'fr'])->get(route('posts.show', $post))->assertOk()->assertSee('Tous les récits');
});
