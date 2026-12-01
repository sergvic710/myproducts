@php
    // Status colour never carries meaning on its own — each state has an icon
    // and a label as well.
    [$label, $icon, $color] = match ($pipeline['status']) {
        'ok' => ['Everything processed', 'heroicon-o-check-circle', 'success'],
        'warn' => ['Needs a look', 'heroicon-o-exclamation-triangle', 'warning'],
        default => ['Something is stuck', 'heroicon-o-x-circle', 'danger'],
    };
    $muted = 'color: var(--gray-500)';
    $strong = 'color: var(--gray-950)';
@endphp

<x-filament-widgets::widget>
    <x-filament::section :heading="$label" :icon="$icon" :icon-color="$color">
        <dl style="display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: 1rem; font-size: .875rem; line-height: 1.35rem">
            <div>
                <dt style="{{ $muted }}">Last receipt</dt>
                @if ($pipeline['lastReceipt'])
                    <dd style="{{ $strong }}; margin-top: .25rem">
                        {{ $pipeline['lastReceipt']['shop'] }} · {{ $pipeline['lastReceipt']['date'] }}
                    </dd>
                    <dd style="{{ $muted }}">
                        {{ $pipeline['lastReceipt']['items'] }} items ·
                        {{ number_format($pipeline['lastReceipt']['total'], 2) }} € ·
                        received {{ $pipeline['lastReceipt']['receivedAt']->diffForHumans() }}
                    </dd>
                @else
                    <dd style="{{ $strong }}; margin-top: .25rem">None yet</dd>
                @endif
            </div>

            <div>
                <dt style="{{ $muted }}">Queue</dt>
                <dd style="{{ $strong }}; margin-top: .25rem">{{ $pipeline['pendingJobs'] }} waiting</dd>
                @if ($pipeline['queueStalled'])
                    {{-- The jobs look healthy while they sit there; their age is
                         the only thing that gives away a dead worker. --}}
                    <dd style="color: var(--danger-600); font-weight: 500">
                        Nothing picked up for {{ $pipeline['oldestJobMinutes'] }} min — is the worker running?
                    </dd>
                @elseif ($pipeline['pendingJobs'] > 0)
                    <dd style="{{ $muted }}">Being processed now</dd>
                @else
                    <dd style="{{ $muted }}">Empty</dd>
                @endif
            </div>

            <div>
                <dt style="{{ $muted }}">Failed jobs</dt>
                <dd style="margin-top: .25rem; {{ $pipeline['failedJobs'] > 0 ? 'color: var(--danger-600); font-weight: 500' : $strong }}">
                    {{ $pipeline['failedJobs'] }}
                </dd>
                @if ($pipeline['failedJobs'] > 0)
                    <dd style="{{ $muted }}"><code>php artisan queue:retry all</code></dd>
                @endif
            </div>

            <div>
                <dt style="{{ $muted }}">Wallet push</dt>
                @if (! $pipeline['walletEnabled'])
                    <dd style="{{ $strong }}; margin-top: .25rem">Off</dd>
                    <dd style="{{ $muted }}">Receipts are saved, nothing is sent</dd>
                @elseif ($pipeline['walletPending'] > 0)
                    <dd style="color: var(--warning-600); font-weight: 500; margin-top: .25rem">
                        {{ $pipeline['walletPending'] }} not pushed
                    </dd>
                @else
                    <dd style="{{ $strong }}; margin-top: .25rem">All pushed</dd>
                @endif
            </div>
        </dl>
    </x-filament::section>
</x-filament-widgets::widget>
