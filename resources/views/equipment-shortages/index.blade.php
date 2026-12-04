<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Review equipment shortages') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-5xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-6">
        <nav aria-label="{{ __('Assigned equipment pools') }}" class="space-y-2">
            <h3 class="font-semibold">{{ __('Assigned equipment pools') }}</h3>
            <ul class="flex flex-wrap gap-x-5 gap-y-2">
                @foreach ($pools as $choice)
                    <li><a class="underline text-indigo-700" @if ((string) $choice->id === (string) $pool->id) aria-current="page" @endif
                        href="{{ route('staff.equipment-shortages.index', ['resource_id' => $choice->id, 'week_start' => $weekStart->toDateString(), 'cursor' => $pools->cursor()?->encode()]) }}">{{ $choice->label }}</a></li>
                @endforeach
            </ul>
            {{ $pools->links() }}
        </nav>

        <section class="border-t pt-5 space-y-4">
            <h3 class="font-semibold text-lg">{{ $pool->label }} @if ($pool->retired_at !== null)<span class="text-sm">({{ __('Retired') }})</span>@endif</h3>
            <form method="get" action="{{ route('staff.equipment-shortages.index') }}" class="flex flex-wrap gap-3 items-end">
                <input type="hidden" name="resource_id" value="{{ $pool->id }}">
                @if ($pools->cursor())<input type="hidden" name="cursor" value="{{ $pools->cursor()->encode() }}">@endif
                <div>
                    <label for="shortage-week" class="block text-sm font-medium">{{ __('Week containing (Manila date)') }}</label>
                    <input id="shortage-week" type="date" name="week_start" required min="{{ $currentWeek->toDateString() }}" max="9999-12-31" value="{{ $weekStart->toDateString() }}" class="mt-1 rounded-md border-gray-300">
                </div>
                <x-primary-button>{{ __('Review week') }}</x-primary-button>
            </form>

            @php $local = static fn (string $stamp) => \App\Services\RoomBookingPolicy::utc($stamp)->setTimezone('Asia/Manila'); @endphp
            @forelse ($shortages as $interval)
                <section class="border-t pt-4 space-y-2">
                    <h4 class="font-semibold">{{ $local($interval['starts_at'])->format('d M Y H:i:s') }} – {{ $local($interval['ends_at'])->format('d M Y H:i:s') }} Manila</h4>
                    <p>{{ __('Pool shortfall') }} · {{ $interval['shortage_qty'] }}</p>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-left text-sm">
                            <caption class="sr-only">{{ __('Reservations affected during this interval') }}</caption>
                            <thead><tr class="border-b">
                                <th scope="col" class="p-2">{{ __('Reservation reference') }}</th>
                                <th scope="col" class="p-2">{{ __('Occurrence') }}</th>
                                <th scope="col" class="p-2">{{ __('Pickup (Manila)') }}</th>
                                <th scope="col" class="p-2">{{ __('Requested quantity') }}</th>
                                <th scope="col" class="p-2">{{ __('Status') }}</th>
                            </tr></thead>
                            <tbody>
                                @foreach ($interval['commitments'] as $booking)
                                    <tr class="border-b">
                                        <td class="p-2 break-words">{{ $booking['public_reference'] }}</td>
                                        <td class="p-2">{{ $booking['sequence'] }}</td>
                                        <td class="p-2">{{ $local($booking['starts_at'])->format('d M Y H:i') }}</td>
                                        <td class="p-2">{{ $booking['requested_qty'] }}</td>
                                        <td class="p-2">{{ __(ucfirst($booking['state'])) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @empty
                @if ($intervals->onFirstPage())
                    <p>{{ __('No affected reservations for this pool in this week.') }}</p>
                @else
                    <p>{{ __('No shortage intervals on this page.') }}
                        <a class="underline text-indigo-700" href="{{ $intervals->url(1) }}">{{ __('Review the first page') }}</a>
                    </p>
                @endif
            @endforelse
            {{ $intervals->links() }}
        </section>
    </div></div>
</x-app-layout>
