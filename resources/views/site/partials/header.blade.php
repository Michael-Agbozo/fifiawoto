@php
    $navItems = [
        ['label' => 'Home',      'route' => 'home'],
        ['label' => 'About',     'route' => 'about'],
        ['label' => 'Sponsor a Child', 'route' => 'sponsor-a-child'],
        ['label' => 'Events',    'route' => 'events.index'],
        ['label' => 'News',      'route' => 'posts.index'],
        ['label' => 'Volunteer', 'route' => 'volunteer'],
        ['label' => 'Contact',   'route' => 'contact'],
    ];
@endphp

<header
    wire:transition="site-header"
    x-data="{ open: false, scrolled: false }"
    x-init="scrolled = window.scrollY > 8; window.addEventListener('scroll', () => scrolled = window.scrollY > 8)"
    :class="[scrolled ? '!bg-brand-900 !text-white !shadow-lg' : '', open ? '!rounded-[28px]' : '']"
    class="sticky top-3 z-40 mx-2 overflow-clip rounded-full sm:mx-6 lg:mx-10 xl:mx-16 bg-surface text-ink-900 shadow-[0_10px_40px_-15px_rgba(0,4,78,0.18)] transition-colors sm:top-4 lg:top-6"
>
    <div class="mx-auto flex max-w-7xl items-center justify-between gap-6 py-3 pl-2.5 pr-3 sm:pl-3 sm:pr-3 lg:py-3 lg:pl-3 lg:pr-3">
        <a href="{{ route('home') }}" class="flex items-center" aria-label="{{ __('Fifiawoto Foundation home') }}" wire:navigate>
            <img
                x-show="!scrolled"
                src="{{ asset('images/logos/dff.svg') }}"
                alt="{{ __('Dadaa Fifiawoto Nyamadi Foundation') }}"
                class="h-12 w-auto sm:h-14 dark:hidden"
            >
            <img
                x-show="scrolled || $store.theme.isDark()"
                x-cloak
                src="{{ asset('images/logos/dff-sticky.svg') }}"
                alt="{{ __('Dadaa Fifiawoto Nyamadi Foundation') }}"
                class="h-12 w-auto sm:h-14"
            >
        </a>

        <nav class="hidden lg:flex lg:items-center lg:gap-5">
            @foreach ($navItems as $item)
                @php $isCurrent = request()->routeIs($item['route'], $item['route'].'.*'); @endphp
                @if ($isCurrent)
                    <a href="{{ route($item['route']) }}" class="whitespace-nowrap text-sm font-semibold text-gold-500" wire:navigate>{{ __($item['label']) }}</a>
                @else
                    <a
                        href="{{ route($item['route']) }}"
                        :class="scrolled ? '!text-white/85 hover:!text-white' : ''"
                        class="whitespace-nowrap text-sm font-medium text-ink-700 transition-colors hover:text-gold-500"
                        wire:navigate
                    >
                        {{ __($item['label']) }}
                    </a>
                @endif
            @endforeach
        </nav>

        <div class="hidden items-center gap-3 lg:flex">
            <x-site.language-switch />
            <x-site.theme-toggle />
            <a
                href="{{ route('volunteer') }}"
                :class="scrolled ? '!border-white/40 !text-white hover:!bg-surface hover:!text-heading' : ''"
                class="btn btn-secondary"
                wire:navigate
            >
                {{ __('Get Involved') }}
            </a>
            <a
                href="{{ route('donate') }}"
                class="btn btn-primary"
                wire:navigate
            >
                {{ __('Donate') }}
            </a>
        </div>

        <button
            type="button"
            :class="scrolled ? '!text-white' : ''"
            class="inline-flex items-center justify-center rounded-md p-2 text-ink-900 lg:hidden"
            @click="open = ! open"
            :aria-expanded="open"
            aria-label="{{ __('Toggle navigation') }}"
        >
            <svg x-show="!open" class="size-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5"/>
            </svg>
            <svg x-show="open" x-cloak class="size-6" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/>
            </svg>
        </button>
    </div>

    <div x-show="open" x-cloak class="lg:hidden">
        <nav class="space-y-1 border-t border-cream-300 bg-cream-50 px-4 pb-6 pt-2 sm:px-6">
            @foreach ($navItems as $item)
                @php $isCurrent = request()->routeIs($item['route'], $item['route'].'.*'); @endphp
                <a
                    href="{{ route($item['route']) }}"
                    @class([
                        'block rounded-md px-3 py-2 text-base font-medium',
                        'bg-cream-100 text-gold-500' => $isCurrent,
                        'text-ink-700 hover:bg-cream-100' => ! $isCurrent,
                    ])
                    wire:navigate
                >
                    {{ __($item['label']) }}
                </a>
            @endforeach
            <div class="mt-4 flex items-center gap-3 pt-3">
                <x-site.language-switch />
                <x-site.theme-toggle size="md" />
                <a href="{{ route('volunteer') }}" class="btn btn-secondary btn-sm flex-1" wire:navigate>{{ __('Get Involved') }}</a>
                <a href="{{ route('donate') }}" class="btn btn-primary btn-sm flex-1" wire:navigate>{{ __('Donate') }}</a>
            </div>
        </nav>
    </div>
</header>
