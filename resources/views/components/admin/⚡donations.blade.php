<?php

use App\Enums\DonationStatus;
use App\Enums\PaymentMethod;
use App\Mail\DonationReceipt;
use App\Mail\GivingStatementMail;
use App\Models\Donation;
use App\Models\Event;
use App\Services\GivingStatementService;
use App\Support\Audit;
use App\Support\CsvCell;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

new class extends Component
{
    use WithPagination;

    public ?int $editingId = null;

    public bool $showForm = false;

    public ?int $confirmDeleteId = null;

    public ?string $flashMessage = null;

    // Filters
    public string $eventFilter = '';

    public string $fromDate = '';

    public string $toDate = '';

    public string $search = '';

    public string $statusFilter = '';

    // Annual giving statements
    public bool $showStatements = false;

    public int $statementYear = 0;

    // Form fields
    #[Validate('required|string|max:120')]
    public string $donor_name = '';

    #[Validate('nullable|email|max:255')]
    public string $donor_email = '';

    #[Validate('required|numeric|min:0.01|max:1000000')]
    public string $amount = '';

    /** Always the base currency (config "app.currency"); see rules(). */
    public string $currency = 'USD';

    #[Validate('required|string|max:40')]
    public string $payment_method = 'mobile_money';

    #[Validate('nullable|integer|exists:events,id')]
    public ?int $event_id = null;

    #[Validate('required|date')]
    public string $received_at = '';

    #[Validate('nullable|string|max:120')]
    public string $external_reference = '';

    #[Validate('nullable|string|max:2000')]
    public string $notes = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'view'), 403);

        $this->currency = Money::baseCurrency();
        $lastYear = (int) now()->subYear()->format('Y');
        $this->statementYear = in_array($lastYear, $this->statementYears, true) ? $lastYear : $this->statementYears[0];
    }

    /**
     * The foundation reports in a single base currency, so a gift may only
     * be recorded in that currency.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function rules(): array
    {
        return [
            'currency' => ['required', 'string', Rule::in([Money::baseCurrency()])],
        ];
    }

    public function startCreate(): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'create'), 403);

        $this->resetForm();
        $this->editingId = null;
        $this->received_at = now()->toDateString();
        $this->payment_method = PaymentMethod::MobileMoney->value;
        $this->showForm = true;
    }

    public function startEdit(int $id): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'update'), 403);

        $d = Donation::query()->anyStatus()->findOrFail($id);
        $this->editingId = $d->id;
        $this->donor_name = $d->donor_name;
        $this->donor_email = (string) $d->donor_email;
        $this->amount = number_format($d->amount_cents / 100, 2, '.', '');
        $this->currency = $d->currency;
        $this->payment_method = $d->payment_method;
        $this->event_id = $d->event_id;
        $this->received_at = $d->received_at->toDateString();
        $this->external_reference = (string) $d->external_reference;
        $this->notes = (string) $d->notes;
        $this->showForm = true;
        $this->resetErrorBag();
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function save(): void
    {
        abort_unless(auth()->user()?->canDo('donations', $this->editingId ? 'update' : 'create'), 403);

        $data = $this->validate();

        $payload = [
            'donor_name' => $data['donor_name'],
            'donor_email' => $data['donor_email'] ?: null,
            'amount_cents' => (int) round(((float) $data['amount']) * 100),
            'currency' => strtoupper($data['currency']),
            'payment_method' => $data['payment_method'],
            'event_id' => $data['event_id'] ?: null,
            'received_at' => $data['received_at'],
            'external_reference' => $data['external_reference'] ?: null,
            'notes' => $data['notes'] ?: null,
        ];

        if ($this->editingId) {
            // Save through the model so the received_at date cast is applied consistently.
            $donation = Donation::query()->anyStatus()->findOrFail($this->editingId);
            $donation->update($payload);
            if ($changes = Audit::changes($donation, ['amount_cents', 'currency', 'payment_method', 'event_id', 'received_at', 'donor_name'])) {
                Audit::record('donation.updated', "Updated the gift from {$donation->donor_name}.", $donation, $changes);
            }
            $this->flashMessage = "Updated gift from {$data['donor_name']}.";
        } else {
            $donation = Donation::query()->create($payload + ['recorded_by' => auth()->id()]);
            Audit::record('donation.created', "Recorded a gift of {$donation->currency} ".number_format($donation->amount_cents / 100, 2)." from {$donation->donor_name}.", $donation, [
                'amount_cents' => $donation->amount_cents,
                'currency' => $donation->currency,
                'payment_method' => $donation->payment_method,
            ]);
            $this->flashMessage = "Recorded gift from {$data['donor_name']}.";

            // Never email a receipt for a zero/missing amount (e.g. a malformed import).
            if (filled($donation->donor_email) && $donation->amount_cents > 0) {
                Mail::queue(new DonationReceipt($donation->fresh('event')));
                $this->flashMessage .= ' Receipt emailed.';
            }
        }

        $this->resetForm();
    }

    public function askDelete(int $id): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'delete'), 403);

        $this->confirmDeleteId = $id;
    }

    public function cancelDelete(): void
    {
        $this->confirmDeleteId = null;
    }

    public function delete(int $id): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'delete'), 403);

        $d = Donation::query()->anyStatus()->findOrFail($id);
        $name = $d->donor_name;
        $d->delete();

        Audit::record('donation.deleted', "Deleted the gift of {$d->currency} ".number_format($d->amount_cents / 100, 2)." from {$name}.", $d, [
            'amount_cents' => $d->amount_cents,
            'currency' => $d->currency,
            'received_at' => $d->received_at?->toDateString(),
        ]);

        $this->confirmDeleteId = null;
        $this->flashMessage = "Deleted gift from {$name}.";
    }

    /**
     * Exporting donor PII is a reporting action, so it requires reports.export
     * in addition to the donations.view needed to open the page.
     */
    public function exportCsv(): StreamedResponse
    {
        abort_unless(auth()->user()?->canDo('donations', 'view') && auth()->user()->canDo('reports', 'export'), 403);

        $query = $this->buildQuery();
        $rows = $query->orderBy('received_at')->get();

        $filename = 'donations-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Received at', 'Donor name', 'Donor email', 'Amount', 'Currency', 'Payment method', 'Status', 'Event', 'External reference', 'Notes']);
            foreach ($rows as $d) {
                fputcsv($out, CsvCell::row([
                    $d->received_at?->toDateString(),
                    $d->donor_name,
                    $d->donor_email,
                    number_format($d->amount_cents / 100, 2),
                    $d->currency,
                    $d->payment_method,
                    $d->status->label(),
                    $d->event?->title,
                    $d->external_reference,
                    $d->notes,
                ]));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function updatedEventFilter(): void
    {
        $this->resetPage();
    }

    public function updatedFromDate(): void
    {
        $this->resetPage();
    }

    public function updatedToDate(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function openStatements(): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'view'), 403);

        $this->showStatements = true;
    }

    public function closeStatements(): void
    {
        $this->showStatements = false;
    }

    /**
     * Download one donor's annual giving statement as a PDF.
     */
    public function downloadStatement(string $email, GivingStatementService $statements): StreamedResponse
    {
        abort_unless(auth()->user()?->canDo('donations', 'view'), 403);

        $year = $this->validatedStatementYear();
        $pdf = $statements->pdf($email, $year);
        abort_if($pdf === null, 404);

        return response()->streamDownload(fn () => print ($pdf->output()), GivingStatementService::filename($email, $year), [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * Queue one donor's statement email.
     */
    public function emailStatement(string $email, GivingStatementService $statements): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'update'), 403);

        $year = $this->validatedStatementYear();
        $donor = $statements->donors($year)->firstWhere('email', mb_strtolower(trim($email)));
        abort_if($donor === null, 404);

        Mail::queue(new GivingStatementMail($donor['email'], $donor['name'], $year));

        Audit::record('donation.statements_emailed', "Emailed the {$year} giving statement to {$donor['name']}.", null, [
            'year' => $year,
            'recipients' => 1,
        ]);

        $this->flashMessage = "Queued the {$year} statement for {$donor['name']}.";
    }

    /**
     * Queue a statement email for every donor who gave (with an email address) in the year.
     */
    public function emailAllStatements(GivingStatementService $statements): void
    {
        abort_unless(auth()->user()?->canDo('donations', 'update'), 403);

        $year = $this->validatedStatementYear();
        $donors = $statements->donors($year);

        foreach ($donors as $donor) {
            Mail::queue(new GivingStatementMail($donor['email'], $donor['name'], $year));
        }

        Audit::record('donation.statements_emailed', "Emailed the {$year} giving statement to {$donors->count()} donor(s).", null, [
            'year' => $year,
            'recipients' => $donors->count(),
        ]);

        $this->flashMessage = "Queued {$year} statements for {$donors->count()} donor(s).";
    }

    protected function validatedStatementYear(): int
    {
        $this->validateOnly('statementYear', ['statementYear' => ['required', 'integer', 'min:2000', 'max:'.now()->format('Y')]]);

        return $this->statementYear;
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{email: string, name: string, gift_count: int, totals: array<string, int>}>
     */
    #[Computed]
    public function statementDonors()
    {
        if (! $this->showStatements) {
            return collect();
        }

        return app(GivingStatementService::class)->donors($this->statementYear);
    }

    /**
     * @return array<int, int>
     */
    #[Computed]
    public function statementYears(): array
    {
        return app(GivingStatementService::class)->years();
    }

    protected function resetForm(): void
    {
        $this->editingId = null;
        $this->reset([
            'donor_name', 'donor_email', 'amount', 'payment_method', 'event_id',
            'external_reference', 'notes', 'showForm',
        ]);
        $this->currency = Money::baseCurrency();
        $this->payment_method = PaymentMethod::MobileMoney->value;
        $this->resetErrorBag();
    }

    /**
     * @return Builder<Donation>
     */
    protected function buildQuery()
    {
        $query = Donation::query()->anyStatus()->with('event');

        if ($status = DonationStatus::tryFrom($this->statusFilter)) {
            $query->where('status', $status->value);
        }

        if (filled($this->eventFilter)) {
            $query->where('event_id', $this->eventFilter);
        }

        if ($from = $this->parsedDate($this->fromDate)) {
            $query->whereDate('received_at', '>=', $from);
        }

        if ($to = $this->parsedDate($this->toDate)) {
            $query->whereDate('received_at', '<=', $to);
        }

        if (filled($this->search)) {
            $needle = '%'.$this->search.'%';
            $query->where(function ($q) use ($needle) {
                $q->where('donor_name', 'like', $needle)
                    ->orWhere('donor_email', 'like', $needle)
                    ->orWhere('external_reference', 'like', $needle);
            });
        }

        return $query;
    }

    /**
     * Normalise a filter date to Y-m-d, ignoring anything that is not a valid date.
     */
    protected function parsedDate(string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    #[Computed]
    public function donations()
    {
        return $this->buildQuery()->latest('received_at')->latest('id')->paginate(15);
    }

    #[Computed]
    public function totals(): array
    {
        // Money totals only ever include completed gifts; pending/failed online attempts are listed but not counted.
        $filtered = (int) $this->buildQuery()->where('status', DonationStatus::Succeeded->value)->inBaseCurrency()->sum('amount_cents');
        $all = (int) Donation::query()->inBaseCurrency()->sum('amount_cents');

        return [
            'filtered' => $filtered,
            'all' => $all,
            'count' => (int) $this->buildQuery()->count(),
            'all_count' => Donation::query()->count(),
        ];
    }

    #[Computed]
    public function eventOptions(): array
    {
        return Event::query()
            ->orderBy('starts_at', 'desc')
            ->pluck('title', 'id')
            ->all();
    }
}; ?>

<div class="space-y-6">
    {{-- Stats --}}
    <div class="grid gap-4 sm:grid-cols-3">
        <article class="rounded-2xl border border-cream-300 bg-surface p-5">
            <p class="font-sans text-xs font-semibold uppercase tracking-[0.18em] text-label">Total recorded</p>
            <p class="mt-2 font-serif text-3xl font-bold text-ink-900">{{ \App\Support\Money::fromCents($this->totals['all']) }}</p>
        </article>
        <article class="rounded-2xl border border-cream-300 bg-surface p-5">
            <p class="font-sans text-xs font-semibold uppercase tracking-[0.18em] text-label">In current view</p>
            <p class="mt-2 font-serif text-3xl font-bold text-ink-900">{{ \App\Support\Money::fromCents($this->totals['filtered']) }}</p>
            <p class="mt-1 text-xs text-ink-500">{{ $this->totals['count'] }} gift(s) match the filters</p>
        </article>
        <article class="rounded-2xl border border-cream-300 bg-surface p-5">
            <p class="font-sans text-xs font-semibold uppercase tracking-[0.18em] text-label">Gifts logged</p>
            <p class="mt-2 font-serif text-3xl font-bold text-ink-900">{{ $this->totals['all_count'] }}</p>
            <p class="mt-1 text-xs text-ink-500">Use the actions menu to export CSV</p>
        </article>
    </div>

    <x-admin.section-header
        title="Recorded gifts"
        :subtitle="$this->totals['count'].' gift(s) in view · '.\App\Support\Money::fromCents($this->totals['filtered']).' total'"
    >
        <x-slot:actions>
            <select wire:model.live="eventFilter" class="rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs font-semibold text-ink-700 transition hover:border-heading hover:text-heading focus:border-heading focus:outline-none focus:ring-2 focus:ring-heading/15">
                <option value="">All events</option>
                @foreach ($this->eventOptions as $id => $title)
                    <option value="{{ $id }}">{{ $title }}</option>
                @endforeach
            </select>
            <select wire:model.live="statusFilter" title="Payment status" class="rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs font-semibold text-ink-700 transition hover:border-heading hover:text-heading focus:border-heading focus:outline-none focus:ring-2 focus:ring-heading/15">
                <option value="">All statuses</option>
                @foreach (\App\Enums\DonationStatus::options() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <input type="date" wire:model.live="fromDate" title="From date" class="rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs text-ink-700 focus:border-heading focus:outline-none focus:ring-2 focus:ring-heading/15">
            <input type="date" wire:model.live="toDate" title="To date" class="rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs text-ink-700 focus:border-heading focus:outline-none focus:ring-2 focus:ring-heading/15">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Name, email, reference" class="w-56 rounded-xl border border-cream-300 bg-surface px-3 py-2 text-xs text-ink-900 placeholder-ink-500/70 focus:border-heading focus:outline-none focus:ring-2 focus:ring-heading/15">
            <button type="button" wire:click="startCreate" class="btn btn-primary gap-2 px-4 py-2 text-xs">
                <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                Record donation
            </button>
            <a href="{{ route('admin.reports.index') }}" wire:navigate class="btn btn-ghost gap-2 px-4 py-2 text-xs">
                <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3v18h18M7 14l4-4 4 4 5-6"/></svg>
                Reports
            </a>
            <x-admin.actions-menu>
                <button type="button" wire:click="exportCsv" @click="open = false" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-ink-700 transition hover:bg-cream-100 hover:text-heading">
                    <svg class="size-4 text-heading" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2M7 11l5 5 5-5M12 4v12"/></svg>
                    Download CSV
                </button>
                <button type="button" wire:click="openStatements" @click="open = false" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-ink-700 transition hover:bg-cream-100 hover:text-heading">
                    <svg class="size-4 text-heading" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6M7 3h7l5 5v11a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/></svg>
                    Annual statements
                </button>
                @if (filled($eventFilter) || filled($fromDate) || filled($toDate) || filled($search) || filled($statusFilter))
                    <button type="button" wire:click="$reset('eventFilter','fromDate','toDate','search','statusFilter')" @click="open = false" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-ink-700 transition hover:bg-cream-100 hover:text-heading">
                        <svg class="size-4 text-ink-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
                        Clear all filters
                    </button>
                @endif
            </x-admin.actions-menu>
        </x-slot:actions>
    </x-admin.section-header>

    @if ($flashMessage)
        <div role="status" class="flex items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
            <span>{{ $flashMessage }}</span>
            <button type="button" wire:click="$set('flashMessage', null)" class="text-green-700 hover:text-green-900" aria-label="Dismiss">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
            </button>
        </div>
    @endif

    <x-admin.modal :show="$showForm" :title="$editingId ? 'Edit donation' : 'Record a donation'" onClose="cancel">
        <form wire:submit="save" class="space-y-5">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Donor name</label>
                    <input type="text" wire:model="donor_name" required class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                    @error('donor_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Donor email <span class="font-normal normal-case tracking-normal text-ink-500">(optional)</span></label>
                    <input type="email" wire:model="donor_email" class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                    @error('donor_email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Amount</label>
                    <input type="number" step="0.01" min="0.01" wire:model="amount" required class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                    @error('amount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Currency</label>
                    <input type="text" value="{{ $currency }}" readonly aria-readonly="true" title="All gifts are recorded in the foundation's base currency" class="mt-2 block w-full cursor-not-allowed rounded-lg border border-cream-300 bg-cream-100 px-3 py-2.5 text-sm uppercase text-ink-700">
                    @error('currency') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Payment method</label>
                    <select wire:model.live="payment_method" required class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                        @foreach (\App\Enums\PaymentMethod::options() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @php $methodEnum = \App\Enums\PaymentMethod::tryFrom($payment_method); @endphp
                    @if ($methodEnum)
                        <p class="mt-1 text-xs text-ink-500">Reference hint: {{ $methodEnum->referenceHint() }}</p>
                    @endif
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Event <span class="font-normal normal-case tracking-normal text-ink-500">(optional)</span></label>
                    <select wire:model="event_id" class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                        <option value="">Unallocated</option>
                        @foreach ($this->eventOptions as $id => $title)
                            <option value="{{ $id }}">{{ $title }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Received on</label>
                    <input type="date" wire:model="received_at" required class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                    @error('received_at') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">External reference <span class="font-normal normal-case tracking-normal text-ink-500">(processor id, cheque #)</span></label>
                <input type="text" wire:model="external_reference" class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
            </div>

            <div>
                <label class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Notes</label>
                <textarea wire:model="notes" rows="3" class="mt-2 block w-full rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30"></textarea>
            </div>

            <div class="flex flex-wrap gap-3 pt-2">
                <button type="submit" wire:loading.attr="disabled" class="btn btn-primary disabled:opacity-60 px-6 py-3 text-sm">
                    {{ $editingId ? 'Save changes' : 'Record donation' }}
                </button>
                <button type="button" wire:click="cancel" class="btn btn-ghost px-6 py-3 text-sm">
                    Cancel
                </button>
            </div>
        </form>
    </x-admin.modal>

    <x-admin.modal :show="$showStatements" title="Annual giving statements" subtitle="One PDF per donor (matched by email) listing that year's completed gifts." onClose="closeStatements" size="xl">
        <div class="space-y-5">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <label for="statement-year" class="block text-xs font-semibold uppercase tracking-[0.22em] text-label">Year</label>
                    <select id="statement-year" wire:model.live="statementYear" class="mt-2 rounded-lg border border-cream-300 bg-surface px-3 py-2.5 text-sm text-ink-900 focus:border-gold-500 focus:outline-none focus:ring-2 focus:ring-gold-500/30">
                        @foreach ($this->statementYears as $year)
                            <option value="{{ $year }}">{{ $year }}</option>
                        @endforeach
                    </select>
                    @error('statementYear') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                @if (auth()->user()->canDo('donations', 'update') && $this->statementDonors->isNotEmpty())
                    <button type="button" wire:click="emailAllStatements" wire:confirm="Email a {{ $statementYear }} statement to all {{ $this->statementDonors->count() }} donor(s)?" wire:loading.attr="disabled" class="btn btn-primary gap-2 px-4 py-2 text-xs disabled:opacity-60">
                        Email all ({{ $this->statementDonors->count() }})
                    </button>
                @endif
            </div>

            <p class="text-xs text-ink-500">Gifts without a donor email can't be matched to a statement and are left out.</p>

            @if ($this->statementDonors->isEmpty())
                <div class="rounded-2xl border border-cream-300 p-8 text-center text-sm text-ink-500">No completed gifts with a donor email in {{ $statementYear }}.</div>
            @else
                <div class="overflow-hidden rounded-2xl border border-cream-300">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-cream-100/60 text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">
                            <tr>
                                <th class="px-4 py-3">Donor</th>
                                <th class="px-4 py-3 text-right">Gifts</th>
                                <th class="px-4 py-3 text-right">Total</th>
                                <th class="px-4 py-3 text-right">Statement</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-cream-200">
                            @foreach ($this->statementDonors as $donor)
                                <tr wire:key="statement-{{ $donor['email'] }}">
                                    <td class="px-4 py-3">
                                        <p class="font-semibold text-ink-900">{{ $donor['name'] }}</p>
                                        <p class="text-xs text-ink-500">{{ $donor['email'] }}</p>
                                    </td>
                                    <td class="px-4 py-3 text-right text-ink-700">{{ $donor['gift_count'] }}</td>
                                    <td class="px-4 py-3 text-right font-semibold text-ink-900">
                                        @foreach ($donor['totals'] as $currency => $cents)
                                            <span class="block">{{ $currency }} {{ number_format($cents / 100, 2) }}</span>
                                        @endforeach
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="flex flex-wrap justify-end gap-2">
                                            <button type="button" wire:click="downloadStatement(@js($donor['email']))" class="btn btn-ghost px-3 py-1.5 text-xs">Download PDF</button>
                                            @if (auth()->user()->canDo('donations', 'update'))
                                                <button type="button" wire:click="emailStatement(@js($donor['email']))" wire:loading.attr="disabled" class="btn btn-ghost px-3 py-1.5 text-xs">Email statement</button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </x-admin.modal>

    {{-- Table --}}
    <div class="overflow-hidden rounded-3xl border border-cream-300 bg-surface shadow-[0_8px_30px_-15px_rgba(0,4,78,0.08)]">
        @if ($this->donations->isEmpty())
            <div class="p-10 text-center text-sm text-ink-500">No donations match the current filters.</div>
        @else
            <table class="w-full text-left text-sm">
                <thead class="bg-cream-100/60 text-xs font-semibold uppercase tracking-[0.18em] text-ink-500">
                    <tr class="transition hover:bg-cream-100/40">
                        <th class="px-6 py-3">Received</th>
                        <th class="px-6 py-3">Donor</th>
                        <th class="px-6 py-3 text-right">Amount</th>
                        <th class="px-6 py-3">Event</th>
                        <th class="px-6 py-3">Method</th>
                        <th class="px-6 py-3">Status</th>
                        <th class="px-6 py-3 text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-cream-200 text-sm">
                    @foreach ($this->donations as $d)
                        <tr class="transition hover:bg-cream-100/40">
                            <td class="px-6 py-4 text-ink-700">{{ $d->received_at?->format('M j, Y') }}</td>
                            <td class="px-6 py-4">
                                <p class="font-semibold text-ink-900">{{ $d->donor_name }}</p>
                                @if ($d->donor_email)
                                    <p class="text-xs text-ink-500">{{ $d->donor_email }}</p>
                                @endif
                                @if ($d->external_reference)
                                    <p class="mt-1 text-xs text-ink-500">Ref: {{ $d->external_reference }}</p>
                                @endif
                            </td>
                            <td class="px-6 py-4 text-right font-semibold text-ink-900">
                                {{ $d->currency }} {{ number_format($d->amount_cents / 100, 2) }}
                            </td>
                            <td class="px-6 py-4 text-ink-700">{{ $d->event?->title ?? '—' }}</td>
                            <td class="px-6 py-4 text-ink-700">{{ \App\Enums\PaymentMethod::tryFrom($d->payment_method)?->label() ?? $d->payment_method }}</td>
                            <td class="px-6 py-4">
                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 {{ $d->status->badgeClasses() }}">{{ $d->status->label() }}</span>
                                @if ($d->paid_at)
                                    <p class="mt-1 text-xs text-ink-500">Paid online {{ $d->paid_at->format('M j, g:i A') }}</p>
                                @endif
                            </td>
                            <td class="px-6 py-4">
                                <div class="flex items-center justify-end">
                                    @if ($confirmDeleteId === $d->id)
                                        <div class="flex flex-wrap items-center gap-2">
                                            <button type="button" wire:click="delete({{ $d->id }})" class="inline-flex items-center rounded-lg bg-red-600 px-3 py-1.5 text-xs font-bold text-white transition hover:bg-red-700">Confirm delete</button>
                                            <button type="button" wire:click="cancelDelete" class="btn btn-ghost px-3 py-1.5 text-xs">Cancel</button>
                                        </div>
                                    @else
                                        <x-admin.actions-menu>
                                            <button type="button" wire:click="startEdit({{ $d->id }})" @click="open = false" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-ink-700 transition hover:bg-cream-100 hover:text-heading">
                                                <svg class="size-4 text-ink-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487a2.06 2.06 0 1 1 2.915 2.914L7.5 19.679l-4 1 1-4L16.862 4.487Z"/></svg>
                                                Edit
                                            </button>
                                            <button type="button" wire:click="askDelete({{ $d->id }})" @click="open = false" class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm text-red-600 transition hover:bg-red-50">
                                                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2m3 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6h14Z"/></svg>
                                                Delete
                                            </button>
                                        </x-admin.actions-menu>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    <div>{{ $this->donations->links() }}</div>
</div>
