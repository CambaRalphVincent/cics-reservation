<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Equipment availability') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-5xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('reservations.index') }}">{{ __('My reservations') }}</a>
        @foreach ($failure as $message)<p role="alert" class="text-red-700">{{ $message }}</p>@endforeach
        <h3 class="font-semibold">{{ __('Choose an equipment type') }}</h3>
        <ul class="flex flex-wrap gap-4">
            @forelse ($resources as $resource)
                <li><a class="underline text-indigo-700" href="{{ route('availability.equipment', ['resource_id' => $resource->id]) }}">{{ $resource->label }}</a></li>
            @empty
                <li>{{ __('No active equipment types are available.') }}</li>
            @endforelse
        </ul>
        {{ $resources->links() }}
        @if ($selectedResource)
            <h3 class="font-semibold text-lg">{{ $selectedResource->label }}</h3>
            @if ($week)
                @php $local = static fn (string $stamp): string => \Carbon\CarbonImmutable::parse($stamp, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i'); @endphp
                <p class="text-sm text-gray-600">{{ __('The table shows stock throughout the week. Check a pickup and return interval below for handoff hours, holidays, closures and the active term.') }}</p>
                <p>{{ __('Week starting') }} {{ $week['week_start'] }} · Asia/Manila</p>
                <div class="flex flex-wrap gap-4">
                    <a class="underline text-indigo-700" href="{{ route('availability.equipment', ['resource_id' => $selectedResource->id, 'week' => $week['previous_week']]) }}">{{ __('Previous week') }}</a>
                    <a class="underline text-indigo-700" href="{{ route('availability.equipment', ['resource_id' => $selectedResource->id, 'week' => $week['next_week']]) }}">{{ __('Next week') }}</a>
                </div>
                <div class="overflow-x-auto"><table class="min-w-full text-left text-sm">
                    <thead><tr class="border-b"><th class="p-2">{{ __('From (Manila)') }}</th><th class="p-2">{{ __('Until (Manila)') }}</th><th class="p-2">{{ __('Available quantity') }}</th></tr></thead>
                    <tbody>
                    @foreach ($week['intervals'] as $row)
                        <tr class="border-b">
                            <td class="p-2">{{ $local($row['starts_at']) }}</td>
                            <td class="p-2">{{ $local($row['ends_at']) }}</td>
                            <td class="p-2">{{ $row['available_qty'] }} @if ($row['shortage']) · {{ __('Stock shortage') }} @endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @if ($week['exceptions'])
                    <h4 class="font-medium">{{ __('Calendar exceptions this week') }}</h4>
                    <ul class="space-y-2">@foreach ($week['exceptions'] as $exception)
                        <li>{{ ucfirst($exception['kind']) }} · {{ $local($exception['starts_at']) }} – {{ $local($exception['ends_at']) }}</li>
                    @endforeach</ul>
                @endif
            @endif
            <form method="get" action="{{ route('availability.equipment') }}" class="space-y-4">
                <h3 class="font-semibold">{{ __('Check a borrowing interval') }}</h3>
                <input type="hidden" name="resource_id" value="{{ $selectedResource->id }}">
                @php $field = static fn (string $name): string => is_string($draft[$name] ?? null) ? $draft[$name] : ''; @endphp
                @include('equipment-reservations.interval-fields')
                <x-primary-button>{{ __('Check available quantity') }}</x-primary-button>
            </form>
            @if ($interval)
                <p role="status">{{ __('Available throughout your interval') }}: <strong>{{ $interval['available_qty'] }}</strong>
                    @if ($interval['shortage']) · {{ __('Stock shortage') }} @endif
                </p>
            @endif
            <a class="inline-block underline text-indigo-700" href="{{ route('equipment-reservations.create', $interval ? $draft : ['resource_id' => $selectedResource->id]) }}">{{ __('Request this equipment') }}</a>
        @endif
    </div></div></div>
</x-app-layout>
