<?php
declare(strict_types=1);

/**
 * محاسبات مستقل حضور و غیاب؛ بدون دسترسی به Google Sheets
 */
final class AttendanceCalculator
{
    private static function minuteOfDay(string $time): ?int
    {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return null;
        }

        [$hours, $minutes] = array_map('intval', explode(':', $time));
        return $hours * 60 + $minutes;
    }

    private static function elapsedMinutes(int $start, int $end): int
    {
        $elapsed = $end - $start;
        return $elapsed < 0 ? $elapsed + 1440 : $elapsed;
    }

    private static function clockDifference(int $first, int $second): int
    {
        $difference = $first - $second;

        if ($difference > 720) {
            $difference -= 1440;
        } elseif ($difference < -720) {
            $difference += 1440;
        }

        return $difference;
    }

    public static function calculate(array $input): array
    {
        $entry = trim((string)($input['entry'] ?? ''));
        $exit = trim((string)($input['exit'] ?? ''));
        $shift = $input['shift'] ?? null;

        $shiftStart = is_array($shift)
            ? self::minuteOfDay(trim((string)($shift['start'] ?? '')))
            : null;

        $shiftEnd = is_array($shift)
            ? self::minuteOfDay(trim((string)($shift['end'] ?? '')))
            : null;

        $hasShift = $shiftStart !== null && $shiftEnd !== null;
        $plannedBreak = $hasShift ? 20 : 0;
        $actualBreak = max(0, min(720, (int)($input['break_used'] ?? 20)));

        $required = 0;

        if ($hasShift) {
            $plannedDuration = self::elapsedMinutes($shiftStart, $shiftEnd);
            $required = max(
                0,
                $plannedDuration - min($plannedBreak, $plannedDuration)
            );
        }

        $entryMinute = self::minuteOfDay($entry);
        $exitMinute = self::minuteOfDay($exit);
        $hasEntry = $entryMinute !== null;
        $hasExit = $exitMinute !== null;
        $complete = $hasEntry && $hasExit;

        $presence = '';
        $net = '';
        $breakUsed = $complete ? min($actualBreak, self::elapsedMinutes($entryMinute ?? 0, $exitMinute ?? 0)) : '';
        $late = '';
        $early = '';
        $overtime = '';

        if ($hasShift) {
            if ($hasEntry) {
                $late = max(
                    0,
                    self::clockDifference($entryMinute, $shiftStart)
                );
            }

            if ($hasExit) {
                $early = max(
                    0,
                    self::clockDifference($shiftEnd, $exitMinute)
                );
            }
        } else {
            $late = 0;
            $early = 0;
        }

        if ($complete) {
            $presence = self::elapsedMinutes($entryMinute, $exitMinute);
            $breakUsed = min($actualBreak, $presence);
            $net = max(0, $presence - $breakUsed);
            $overtime = $hasShift ? max(0, $net - $required) : 0;
        }

        return [
            'presence_minutes' => $presence,
            'break_minutes' => $breakUsed,
            'net_work_minutes' => $net,
            'required_minutes' => $required,
            'late_minutes' => $late,
            'early_leave_minutes' => $early,
            'overtime_minutes' => $overtime,
        ];
    }
}
