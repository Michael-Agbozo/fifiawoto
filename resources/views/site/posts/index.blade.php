<x-layouts::site :title="__('News & Stories')" :description="__('News, stories and updates from the foundation’s work with widows, children and families.')">
    <x-site.page-hero
        :title="__('News & Stories')"
        :breadcrumb="__('News')"
        image="images/foundation/community-2.jpg"
        :alt="__('Community members gathered at a foundation programme')"
    >
        {{ __('News, stories and updates from the foundation’s work with widows, children and families.') }}
    </x-site.page-hero>

    <section class="section" aria-labelledby="posts-heading">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <h2 id="posts-heading" class="sr-only">{{ __('Latest stories') }}</h2>

            <nav class="flex flex-wrap items-center gap-2 text-sm" aria-label="{{ __('Filter by category') }}">
                @php
                    $filters = [null => __('All')] + collect(\App\Enums\PostCategory::cases())->mapWithKeys(fn ($case) => [$case->value => __($case->label())])->all();
                @endphp
                @foreach ($filters as $value => $label)
                    @php $isActive = ($category?->value ?? '') === (string) $value; @endphp
                    <a
                        href="{{ route('posts.index', array_filter(['category' => $value])) }}"
                        @class([
                            'rounded-full border px-4 py-1.5 font-medium transition',
                            'border-heading bg-heading text-surface' => $isActive,
                            'border-cream-300 bg-surface text-ink-700 hover:border-heading hover:text-heading' => ! $isActive,
                        ])
                        @if ($isActive) aria-current="true" @endif
                    >{{ $label }}</a>
                @endforeach
            </nav>

            @if ($posts->isEmpty())
                <div class="mt-8 rounded-2xl border border-dashed border-brand-200 bg-surface p-12 text-center">
                    <h3 class="font-serif text-xl text-heading">{{ __('No stories yet') }}</h3>
                    <p class="mx-auto mt-2 max-w-xl text-sm text-ink-500">{{ __('Check back soon for news from the foundation.') }}</p>
                </div>
            @else
                <div class="mt-8 grid gap-6 sm:mt-10 md:grid-cols-2 lg:grid-cols-3">
                    @foreach ($posts as $post)
                        @include('site.posts.card', ['post' => $post, 'delay' => ($loop->index % 3) * 100])
                    @endforeach
                </div>

                <div class="mt-10">{{ $posts->onEachSide(1)->links() }}</div>
            @endif
        </div>
    </section>

    <livewire:site.newsletter-signup source="news" />
</x-layouts::site>
