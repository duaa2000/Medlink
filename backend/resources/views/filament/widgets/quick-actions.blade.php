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
        {{-- Each action is a soft chip on the canvas grey that lifts to the
             pale brand tint on hover. Its radius comes from the shared
             --radius-medlink-control token, so the chips stay in step with the
             buttons and inputs around them. No directional spacing is used, so
             the row mirrors correctly in RTL. --}}
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-5">
            @foreach ($actions as $action)
                <a
                    href="{{ $action['url'] }}"
                    class="flex items-center gap-3 rounded-medlink-control border border-gray-200 bg-gray-50 px-4 py-3 text-sm font-bold text-gray-700 transition duration-150 hover:border-primary-200 hover:bg-primary-50 hover:text-primary-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-200"
                >
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-medlink-control bg-primary-50 text-primary-600 dark:bg-primary-400/10 dark:text-primary-400">
                        <x-filament::icon :icon="$action['icon']" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0 truncate">{{ $action['label'] }}</span>
                </a>
            @endforeach
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
