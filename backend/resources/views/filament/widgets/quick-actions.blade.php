{{-- The Livewire component root MUST be <x-filament-widgets::widget> — it's
     what actually applies getColumnSpan() as CSS grid-column on the rendered
     widget. Without it, the span only ever affects the transient lazy-load
     placeholder (built separately from getPlaceholderData()); the real,
     hydrated content renders with no column-span control at all, which is
     why this widget was confined to half the Dashboard width regardless of
     the $columnSpan property. --}}
<x-filament-widgets::widget>
    <x-filament::section>
        <x-slot name="heading">
            Quick Actions
        </x-slot>

        {{-- Mobile: single column (stacked, no horizontal overflow). Tablet:
             wraps into 2, then 3 columns as width allows. Desktop (lg+): all
             5 actions in one equal-width horizontal row. Grid tracks are
             relative to the container, so this holds at any browser zoom. --}}
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-5">
            @foreach ($actions as $action)
                <a
                    href="{{ $action['url'] }}"
                    class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 transition hover:border-primary-200 hover:bg-primary-50"
                >
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                        <x-filament::icon :icon="$action['icon']" class="h-5 w-5" />
                    </span>
                    <span>{{ $action['label'] }}</span>
                </a>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
