<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $year }} giving statement</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1a1a2e; margin: 0; padding: 0; }
        .page { padding: 34px 40px; }
        .header { width: 100%; border-collapse: collapse; margin-bottom: 26px; }
        .header td { vertical-align: top; }
        .org-name { font-size: 15px; font-weight: bold; color: #00044e; }
        .org-meta { color: #4a4a66; font-size: 9px; margin-top: 3px; line-height: 1.5; }
        h1 { font-size: 22px; margin: 0; color: #00044e; text-align: right; }
        .year { color: #c1932b; font-size: 11px; text-align: right; font-weight: bold; letter-spacing: 0.18em; text-transform: uppercase; margin-top: 4px; }
        .label { color: #00044e; font-size: 8px; text-transform: uppercase; letter-spacing: 0.18em; font-weight: bold; }
        .donor { margin-bottom: 22px; }
        .donor-name { font-size: 13px; font-weight: bold; margin-top: 4px; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.data th, table.data td { border-bottom: 1px solid #e6e1d4; padding: 6px 8px; text-align: left; font-size: 10px; }
        table.data thead th { background: #f5efe1; color: #00044e; text-transform: uppercase; font-size: 8px; letter-spacing: 0.18em; }
        table.data .amount { text-align: right; white-space: nowrap; }
        table.data tfoot td { font-weight: bold; border-bottom: none; border-top: 2px solid #00044e; font-size: 11px; }
        .note { margin-top: 26px; line-height: 1.6; color: #33334d; }
        .footer { margin-top: 30px; color: #6b6b85; font-size: 8px; border-top: 1px solid #e6e1d4; padding-top: 8px; }
    </style>
</head>
<body>
<div class="page">
    <table class="header">
        <tr>
            <td>
                <div class="org-name">{{ $foundation['name'] }}</div>
                <div class="org-meta">
                    @if ($foundation['email']){{ $foundation['email'] }}<br>@endif
                    @if ($foundation['phone']){{ $foundation['phone'] }}<br>@endif
                    {{ $foundation['website'] }}
                </div>
            </td>
            <td>
                <h1>Annual giving statement</h1>
                <div class="year">{{ $year }}</div>
            </td>
        </tr>
    </table>

    <div class="donor">
        <div class="label">Prepared for</div>
        <div class="donor-name">{{ $donorName }}</div>
        <div class="org-meta">{{ $donorEmail }}</div>
    </div>

    <table class="data">
        <thead>
            <tr>
                <th>Date</th>
                <th>Method</th>
                <th>Reference</th>
                <th>Designated to</th>
                <th class="amount">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($gifts as $gift)
                <tr>
                    <td>{{ $gift->received_at?->format('M j, Y') }}</td>
                    <td>{{ \App\Enums\PaymentMethod::tryFrom($gift->payment_method)?->label() ?? $gift->payment_method }}</td>
                    <td>{{ $gift->external_reference ?: '—' }}</td>
                    <td>{{ $gift->event?->title ?? 'General fund' }}</td>
                    <td class="amount">{{ $gift->currency }} {{ number_format($gift->amount_cents / 100, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            @foreach ($totals as $currency => $cents)
                <tr>
                    <td colspan="4">Total given in {{ $year }}{{ count($totals) > 1 ? ' ('.$currency.')' : '' }}</td>
                    <td class="amount">{{ $currency }} {{ number_format($cents / 100, 2) }}</td>
                </tr>
            @endforeach
        </tfoot>
    </table>

    <div class="note">
        <p>Dear {{ $donorName }},</p>
        <p>Thank you for your generosity in {{ $year }}. Your gifts helped the foundation support widows, children and families through education, health care, livelihood programmes and community outreach.</p>
        <p>This statement confirms the gifts listed above, as recorded by the foundation. No goods or services were provided in exchange for these contributions.</p>
        <p>With gratitude,<br>{{ $foundation['name'] }}</p>
    </div>

    <div class="footer">
        Generated {{ $generatedAt->format('M j, Y') }}. Please keep this statement for your records. If any detail looks wrong, contact us{{ $foundation['email'] ? ' at '.$foundation['email'] : '' }}.
    </div>
</div>
</body>
</html>
