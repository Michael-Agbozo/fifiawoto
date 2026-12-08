<?php

namespace App\Services;

use App\Models\Donation;
use App\Support\SiteSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Annual giving statements: one PDF per donor (matched by email, ignoring case)
 * listing that calendar year's completed gifts.
 */
class GivingStatementService
{
    /**
     * Donors with at least one completed, emailed gift in the year, largest givers first.
     *
     * @return Collection<int, array{email: string, name: string, gift_count: int, totals: array<string, int>}>
     */
    public function donors(int $year): Collection
    {
        return $this->yearQuery($year)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get(['donor_name', 'donor_email', 'amount_cents', 'currency'])
            ->groupBy(fn (Donation $donation): string => Str::lower(trim((string) $donation->donor_email)))
            ->map(fn (Collection $gifts, string $email): array => [
                'email' => $email,
                // Most recent name used, in case the donor's spelling changed during the year.
                'name' => (string) $gifts->first()->donor_name,
                'gift_count' => $gifts->count(),
                'totals' => $this->totalsByCurrency($gifts),
            ])
            ->sortByDesc(fn (array $donor): int => array_sum($donor['totals']))
            ->values();
    }

    /**
     * One donor's completed gifts in the year, oldest first.
     *
     * @return Collection<int, Donation>
     */
    public function gifts(string $email, int $year): Collection
    {
        return $this->yearQuery($year)
            ->whereRaw('LOWER(TRIM(donor_email)) = ?', [Str::lower(trim($email))])
            ->with('event')
            ->orderBy('received_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Donation>  $gifts
     * @return array<string, int> total minor units keyed by currency
     */
    public function totalsByCurrency(Collection $gifts): array
    {
        return $gifts
            ->groupBy(fn (Donation $donation): string => strtoupper($donation->currency))
            ->map(fn (Collection $group): int => (int) $group->sum('amount_cents'))
            ->sortKeys()
            ->all();
    }

    /**
     * Render the statement PDF, or null when the donor gave nothing that year.
     */
    public function pdf(string $email, int $year): ?DomPdf
    {
        $gifts = $this->gifts($email, $year);

        if ($gifts->isEmpty()) {
            return null;
        }

        return Pdf::loadView('reports.giving-statement', [
            'year' => $year,
            'donorName' => (string) $gifts->last()->donor_name,
            'donorEmail' => (string) $gifts->last()->donor_email,
            'gifts' => $gifts,
            'totals' => $this->totalsByCurrency($gifts),
            'foundation' => [
                'name' => 'Dadaa Fifiawoto Nyamadi Foundation',
                'email' => (string) SiteSettings::get('contact_email'),
                'phone' => (string) SiteSettings::get('phone'),
                'website' => (string) config('app.url'),
            ],
            'generatedAt' => now(),
        ])->setPaper('a4', 'portrait');
    }

    public static function filename(string $email, int $year): string
    {
        return 'giving-statement-'.$year.'-'.Str::slug(Str::before($email, '@')).'.pdf';
    }

    /**
     * Years that have completed gifts, newest first, always including the current year.
     *
     * @return array<int, int>
     */
    public function years(): array
    {
        $currentYear = (int) now()->format('Y');
        $earliest = Donation::query()->min('received_at');
        $firstYear = $earliest ? min((int) substr((string) $earliest, 0, 4), $currentYear) : $currentYear;

        return range($currentYear, $firstYear);
    }

    /**
     * Completed gifts (the model's default scope) with an email, received in the year.
     *
     * @return Builder<Donation>
     */
    protected function yearQuery(int $year): Builder
    {
        return Donation::query()
            ->whereNotNull('donor_email')
            ->where('donor_email', '!=', '')
            ->where('received_at', '>=', sprintf('%04d-01-01', $year))
            ->where('received_at', '<', sprintf('%04d-01-01', $year + 1));
    }
}
