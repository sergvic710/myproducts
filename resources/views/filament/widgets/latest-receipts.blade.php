@php
    $th = 'padding: .5rem 1rem; font-size: .75rem; text-transform: uppercase; color: var(--gray-700); background: var(--gray-50); font-weight: 600';
    $td = 'padding: .5rem 1rem; font-size: .875rem; color: var(--gray-600)';
@endphp

<x-filament-widgets::widget>
    <x-filament::section heading="Latest receipts">
        @if ($receipts === [])
            <p style="color: var(--gray-500); font-size: .875rem">Nothing uploaded yet. Send a receipt to the Telegram bot.</p>
        @else
            <div style="overflow-x: auto">
                <table style="width: 100%; text-align: left; border-collapse: collapse">
                    <thead>
                        <tr>
                            <th style="{{ $th }}">Date</th>
                            <th style="{{ $th }}">Shop</th>
                            <th style="{{ $th }}; text-align: right">Items</th>
                            <th style="{{ $th }}; text-align: right">Total</th>
                            <th style="{{ $th }}">Received</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($receipts as $receipt)
                            <tr style="{{ $loop->last ? '' : 'border-bottom: 1px solid var(--gray-100)' }}">
                                <td style="{{ $td }}; color: var(--gray-950)">{{ $receipt['date'] }}</td>
                                <td style="{{ $td }}">{{ $receipt['shop'] }}</td>
                                <td style="{{ $td }}; text-align: right; font-variant-numeric: tabular-nums">{{ $receipt['items'] }}</td>
                                <td style="{{ $td }}; text-align: right; font-variant-numeric: tabular-nums; color: var(--gray-950)">{{ number_format($receipt['total'], 2) }} €</td>
                                <td style="{{ $td }}" title="{{ $receipt['filename'] }}">{{ $receipt['receivedAt']->diffForHumans() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
