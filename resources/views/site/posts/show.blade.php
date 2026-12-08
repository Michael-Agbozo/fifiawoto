@php
    $fallbacks = ['images/foundation/community-1.jpg', 'images/foundation/outreach-1.jpg', 'images/foundation/school-donation.jpg', 'images/foundation/outreach-4.webp'];
    $cover = \App\Support\MediaUrl::for($post->cover_image_path ?: $fallbacks[(int) abs(crc32($post->slug)) % count($fallbacks)]);
@endphp

<x-layouts::site :title="$post->title" :description="$post->summary(300)" :image="$cover">
    {{-- HERO --}}
    <section class="relative isolate overflow-hidden bg-brand-900 text-paper">
        <img src="{{ $cover }}" alt="{{ $post->title }}" class="absolute inset-0 -z-20 h-full w-full object-cover" fetchpriority="high">
        <div class="absolute inset-0 -z-10 bg-gradient-to-br from-brand-900/90 via-brand-900/80 to-brand-800/70"></div>
        <div class="mx-auto max-w-4xl px-4 py-20 sm:px-6 lg:px-8 lg:py-24">
            <a href="{{ route('posts.index', ['category' => $post->category->value]) }}" class="text-[10px] font-semibold uppercase tracking-[0.28em] text-gold-400 hover:text-gold-300" wire:navigate>
                {{ __($post->category->label()) }}
            </a>
            <h1 class="mt-3 font-serif text-4xl leading-tight sm:text-5xl">{{ $post->title }}</h1>
            <p class="mt-4 text-xs text-paper/80">
                <time datetime="{{ $post->published_at?->toDateString() }}">{{ $post->published_at?->translatedFormat('F j, Y') }}</time>
                @if ($post->author)
                    · {{ __('By :v1', ['v1' => $post->author->name]) }}
                @endif
            </p>
        </div>
    </section>

    <section class="section">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            @if (filled($post->excerpt))
                <p class="font-serif text-xl leading-relaxed text-heading">{{ $post->excerpt }}</p>
            @endif

            <div class="mt-8 space-y-4 text-base leading-relaxed text-ink-700 [&_a]:font-semibold [&_a]:text-label [&_a]:underline [&_a:hover]:text-gold-500 [&_blockquote]:border-l-4 [&_blockquote]:border-gold-500 [&_blockquote]:pl-4 [&_blockquote]:italic [&_h1]:font-serif [&_h1]:text-3xl [&_h1]:text-heading [&_h2]:mt-10 [&_h2]:font-serif [&_h2]:text-2xl [&_h2]:text-heading [&_h3]:mt-8 [&_h3]:font-serif [&_h3]:text-xl [&_h3]:text-heading [&_img]:rounded-2xl [&_ol]:list-decimal [&_ol]:space-y-1 [&_ol]:pl-6 [&_strong]:text-heading [&_ul]:list-disc [&_ul]:space-y-1 [&_ul]:pl-6">
                {!! $post->bodyHtml() !!}
            </div>

            @if ($post->event)
                <aside class="mt-12 rounded-2xl border border-brand-100 bg-cream-100 p-6">
                    <p class="eyebrow">{{ __('Related event') }}</p>
                    <p class="mt-2 font-serif text-xl text-heading">{{ $post->event->title }}</p>
                    <a href="{{ route('events.show', $post->event) }}" class="mt-4 inline-flex items-center gap-1.5 text-sm font-semibold text-label hover:text-gold-500" wire:navigate>
                        {{ __('View event') }} <span aria-hidden="true">→</span>
                    </a>
                </aside>
            @endif

            <div class="mt-12 flex flex-wrap gap-3">
                <a href="{{ route('posts.index') }}" class="btn btn-secondary" wire:navigate>{{ __('All stories') }}</a>
                <a href="{{ route('donate') }}" class="btn btn-primary" wire:navigate>{{ __('Donate') }}</a>
            </div>
        </div>
    </section>

    @if ($related->isNotEmpty())
        <section class="section bg-cream-50" aria-labelledby="related-posts-heading">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <h2 id="related-posts-heading" class="reveal font-serif text-2xl text-heading sm:text-3xl">{{ __('More stories') }}</h2>
                <div class="mt-8 grid gap-6 md:grid-cols-2 lg:grid-cols-3">
                    @foreach ($related as $relatedPost)
                        @include('site.posts.card', ['post' => $relatedPost, 'delay' => $loop->index * 100])
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <livewire:site.newsletter-signup source="news:{{ $post->slug }}" />
</x-layouts::site>
