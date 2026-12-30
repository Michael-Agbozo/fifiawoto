@php
    $fallbacks = ['images/foundation/community-1.jpg', 'images/foundation/outreach-1.jpg', 'images/foundation/school-donation.jpg', 'images/foundation/outreach-4.webp'];
    $cover = \App\Support\MediaUrl::for($post->cover_image_path ?: $fallbacks[(int) abs(crc32($post->slug)) % count($fallbacks)]);
@endphp

<article class="reveal-3d group flex h-full flex-col overflow-hidden rounded-3xl border border-cream-300 bg-surface shadow-sm transition hover:shadow-lg" style="transition-delay: {{ $delay ?? 0 }}ms">
    <a href="{{ route('posts.show', $post) }}" class="relative block aspect-[16/10] overflow-hidden" wire:navigate>
        <img src="{{ $cover }}" alt="{{ $post->title }}" class="img-fade absolute inset-0 h-full w-full object-cover transition duration-500 group-hover:scale-105" loading="lazy">
        <span class="absolute left-4 top-4 rounded-full bg-white/95 px-3 py-1 text-[10px] font-bold uppercase tracking-[0.18em] text-brand-900 shadow-sm">{{ __($post->category->label()) }}</span>
    </a>
    <div class="flex flex-1 flex-col p-5 sm:p-6">
        <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-gold-500">
            <time datetime="{{ $post->published_at?->toDateString() }}">{{ $post->published_at?->translatedFormat('M j, Y') }}</time>
        </p>
        <h3 class="mt-2 font-serif text-xl text-heading">
            <a href="{{ route('posts.show', $post) }}" class="hover:text-gold-600" wire:navigate>{{ $post->title }}</a>
        </h3>
        <p class="mt-3 line-clamp-3 text-sm text-ink-500">{{ $post->summary(180) }}</p>
        <div class="mt-auto pt-5">
            <a href="{{ route('posts.show', $post) }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-label hover:text-gold-500" wire:navigate>
                {{ __('Read story') }} <span aria-hidden="true">→</span>
            </a>
        </div>
    </div>
</article>
