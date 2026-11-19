<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class EquipmentBookingPolicy
{
    public const CODE = 'equipment-WD01-02-04-07-v1';

    public static function rules(): array
    {
        return [
            'timezone' => 'Asia/Manila', 'handoff_weekdays' => [1, 2, 3, 4, 5],
            'handoff_open' => '08:00', 'handoff_close' => '17:00',
            'max_calendar_days' => 3, 'filing_working_days' => 3, 'filing_cutoff' => '17:00',
            'reminder_working_days' => 2, 'reminder_time' => '09:00',
            'max_pending_groups' => 3, 'time_precision' => 'minute',
        ];
    }

    public function evaluate(array $input, object $term, array $exceptions, CarbonImmutable $now, bool $forSubmission = true): array
    {
        $calendar = app(RoomBookingPolicy::class);
        $pickup = $calendar->localDateTime($input['pickup_date'], $input['pickup_time']);
        $due = $calendar->localDateTime($input['due_date'], $input['due_time']);
        if ($due <= $pickup || $due->toDateString() > $pickup->addDays(3)->toDateString()) {
            throw ValidationException::withMessages(['due_date' => 'Return must follow pickup and fall within three calendar dates of pickup.']);
        }
        if ($pickup < RoomBookingPolicy::utc($term->starts_at) || $due > RoomBookingPolicy::utc($term->ends_at)) {
            throw ValidationException::withMessages(['due_date' => 'The entire loan must fit within the active term.']);
        }
        if (! $pickup->isWeekday() || $input['pickup_time'] < '08:00' || $input['pickup_time'] >= '17:00') {
            throw ValidationException::withMessages(['pickup_time' => 'Choose a Monday–Friday pickup from 08:00 until before 17:00 Manila.']);
        }
        if (! $due->isWeekday() || $input['due_time'] < '08:00' || $input['due_time'] > '17:00') {
            throw ValidationException::withMessages(['due_time' => 'Choose a Monday–Friday return from 08:00 through 17:00 Manila.']);
        }
        foreach ($exceptions as $exception) {
            if (! in_array($exception->kind, ['holiday', 'closure'], true)) {
                continue;
            }
            $from = RoomBookingPolicy::utc($exception->starts_at);
            $until = RoomBookingPolicy::utc($exception->ends_at);
            foreach (['pickup_time' => $pickup, 'due_time' => $due] as $field => $handoff) {
                if ($handoff >= $from && $handoff < $until) {
                    throw ValidationException::withMessages([$field => 'The selected handoff falls within a holiday or closure.']);
                }
            }
        }
        $deadline = $calendar->workingDateBefore($pickup, 3, $exceptions)->setTime(17, 0);
        if ($forSubmission && $now > $deadline) {
            throw ValidationException::withMessages(['pickup_date' => 'Filing closed at '.$deadline->format('Y-m-d H:i').' Asia/Manila.']);
        }

        return [
            'starts_at' => RoomBookingPolicy::stamp($pickup), 'ends_at' => RoomBookingPolicy::stamp($due),
            'filing_deadline' => RoomBookingPolicy::stamp($deadline), 'fixed_expiry' => RoomBookingPolicy::stamp($pickup),
            'pending_reminder_at' => RoomBookingPolicy::stamp($calendar->workingDateBefore($pickup, 2, $exceptions)->setTime(9, 0)),
        ];
    }
}
