<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class EquipmentBookingPolicy
{
    public const CODE = 'equipment-WD01-02-04-07-v1';

    public const PICKUP_GRACE_MINUTES = 30;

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

    public static function letterQrExpiry(object $group, ?string $lastReturn, CarbonImmutable $now): ?CarbonImmutable
    {
        if ($lastReturn === null || ! in_array($group->decision_state, ['pending', 'approved'], true)
            || ($group->decision_state === 'pending' && RoomBookingPolicy::utc($group->fixed_expiry)->lte($now))) {
            return null;
        }

        $expiresAt = RoomBookingPolicy::utc($lastReturn)->addDays(7);

        return $expiresAt->gt($now) ? $expiresAt : null;
    }

    public static function releaseCutoff(CarbonImmutable $pickup, CarbonImmutable $due): CarbonImmutable
    {
        $closing = $pickup->setTimezone('Asia/Manila')->setTimeFromTimeString(self::rules()['handoff_close']);

        return min($pickup->addMinutes(self::PICKUP_GRACE_MINUTES), $due, $closing);
    }

    public function evaluate(array $input, object $term, array $exceptions, CarbonImmutable $now, bool $forSubmission = true): array
    {
        $calendar = app(RoomBookingPolicy::class);
        $pickup = $calendar->localDateTime($input['pickup_date'], $input['pickup_time']);
        $due = $calendar->localDateTime($input['due_date'], $input['due_time']);
        $errors = $this->intervalErrors($pickup, $due, $term, $exceptions);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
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

    /** @return array<string, string> The first invalid handoff, if any. */
    public function intervalErrors(CarbonImmutable $pickup, CarbonImmutable $due, object $term, array $exceptions): array
    {
        $pickup = $pickup->setTimezone('Asia/Manila');
        $due = $due->setTimezone('Asia/Manila');
        if ($pickup->format('s.u') !== '00.000000' || $due->format('s.u') !== '00.000000') {
            return ['pickup_time' => 'Equipment handoffs must use whole minutes.'];
        }
        if ($due <= $pickup || $due->toDateString() > $pickup->addDays(3)->toDateString()) {
            return ['due_date' => 'Return must follow pickup and fall within three calendar dates of pickup.'];
        }
        if ($pickup < RoomBookingPolicy::utc($term->starts_at) || $due > RoomBookingPolicy::utc($term->ends_at)) {
            return ['due_date' => 'The entire loan must fit within the active term.'];
        }
        if (! $pickup->isWeekday() || $pickup->format('H:i') < '08:00' || $pickup->format('H:i') >= '17:00') {
            return ['pickup_time' => 'Choose a Monday–Friday pickup from 08:00 until before 17:00 Manila.'];
        }
        if (! $due->isWeekday() || $due->format('H:i') < '08:00' || $due->format('H:i') > '17:00') {
            return ['due_time' => 'Choose a Monday–Friday return from 08:00 through 17:00 Manila.'];
        }
        foreach ($exceptions as $exception) {
            if (! in_array($exception->kind, ['holiday', 'closure'], true)) {
                continue;
            }
            $from = RoomBookingPolicy::utc($exception->starts_at);
            $until = RoomBookingPolicy::utc($exception->ends_at);
            foreach (['pickup_time' => $pickup, 'due_time' => $due] as $field => $handoff) {
                if ($handoff >= $from && $handoff < $until) {
                    return [$field => 'The selected handoff falls within a holiday or closure.'];
                }
            }
        }

        return [];
    }
}
