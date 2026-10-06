{{-- What an admin deletion will remove. Fed only with counts and fixed
     sentences (App\Services\Deletion\DeletionImpact) — never record text — and
     every value goes through {{ }} so nothing here can be interpreted as markup. --}}
@php
    /** @var \App\Services\Deletion\DeletionImpact $impact */
@endphp

<div class="space-y-4 text-sm">
    @if ($impact->warnings !== [])
        <ul class="space-y-1 rounded-lg border border-danger-300 bg-danger-50 p-3 font-medium text-danger-700 dark:border-danger-500/30 dark:bg-danger-400/10 dark:text-danger-400">
            @foreach ($impact->warnings as $warning)
                <li>{{ $warning }}</li>
            @endforeach
        </ul>
    @endif

    @if ($impact->counts !== [])
        <div>
            <p class="mb-2 font-medium text-gray-950 dark:text-white">This will remove:</p>

            <dl class="grid grid-cols-[1fr_auto] gap-x-6 gap-y-1 text-gray-700 dark:text-gray-300">
                @foreach ($impact->counts as $label => $count)
                    <dt>{{ $label }}</dt>
                    <dd class="text-end font-medium tabular-nums">{{ number_format($count) }}</dd>
                @endforeach
            </dl>
        </div>
    @endif
</div>
