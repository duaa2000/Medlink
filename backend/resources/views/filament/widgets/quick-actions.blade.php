<x-filament::section>
    <x-slot name="heading">
        Quick Actions
    </x-slot>

    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ($actions as $action)
            <a
                href="{{ $action['url'] }}"
                class="flex items-center gap-3 rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 transition hover:border-primary-200 hover:bg-primary-50"
            >
                <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-primary-50 text-primary-600">
                    <x-filament::icon :icon="$action['icon']" class="h-5 w-5" />
                </span>
                <span>{{ $action['label'] }}</span>
            </a>
        @endforeach
    </div>
</x-filament::section>
