<x-filament-widgets::widget>
    <x-filament::section heading="Spending by category" :description="$month">
        @if ($byCategory === [])
            <p style="color: var(--gray-500); font-size: .875rem">No receipts this month yet.</p>
        @else
            <div style="display: grid; gap: .5rem">
                @foreach ($byCategory as $name => $amount)
                    @php $share = $total > 0 ? $amount / $total * 100 : 0; @endphp
                    <div style="display: grid; grid-template-columns: 9rem 1fr 5.5rem; align-items: center; gap: .75rem; font-size: .875rem"
                         title="{{ $name }}: {{ number_format($amount, 2) }} € — {{ number_format($share, 1) }}% of the month">
                        <div style="color: var(--gray-700); overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ $name }}</div>
                        <div style="height: .5rem; border-radius: 9999px; background: #e9e8e4">
                            <div style="height: .5rem; border-radius: 9999px; background: #2a78d6; width: {{ $max > 0 ? max(1.5, round($amount / $max * 100, 2)) : 0 }}%"></div>
                        </div>
                        <div style="color: var(--gray-950); text-align: right; font-variant-numeric: tabular-nums">{{ number_format($amount, 2) }} €</div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
