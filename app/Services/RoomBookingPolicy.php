<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Validation\ValidationException;

class RoomBookingPolicy
{
    public const CODE = 'WD-2026-10-06+AD-01-05';

    public static function rules(): array
    {
        return [
            'timezone' => 'Asia/Manila',
            'filing_working_days' => 3,
            'filing_cutoff' => '17:00',
            'room_open' => '07:00',
            'room_close' => '19:00',
            'room_max_minutes' => 480,
            'room_slot_minutes' => 30,
            'max_pending_groups' => 3,
            'reminder_working_days' => 2,
            'reminder_time' => '09:00',
        ];
    }

    public function evaluate(array $input, object $term, array $exceptions, CarbonImmutable $now): array
    {
        $start = $this->localDateTime($input['date'], $input['start_time']);
        $end = $this->localDateTime($input['date'], $input['end_time']);
        $errors = $this->intervalErrors($start, $end, $term, $exceptions);
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $deadline = $this->workingDateBefore($start, 3, $exceptions)->setTime(17, 0);
        if ($now > $deadline) {
            $this->invalid('date', 'Filing closed at '.$deadline->format('Y-m-d H:i').' Asia/Manila.');
        }

        return [
            'starts_at' => self::stamp($start),
            'ends_at' => self::stamp($end),
            'filing_deadline' => self::stamp($deadline),
            'fixed_expiry' => self::stamp($start),
            'pending_reminder_at' => self::stamp($this->workingDateBefore($start, 2, $exceptions)->setTime(9, 0)),
        ];
    }

    /** @return array<string, string> The first invalid schedule field, if any. */
    public function intervalErrors(CarbonImmutable $start, CarbonImmutable $end, object $term, array $exceptions): array
    {
        $start = $start->setTimezone('Asia/Manila');
        $end = $end->setTimezone('Asia/Manila');
        if ($end <= $start || ! $start->isSameDay($end) || $start->isSunday() || $start->format('H:i') < '07:00'
            || $end->format('H:i') > '19:00' || $start->diffInMinutes($end) > 480) {
            return ['end_time' => 'Room use must be on one Monday–Saturday date, within 07:00–19:00 Manila, for no more than eight hours.'];
        }
        $halfHours = ['00:00.000000', '30:00.000000'];
        if (! in_array($start->format('i:s.u'), $halfHours, true) || ! in_array($end->format('i:s.u'), $halfHours, true)) {
            return ['start_time' => 'Room times must be at :00 or :30. Times are never rounded.'];
        }
        if ($start < self::utc($term->starts_at) || $end > self::utc($term->ends_at)) {
            return ['date' => 'The entire interval must fit inside the request term.'];
        }
        foreach ($exceptions as $exception) {
            // Exam dates alone do not block a single occurrence.
            if (in_array($exception->kind, ['holiday', 'closure'], true)
                && $start < self::utc($exception->ends_at) && $end > self::utc($exception->starts_at)) {
                return ['date' => 'This interval overlaps a configured holiday or closure.'];
            }
        }

        return [];
    }

    public function localDateTime(string $date, string $time): CarbonImmutable
    {
        try {
            $value = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, 'Asia/Manila');
        } catch (InvalidFormatException) {
            $this->invalid('date', 'Enter a real date and time in Asia/Manila.');
        }
        if (! $value || $value->format('Y-m-d H:i') !== $date.' '.$time) {
            $this->invalid('date', 'Enter a real date and time in Asia/Manila.');
        }

        return $value;
    }

    public function workingDateBefore(CarbonImmutable $start, int $count, array $exceptions): CarbonImmutable
    {
        $date = $start->setTimezone('Asia/Manila')->startOfDay();
        for ($guard = 0; $count > 0 && $guard < 370; $guard++) {
            $date = $date->subDay();
            $holiday = false;
            foreach ($exceptions as $exception) {
                if ($exception->kind === 'holiday' && $date < self::utc($exception->ends_at)
                    && $date->addDay() > self::utc($exception->starts_at)) {
                    $holiday = true;
                    break;
                }
            }
            if ($date->isWeekday() && ! $holiday) {
                $count--;
            }
        }
        abort_if($count !== 0, 409, 'The configured working calendar needs review.');

        return $date;
    }

    public static function utc(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }

    public static function stamp(CarbonImmutable $value): string
    {
        return $value->utc()->format('Y-m-d H:i:s.u');
    }

    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
