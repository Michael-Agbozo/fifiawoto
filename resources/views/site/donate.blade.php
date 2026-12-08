@php
    $mobileMoneyNumber = \App\Support\SiteSettings::get('mobile_money_number');
    $onlineGiving = \App\Services\PaystackService::isEnabled();
    $manualColumns = ($mobileMoneyNumber ? 1 : 0) + 1 + ($onlineGiving ? 0 : 1);
@endphp

<x-layouts::site :title="__('Donate')">
    <x-site.page-hero
        :title="__('Your gift, their new beginning.')"
        :breadcrumb="__('Donate')"
        image="images/foundation/school-donation.jpg"
        :alt="__('Children receiving school supplies through a Fifiawoto Foundation outreach')"
    >
        {{ __('Every contribution goes directly into the foundation\'s programmes — scholarships, medical care, women\'s livelihood support, and community outreach across Ghana, Togo, Benin, and the United States.') }}
    </x-site.page-hero>

    {{-- IMPACT TIERS — concrete examples of what a gift funds --}}
    <section class="section" aria-labelledby="impact-tiers-heading">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-2xl text-center">
                <p class="eyebrow reveal-down">{{ __('Where your gift goes') }}</p>
                <h2 id="impact-tiers-heading" class="section-title text-heading reveal mt-3" style="transition-delay: 120ms">{{ __('Pick the impact that feels right') }}</h2>
                <p class="reveal mt-4 text-sm leading-relaxed text-ink-500" style="transition-delay: 240ms">
                    {{ __('Every amount makes a real difference. These are the concrete programmes a gift of each size can fund.') }}
                </p>
            </div>

            <div class="mt-10 grid grid-cols-2 gap-3 sm:mt-14 sm:gap-5 lg:grid-cols-4">
                @foreach ([
                    ['amount' => '$25',  'label' => 'A child\'s term', 'copy' => 'Notebooks, exercise books, and uniform basics for one child for a school term.', 'icon' => 'm12 6.5-9 4 9 4 9-4-9-4Zm0 8.5L4 11.5v4l8 3.5 8-3.5v-4l-8 3.5Z'],
                    ['amount' => '$60',  'label' => 'A health check',  'copy' => 'Mobile-clinic consultation, basic medication, and follow-up for a family of four.', 'icon' => 'M19.5 12.572 12 20l-7.5-7.428a5 5 0 1 1 7.5-6.566 5 5 0 1 1 7.5 6.566Z'],
                    ['amount' => '$150', 'label' => 'A widow\'s start', 'copy' => 'Seed capital and training for a widow joining the livelihood empowerment programme.',  'icon' => 'M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Zm-4 7c-4.4 0-8 2.7-8 6v2h16v-2c0-3.3-3.6-6-8-6Z'],
                    ['amount' => '$500', 'label' => 'A whole programme',  'copy' => 'Sponsors a single outreach event in one community — staff, supplies, and transport.',     'icon' => 'M3.75 6h16.5v3H3.75V6Zm0 4.5h16.5v3H3.75v-3Zm0 4.5h16.5v3H3.75v-3Z'],
                ] as $i => $tier)
                    <article class="reveal flex h-full flex-col rounded-3xl bg-surface p-4 shadow-[0_4px_20px_-10px_rgba(0,4,78,0.12)] ring-1 ring-brand-100 transition hover:-translate-y-1 hover:shadow-[0_18px_50px_-20px_rgba(0,4,78,0.25)] hover:ring-brand-200 sm:p-6" style="transition-delay: {{ $i * 100 }}ms">
                        <div class="grid size-10 place-items-center rounded-xl bg-gold-500/10 text-gold-500 sm:size-12">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $tier['icon'] }}"/></svg>
                        </div>
                        <p class="mt-4 font-serif text-2xl font-bold text-heading sm:mt-5 sm:text-3xl">{{ __($tier['amount']) }}</p>
                        <p class="eyebrow mt-1">{{ __($tier['label']) }}</p>
                        <p class="mt-2 flex-1 text-xs leading-relaxed text-ink-500 sm:mt-3 sm:text-sm">{{ __($tier['copy']) }}</p>
                    </article>
                @endforeach
            </div>

            <p class="reveal mx-auto mt-10 max-w-2xl text-center text-sm text-ink-500" style="transition-delay: 240ms">
                {{ __('Other amount in mind? Every gift — large or small — extends the foundation\'s reach.') }}
                <a href="{{ route('contact') }}" class="font-semibold text-label hover:text-gold-500" wire:navigate>{{ __('Tell us what you\'d like to give →') }}</a>
            </p>
        </div>
    </section>

    {{-- ACTIVE FUNDRAISING EVENT (if any) --}}
    @if ($featuredEvent)
        @php
            $raised = $featuredEvent->raisedCents();
            $goal = (int) $featuredEvent->goal_cents;
            $percent = $featuredEvent->progressPercent();
        @endphp
        <section class="section bg-brand-900 text-white" aria-labelledby="active-event-heading">
            <div class="mx-auto grid max-w-7xl gap-10 px-4 sm:px-6 lg:grid-cols-[1.2fr_1fr] lg:items-center lg:gap-16 lg:px-8">
                <div>
                    <p class="reveal-down text-xs font-semibold uppercase tracking-[0.32em] text-gold-400">{{ __('Active campaign') }}</p>
                    <h2 id="active-event-heading" class="section-title reveal mt-4" style="transition-delay: 120ms">
                        {{ $featuredEvent->title }}
                    </h2>
                    <p class="reveal mt-5 text-sm leading-relaxed text-white/85 sm:text-base" style="transition-delay: 240ms">
                        {{ \Illuminate\Support\Str::limit(strip_tags($featuredEvent->description), 220) }}
                    </p>
                    <div class="reveal mt-6 flex flex-wrap gap-3" style="transition-delay: 360ms">
                        <a href="{{ route('events.show', $featuredEvent) }}" class="btn btn-primary btn-on-dark" wire:navigate>
                            {{ __('See the event') }}
                            <span aria-hidden="true">→</span>
                        </a>
                        <a href="{{ $onlineGiving ? route('donate', ['event' => $featuredEvent->slug]).'#give-online' : '#how-to-give' }}" class="btn btn-outline-light">
                            {{ __('Donate to this campaign') }}
                        </a>
                    </div>
                </div>

                <div class="reveal-right rounded-3xl border border-white/15 bg-white/5 p-7 backdrop-blur sm:p-8" style="transition-delay: 240ms">
                    <p class="eyebrow eyebrow-light">{{ __('Progress') }}</p>
                    <div class="mt-4 flex items-baseline justify-between gap-4">
                        <p class="font-serif text-4xl font-bold sm:text-5xl">{{ \App\Support\Money::fromCents((int) $raised) }}</p>
                        <p class="text-sm font-semibold text-white/70">{{ __('of :v1 goal', ['v1' => \App\Support\Money::fromCents((int) $goal)]) }}</p>
                    </div>
                    <div class="mt-4 h-2 overflow-hidden rounded-full bg-white/15">
                        <div class="h-full rounded-full bg-gold-500 transition-all duration-700" style="width: {{ $percent }}%"></div>
                    </div>
                    <p class="mt-3 text-xs text-white/65">{{ __(':v1% of the goal is funded. Every gift moves us closer.', ['v1' => $percent]) }}</p>
                </div>
            </div>
        </section>
    @endif

    {{-- HOW TO GIVE — payment methods --}}
    <section id="how-to-give" class="section bg-cream-50" aria-labelledby="how-to-give-heading">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-2xl text-center">
                <p class="eyebrow reveal-down">{{ __('Ways to give') }}</p>
                <h2 id="how-to-give-heading" class="section-title text-heading reveal mt-3" style="transition-delay: 120ms">{{ __('Choose the channel that suits you') }}</h2>
                <p class="reveal mt-4 text-sm leading-relaxed text-ink-500" style="transition-delay: 240ms">
                    @if ($onlineGiving)
                        {{ __('Give securely online by card or mobile money, or use one of the other channels below. Every gift is logged and acknowledged.') }}
                    @elseif ($mobileMoneyNumber)
                        {{ __('Online card payments are coming soon. In the meantime the foundation accepts mobile money, bank transfers, and in-person gifts. Every channel is logged and acknowledged.') }}
                    @else
                        {{ __('Online card payments are coming soon. In the meantime the foundation accepts bank transfers and in-person gifts. Every channel is logged and acknowledged.') }}
                    @endif
                </p>
            </div>

            @if ($onlineGiving)
                <div class="reveal mx-auto mt-14 max-w-3xl">
                    <livewire:site.online-donation-form />
                </div>
            @endif

            <div @class(['mt-14 grid gap-5', 'lg:grid-cols-3' => $manualColumns === 3, 'lg:grid-cols-2' => $manualColumns === 2, 'mx-auto max-w-xl' => $manualColumns === 1])>
                {{-- Mobile Money, shown once staff have saved a number in the site settings --}}
                @if ($mobileMoneyNumber)
                <article class="reveal flex h-full flex-col rounded-3xl bg-surface p-7 shadow-[0_4px_20px_-10px_rgba(0,4,78,0.12)] ring-1 ring-brand-100">
                    <div class="flex items-center gap-3">
                        <span class="grid size-11 place-items-center rounded-xl bg-gold-500/10 text-gold-500">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="5" y="2.5" width="14" height="19" rx="3"/><path stroke-linecap="round" stroke-linejoin="round" d="M11 18h2"/></svg>
                        </span>
                        <div>
                            <p class="eyebrow">{{ __('Fastest') }}</p>
                            <h3 class="font-serif text-xl font-bold text-heading">{{ __('Mobile Money') }}</h3>
                        </div>
                    </div>
                    <dl class="mt-5 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">{{ __('Network') }}</dt>
                            <dd class="mt-1 text-ink-900">{{ __('MTN MoMo · Ghana') }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">{{ __('Number') }}</dt>
                            <dd class="mt-1 font-mono text-base font-semibold text-heading">{{ $mobileMoneyNumber }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">{{ __('Reference') }}</dt>
                            <dd class="mt-1 text-ink-700">{{ __('Your name + "Donation"') }}</dd>
                        </div>
                    </dl>
                    <p class="mt-5 text-xs text-ink-500">{{ __('Send a screenshot to') }} <a href="mailto:{{ config('notifications.admin_email') }}" class="font-semibold text-label hover:text-gold-500">{{ config('notifications.admin_email') }}</a> {{ __('so we can confirm and acknowledge your gift.') }}</p>
                </article>
                @endif

                {{-- Bank Transfer --}}
                <article class="reveal flex h-full flex-col rounded-3xl bg-surface p-7 shadow-[0_4px_20px_-10px_rgba(0,4,78,0.12)] ring-1 ring-brand-100" style="transition-delay: 100ms">
                    <div class="flex items-center gap-3">
                        <span class="grid size-11 place-items-center rounded-xl bg-gold-500/10 text-gold-500">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="m3 9 9-5 9 5M5 9v10h14V9M9 19v-7m3 7v-7m3 7v-7M3 9h18"/></svg>
                        </span>
                        <div>
                            <p class="eyebrow">{{ __('International') }}</p>
                            <h3 class="font-serif text-xl font-bold text-heading">{{ __('Bank transfer') }}</h3>
                        </div>
                    </div>
                    <dl class="mt-5 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">{{ __('Beneficiary') }}</dt>
                            <dd class="mt-1 text-ink-900">{{ __('Dadaa Fifiawoto Nyamadi Foundation') }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">{{ __('Bank') }}</dt>
                            <dd class="mt-1 text-ink-900">{{ __('Available on request') }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">{{ __('SWIFT / details') }}</dt>
                            <dd class="mt-1 text-ink-700">{{ __('Request via the contact form so we can share the full set securely.') }}</dd>
                        </div>
                    </dl>
                    <a href="{{ route('contact') }}" class="mt-5 inline-flex items-center gap-1.5 text-sm font-semibold text-label hover:text-gold-500" wire:navigate>
                        {{ __('Request bank details') }}
                        <span aria-hidden="true">→</span>
                    </a>
                </article>

                {{-- Card / Online — coming soon (replaced by the online form once Paystack is configured) --}}
                @unless ($onlineGiving)
                <article class="reveal flex h-full flex-col rounded-3xl bg-surface p-7 shadow-[0_4px_20px_-10px_rgba(0,4,78,0.12)] ring-1 ring-brand-100" style="transition-delay: 200ms">
                    <div class="flex items-center gap-3">
                        <span class="grid size-11 place-items-center rounded-xl bg-brand-100 text-label">
                            <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2.5" y="6" width="19" height="12" rx="2"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.5 10h19"/></svg>
                        </span>
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-label">{{ __('Coming soon') }}</p>
                            <h3 class="font-serif text-xl font-bold text-heading">{{ __('Card / online') }}</h3>
                        </div>
                    </div>
                    <p class="mt-5 text-sm leading-relaxed text-ink-500">
                        {{ __('We\'re finalising a secure online payment processor for card and Apple/Google Pay. In the meantime, reach out and we\'ll arrange a one-time or recurring gift in the channel that\'s easiest for you.') }}
                    </p>
                    <a href="{{ route('contact') }}" class="mt-auto inline-flex items-center gap-1.5 pt-5 text-sm font-semibold text-label hover:text-gold-500" wire:navigate>
                        {{ __('Get notified when it\'s live') }}
                        <span aria-hidden="true">→</span>
                    </a>
                </article>
                @endunless
            </div>
        </div>
    </section>

    {{-- TRUST + RECURRING --}}
    <section class="section">
        <div class="mx-auto grid max-w-7xl gap-12 px-4 sm:px-6 lg:grid-cols-2 lg:items-center lg:gap-16 lg:px-8">
            <div class="reveal-left">
                <p class="eyebrow">{{ __('Stewardship') }}</p>
                <h2 class="section-title text-heading mt-3">{{ __('Where your money actually goes') }}</h2>
                <p class="mt-5 text-sm leading-relaxed text-ink-500 sm:text-base">
                    {{ __('The foundation is run by a small team of staff and volunteers. The board oversees how each gift is spent and a summary is shared with donors at the end of every programme. We don\'t pass funds through intermediaries.') }}
                </p>
                <ul class="mt-7 space-y-3 text-sm">
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 grid size-6 shrink-0 place-items-center rounded-full bg-gold-500/15 text-gold-500">
                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/></svg>
                        </span>
                        <span class="text-ink-700"><strong class="text-ink-900">{{ __('100% of restricted gifts') }}</strong> {{ __('go to the programme you nominate.') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 grid size-6 shrink-0 place-items-center rounded-full bg-gold-500/15 text-gold-500">
                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/></svg>
                        </span>
                        <span class="text-ink-700">{{ __('Every gift is') }} <strong class="text-ink-900">{{ __('logged, acknowledged, and receipted') }}</strong> {{ __('within a week.') }}</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 grid size-6 shrink-0 place-items-center rounded-full bg-gold-500/15 text-gold-500">
                            <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="m5 13 4 4L19 7"/></svg>
                        </span>
                        <span class="text-ink-700"><strong class="text-ink-900">{{ __('Annual impact report') }}</strong> {{ __('shared with every donor on the giving list.') }}</span>
                    </li>
                </ul>
            </div>

            <div class="reveal-right rounded-3xl bg-cream-100 p-8 ring-1 ring-brand-100 sm:p-10" style="transition-delay: 160ms">
                <p class="eyebrow">{{ __('Monthly giving') }}</p>
                <h3 class="mt-3 font-serif text-2xl text-heading sm:text-3xl">{{ __('Become a monthly partner') }}</h3>
                <p class="mt-4 text-sm leading-relaxed text-ink-500">
                    {{ __('Recurring gifts are the most powerful way to support the foundation\'s programmes — they let the team plan ahead and commit to longer-term care for families.') }}
                </p>
                <p class="mt-4 text-sm leading-relaxed text-ink-500">
                    {{ __('Tell us a comfortable monthly amount; we\'ll send back the setup details for whichever channel suits you.') }}
                </p>
                <a href="{{ route('contact') }}" class="mt-6 inline-flex items-center gap-1.5 rounded-2xl bg-brand-900 px-5 py-3 text-sm font-bold text-white transition hover:bg-gold-500" wire:navigate>
                    {{ __('Start monthly giving') }}
                    <span aria-hidden="true">→</span>
                </a>
            </div>
        </div>
    </section>

    {{-- CONTACT REASSURANCE --}}
    <section class="section bg-brand-900 text-white">
        <div class="mx-auto flex max-w-5xl flex-col items-center justify-between gap-6 px-4 text-center sm:px-6 lg:flex-row lg:text-left lg:px-8">
            <div>
                <p class="eyebrow eyebrow-light">{{ __('Questions?') }}</p>
                <h2 class="mt-2 font-serif text-2xl sm:text-3xl">{{ __('We\'re happy to walk you through any of this.') }}</h2>
                <p class="mt-3 max-w-2xl text-sm leading-relaxed text-white/80">
                    {{ __('Email') }} <a href="mailto:{{ config('notifications.admin_email') }}" class="font-semibold text-gold-300 hover:text-white">{{ config('notifications.admin_email') }}</a> {{ __('or use the contact form. We typically reply within one working day.') }}
                </p>
            </div>
            <a href="{{ route('contact') }}" class="btn btn-primary btn-on-dark shrink-0" wire:navigate>
                {{ __('Contact the foundation') }}
                <span aria-hidden="true">→</span>
            </a>
        </div>
    </section>

    <livewire:site.newsletter-signup source="donate" />
</x-layouts::site>
