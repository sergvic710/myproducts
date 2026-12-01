<x-filament-widgets::widget>
    <x-filament::section heading="Time to buy" :description="$list->trackedCount.' watched'">
        @if ($items === [])
            <p style="color: var(--gray-500); font-size: .875rem">
                {{-- An empty list alone cannot tell these two apart. --}}
                @if ($list->trackedCount === 0)
                    No products are watched yet. Tick <b>Time to buy</b> for the ones you want
                    reminders about in <a href="{{ \App\Filament\Resources\ProductResource::getUrl() }}" style="color: var(--primary-600); text-decoration: underline">Products</a>.
                @elseif ($list->candidateCount === 0)
                    Nothing is predictable yet — a product needs
                    {{ config('shoplist.min_purchases') }} purchases on different days first.
                @else
                    Nothing is due today.
                @endif
            </p>
        @else
            <ul>
                @foreach ($items as $item)
                    <li style="display: flex; align-items: center; justify-content: space-between; gap: .75rem; padding: .5rem 0; {{ $loop->first ? '' : 'border-top: 1px solid var(--gray-100)' }}">
                        <div style="min-width: 0">
                            <div style="color: var(--gray-950); font-size: .875rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ $item->name }}</div>
                            <div style="color: var(--gray-500); font-size: .75rem">
                                every {{ $item->intervalDays }} d · last bought {{ $item->lastPurchase->format('d.m.Y') }}
                            </div>
                        </div>
                        @if ($item->isOverdue())
                            <x-filament::badge color="danger">{{ $item->daysOverdue() }} d overdue</x-filament::badge>
                        @else
                            <x-filament::badge color="gray">in {{ $item->daysUntilDue() }} d</x-filament::badge>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($list->snoozedCount > 0)
                <p style="color: var(--gray-500); font-size: .75rem; margin-top: .75rem">{{ $list->snoozedCount }} snoozed from the bot</p>
            @endif
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
