<?php

declare(strict_types=1);

final class ShiftScheduler
{
    private function normalize(string $value): string
    {
        $value = str_replace(['ي', 'ك', '‌'], ['ی', 'ک', ''], trim($value));
        return preg_replace('/\s+/u', ' ', $value) ?? $value;
    }

    private function parseGeneralRules(array $rows): array
    {
        $rules = [];
        foreach (array_slice($rows, 1) as $row) {
            $key = trim((string)($row[0] ?? ''));
            $value = trim((string)($row[1] ?? ''));
            $active = $this->normalize((string)($row[2] ?? ''));

            if ($key !== '' && in_array($active, ['بله', 'فعال', 'yes', 'true', '1'], true)) {
                $rules[$key] = $value;
            }
        }
        return $rules;
    }

    private function parseShiftConditions(string $value): array
    {
        $result = [
            'days' => [],
            'off_days' => [],
            'weekly' => [],
        ];

        $dayNames = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];

        foreach (preg_split('/[;؛\n]+/u', $value) ?: [] as $part) {
            $part = trim($part);

            if (preg_match('/^برنامه_هفتگی_(.+?)\s*=\s*(morning|evening|any|off)$/u', $part, $m)) {
                $day = $this->normalize($m[1]);
                foreach ($dayNames as $validDay) {
                    if ($day === $this->normalize($validDay)) {
                        $result['weekly'][$this->normalize($validDay)] = $m[2];
                        break;
                    }
                }
            } elseif (preg_match('/^(روزها|روزهای_تعطیل)\s*=\s*(.+)$/u', $part, $m)) {
                $target = $m[1] === 'روزها' ? 'days' : 'off_days';
                foreach (preg_split('/[،,]+/u', $m[2]) ?: [] as $day) {
                    $day = $this->normalize($day);
                    foreach ($dayNames as $validDay) {
                        if ($day === $this->normalize($validDay)) {
                            $result[$target][] = $this->normalize($validDay);
                        }
                    }
                }
            }
        }

        $result['days'] = array_values(array_unique($result['days']));
        $result['off_days'] = array_values(array_unique($result['off_days']));

        return $result;
    }

    private function dateToGregorian(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date && $date->format('Y-m-d') === $value) {
            return $date;
        }

        return null;
    }

    public function generatePreview(
        array $personnelRows,
        array $templateRows,
        string $startDate = '2026-10-16',
        string $endDate = '2027-10-15',
        array $leaveRows = [],
        array $weeklyOffRows = [],
        array $shiftRequestRows = [],
        array $offRequestRows = [],
        array $existingShiftRows = [],
        array $generalRules = [],
        array $longShiftChoices = []
    ): array {
        $generalRules = $this->parseGeneralRules($generalRules);
        $errors = [];
        $warnings = [];
        $longShiftCandidates = [];
        $staff = [];

        foreach (array_slice($personnelRows, 1) as $row) {
            $code = strtoupper(trim((string)($row[0] ?? '')));
            $first = trim((string)($row[1] ?? ''));
            $last = trim((string)($row[2] ?? ''));
            $status = trim((string)($row[9] ?? ''));

            if ($code === '' || $first === '' || $status !== 'فعال') {
                continue;
            }

            $personnelType = trim((string)($row[7] ?? ''));

            if ($personnelType !== 'نیروی دائم فروشگاه') {
                continue;
            }

            $name = $this->normalize($first . ' ' . $last);
            $staff[$name] = [
                'code' => $code,
                'name' => $name,
                'end_date' => trim((string)($row[17] ?? '')),
                'shift_conditions' => $this->parseShiftConditions((string)($row[18] ?? '')),
                'cash_register_authorized' => in_array($this->normalize((string)($row[19] ?? '')), ['بله', 'فعال', 'yes', 'true', '1'], true),
            ];
        }

        $templates = [];
        foreach (array_slice($templateRows, 1) as $row) {
            $id = trim((string)($row[0] ?? ''));
            $name = trim((string)($row[1] ?? ''));
            $start = trim((string)($row[2] ?? ''));
            $end = trim((string)($row[3] ?? ''));
            $night = mb_strtolower(trim((string)($row[4] ?? '')));
            $status = trim((string)($row[10] ?? ''));

            if ($id === '' || $start === '' || $end === '') {
                continue;
            }

            if (in_array($night, ['بله', 'yes', 'true', '1'], true)) {
                $errors[] = "شیفت شبانه مجاز نیست: {$name}";
                continue;
            }

            if ($status !== '' && !in_array($status, ['فعال', 'فعال است', 'بله'], true)) {
                continue;
            }

            $templates[] = [
                'id' => $id,
                'name' => $name,
                'start' => $start,
                'end' => $end,
            ];
        }

        $morning = [];
        $evening = [];

        foreach ($templates as $template) {
            $name = $this->normalize($template['name']);
            if (str_contains($name, 'صبح')) {
                $morning[] = $template;
            } elseif (str_contains($name, 'عصر') || str_contains($name, 'بعدازظهر')) {
                $evening[] = $template;
            }
        }

        if (!$staff) {
            $errors[] = 'هیچ نیروی دائم فعالی برای برنامه‌ریزی پیدا نشد.';
        }
        if (!$morning) {
            $errors[] = 'الگوی فعال صبح پیدا نشد؛ نام الگو باید شامل «صبح» باشد.';
        }
        if (!$evening) {
            $errors[] = 'الگوی فعال عصر پیدا نشد؛ نام الگو باید شامل «عصر» یا «بعدازظهر» باشد.';
        }

        $start = $this->dateToGregorian($startDate);
        $end = $this->dateToGregorian($endDate);
        if (!$start || !$end || $end < $start) {
            $errors[] = 'بازه تاریخ نامعتبر است؛ تاریخ‌ها باید به فرمت YYYY-MM-DD باشند.';
        }

        if ($errors) {
            return [
                'ready' => false,
                'errors' => array_values(array_unique($errors)),
                'warnings' => $warnings,
                'preview' => [],
                'summary' => [],
                'long_shift_candidates' => [],
            ];
        }

        $preview = [];
        $shiftCounts = [];
        $lastShift = [];

        foreach ($staff as $name => $person) {
            $shiftCounts[$name] = ['صبح' => 0, 'عصر' => 0, 'روزهای کاری' => 0];
        }

        for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) {
            $weekday = (int)$date->format('w'); // یکشنبه=0، شنبه=6
            $dayName = $this->weekdayName($weekday);
            $offNames = [];
            $dateString = $date->format('Y-m-d');
            $temporaryOffCodes = [];
            $weeklyOffRestoredCodes = [];

            foreach ($weeklyOffRows as $weeklyOff) {
                if (!in_array(trim((string)($weeklyOff[7] ?? '')), ['تأیید شد', 'تأیید شده و اعمال‌نشده'], true)) continue;

                $weekStart = trim((string)($weeklyOff[3] ?? ''));
                $oldDay = trim((string)($weeklyOff[4] ?? ''));
                $newDay = trim((string)($weeklyOff[5] ?? ''));

                if ($weekStart === '' || $dateString < $weekStart) continue;

                $weekEnd = (new DateTimeImmutable($weekStart))->modify('+6 days')->format('Y-m-d');
                if ($dateString > $weekEnd) continue;

                $requestedCode = strtoupper(trim((string)($weeklyOff[2] ?? '')));
                if ($requestedCode === '') continue;

                if ($this->normalize($dayName) === $this->normalize($oldDay)) {
                    $weeklyOffRestoredCodes[] = $requestedCode;
                }

                if ($this->normalize($dayName) === $this->normalize($newDay)) {
                    $temporaryOffCodes[] = $requestedCode;
                }
            }

            $eligible = [];
            $morningWorkers = [];
            $eveningWorkers = [];

            foreach ($staff as $name => $person) {
                if ($person['end_date'] !== '' && $dateString >= $person['end_date']) {
                    continue;
                }

                $conditions = $person['shift_conditions'] ?? [];
                $normalizedDay = $this->normalize($dayName);
                $weeklyRule = $conditions['weekly'][$normalizedDay] ?? 'any';

                if (
                    $weeklyRule === 'off'
                    && !in_array($person['code'], $weeklyOffRestoredCodes, true)
                ) {
                    continue;
                }

                if (!empty($conditions['days']) && !in_array(
                    $normalizedDay,
                    array_map([$this, 'normalize'], $conditions['days']),
                    true
                )) {
                    continue;
                }

                if (!empty($conditions['off_days']) && in_array(
                    $normalizedDay,
                    array_map([$this, 'normalize'], $conditions['off_days']),
                    true
                )) {
                    continue;
                }

                $onApprovedLeave = false;
                foreach ($leaveRows as $leave) {
                    if (
                        strtoupper(trim((string)($leave[2] ?? ''))) === $person['code']
                        && in_array(trim((string)($leave[7] ?? '')), ['تأیید شد', 'تأیید شده و اعمال‌نشده'], true)
                        && trim((string)($leave[3] ?? '')) <= $dateString
                        && trim((string)($leave[4] ?? '')) >= $dateString
                    ) {
                        $onApprovedLeave = true;
                        break;
                    }
                }

                if ($onApprovedLeave) continue;
                if (in_array($person['code'], $temporaryOffCodes, true)) continue;
                if (in_array($name, array_map([$this, 'normalize'], $offNames), true)) continue;

                if ($weeklyRule === 'morning') {
                    $morningWorkers[] = $name;
                } elseif ($weeklyRule === 'evening') {
                    $eveningWorkers[] = $name;
                } else {
                    $eligible[$name] = $person;
                }
            }

            $availableCount = count($morningWorkers) + count($eligible) + count($eveningWorkers);

            // اولویت با افراد دارای روز کاری و شیفت صبح کمتر است.
            uasort($eligible, function (array $a, array $b) use ($shiftCounts, $lastShift) {
                $na = $a['name'];
                $nb = $b['name'];
                $scoreA = [
                    $shiftCounts[$na]['صبح'] - $shiftCounts[$na]['عصر'],
                    $shiftCounts[$na]['روزهای کاری'],
                    (($lastShift[$na] ?? '') === 'صبح') ? 1 : 0,
                    $a['code'],
                ];
                $scoreB = [
                    $shiftCounts[$nb]['صبح'] - $shiftCounts[$nb]['عصر'],
                    $shiftCounts[$nb]['روزهای کاری'],
                    (($lastShift[$nb] ?? '') === 'صبح') ? 1 : 0,
                    $b['code'],
                ];
                return $scoreA <=> $scoreB;
            });

            $minimumMorning = isset($generalRules['حداقل_صبح'])
                ? max(0, (int)$generalRules['حداقل_صبح']) : 2;
            $minimumEvening = isset($generalRules['حداقل_عصر'])
                ? max(0, (int)$generalRules['حداقل_عصر']) : 3;

            $targetMorning = min(
                max(intdiv($availableCount, 2), $minimumMorning),
                $availableCount - max(0, $minimumEvening - 1)
            );

            // تأمین پوشش مجوز باز کردن صندوق با کمترین لانگ ممکن
$selectedLongCode = strtoupper(trim((string)($longShiftChoices[$dateString] ?? '')));

$hasCashRegisterAuthorization = static function (array $workers) use ($staff): bool {
    foreach ($workers as $name) {
        if (!empty($staff[$name]['cash_register_authorized'])) {
            return true;
        }
    }
    return false;
};

$cashRegisterCandidates = [];
foreach ($eligible as $name => $person) {
    if (!empty($person['cash_register_authorized'])) {
        $cashRegisterCandidates[] = $name;
    }
}

$morningHasCashRegisterAuthorization = $hasCashRegisterAuthorization($morningWorkers);
$eveningHasCashRegisterAuthorization = $hasCashRegisterAuthorization($eveningWorkers);
$automaticLongCode = '';

if (!$morningHasCashRegisterAuthorization && !$eveningHasCashRegisterAuthorization) {
    if (count($cashRegisterCandidates) >= 2) {
        $morningName = array_shift($cashRegisterCandidates);
        $eveningName = array_shift($cashRegisterCandidates);

        $morningWorkers[] = $morningName;
        $eveningWorkers[] = $eveningName;

        unset($eligible[$morningName], $eligible[$eveningName]);
    } elseif (count($cashRegisterCandidates) === 1) {
        $longName = array_shift($cashRegisterCandidates);
        $morningWorkers[] = $longName;
        $automaticLongCode = $staff[$longName]['code'];

        unset($eligible[$longName]);
    }
} elseif (!$morningHasCashRegisterAuthorization) {
    if ($cashRegisterCandidates) {
        $name = array_shift($cashRegisterCandidates);
        $morningWorkers[] = $name;
        unset($eligible[$name]);
    } else {
        foreach ($eveningWorkers as $name) {
            if (!empty($staff[$name]['cash_register_authorized'])) {
                $automaticLongCode = $staff[$name]['code'];
                break;
            }
        }
    }
} elseif (!$eveningHasCashRegisterAuthorization) {
    if ($cashRegisterCandidates) {
        $name = array_shift($cashRegisterCandidates);
        $eveningWorkers[] = $name;
        unset($eligible[$name]);
    } else {
        foreach ($morningWorkers as $name) {
            if (!empty($staff[$name]['cash_register_authorized'])) {
                $automaticLongCode = $staff[$name]['code'];
                break;
            }
        }
    }
}

// لانگ اجباری برای تنها نیروی مجاز صندوق، بر انتخاب دستی اولویت دارد.
if ($automaticLongCode !== '') {
    $selectedLongCode = strtoupper(trim((string)$automaticLongCode));
}

if ($selectedLongCode !== '') {
    $longShiftChoices[$dateString] = $selectedLongCode;
}

// تخصیص سایر نیروها با حفظ الگوریتم قبلی تعادل شیفت‌ها
foreach ($eligible as $name => $person) {
    if (count($morningWorkers) < $targetMorning) {
        $morningWorkers[] = $name;
    } else {
        $eveningWorkers[] = $name;
    }
}

$longShiftCandidates[$dateString] = [];
foreach (array_merge($morningWorkers, $eveningWorkers) as $name) {
    $longShiftCandidates[$dateString][] = [
        'code' => $staff[$name]['code'],
        'name' => $name,
    ];
}

$selectedLongWorker = null;
if ($selectedLongCode !== '') {
    foreach ($longShiftCandidates[$dateString] as $candidate) {
        if ($candidate['code'] === $selectedLongCode) {
            $selectedLongWorker = $selectedLongCode;
            break;
        }
    }

    if ($selectedLongWorker === null) {
        $errors[] = "{$dateString}: انتخاب نیروی شیفت بلند معتبر نیست.";
        continue;
    }
}

$isLongFromEvening = false;
if ($selectedLongWorker !== null) {
    foreach ($eveningWorkers as $name) {
        if ($staff[$name]['code'] === $selectedLongWorker) {
            $isLongFromEvening = true;
            break;
        }
    }
}

$effectiveEveningCount = count($eveningWorkers)
    + ($selectedLongWorker !== null && !$isLongFromEvening ? 1 : 0);

if ($isLongFromEvening) {
    foreach ($eveningWorkers as $index => $name) {
        if ($staff[$name]['code'] === $selectedLongWorker) {
            unset($eveningWorkers[$index]);
            $morningWorkers[] = $name;
            break;
        }
    }
    $eveningWorkers = array_values($eveningWorkers);
}

if (
    count($morningWorkers) < $minimumMorning
    || $effectiveEveningCount < $minimumEvening
) {
    $errors[] = "{$date->format('Y-m-d')} ({$dayName}): صبح " . count($morningWorkers) . "/{$minimumMorning}، عصر " . $effectiveEveningCount . "/{$minimumEvening} نفر؛ حداقل تأمین نشد.";
    continue;
}

$morningCashRegisterAuthorization = $hasCashRegisterAuthorization($morningWorkers);
$eveningCashRegisterAuthorization = $hasCashRegisterAuthorization($eveningWorkers);

if ($selectedLongWorker !== null) {
    foreach ($staff as $person) {
        if (
            $person['code'] === $selectedLongWorker
            && !empty($person['cash_register_authorized'])
        ) {
            $morningCashRegisterAuthorization = true;
            $eveningCashRegisterAuthorization = true;
            break;
        }
    }
}

if (!$morningCashRegisterAuthorization || !$eveningCashRegisterAuthorization) {
    $missing = [];
    if (!$morningCashRegisterAuthorization) $missing[] = 'صبح';
    if (!$eveningCashRegisterAuthorization) $missing[] = 'عصر';

    $errors[] = "{$dateString}: نیروی مجاز باز کردن صندوق برای شیفت " . implode(' و ', $missing) . " وجود ندارد.";
    continue;
}

foreach ([['صبح', $morning, $morningWorkers], ['عصر', $evening, $eveningWorkers]] as [$label, $patterns, $workers]) {
                $pattern = $patterns[0];

                foreach ($workers as $name) {
                    $preview[] = [
                        'date' => $date->format('Y-m-d'),
                        'weekday' => $dayName,
                        'code' => $staff[$name]['code'],
                        'name' => $name,
                        'shift' => $label,
                        'template_id' => $pattern['id'],
                        'start' => $weekday === 5
                            ? ($label === 'صبح' ? '09:00' : '15:00')
                            : $pattern['start'],
                        'end' => ($label === 'صبح' && $selectedLongWorker === $staff[$name]['code'])
                            ? '23:00'
                            : ($weekday === 5
                                ? ($label === 'صبح' ? '17:00' : '23:00')
                                : $pattern['end']),
                    ];

                    $shiftCounts[$name][$label]++;
                    $shiftCounts[$name]['روزهای کاری']++;
                    $lastShift[$name] = $label;
                }
            }
        }

        // اعمال تعویض شیفت‌های تأییدشده روی پیش‌نمایش
        $shiftIdMap = [];

        // استخراج تاریخ و کد پرسنلی از شیفت‌های منتشرشده
        foreach ($existingShiftRows as $shift) {
            $shiftId = trim((string)($shift[0] ?? ''));
            $shiftDate = trim((string)($shift[1] ?? ''));
            $shiftCode = trim((string)($shift[2] ?? ''));

            if ($shiftId !== '' && $shiftDate !== '' && $shiftCode !== '') {
                $shiftIdMap[$shiftId] = [
                    'date' => substr($shiftDate, 0, 10),
                    'code' => $shiftCode,
                ];
            }
        }

        // پشتیبانی از شناسه‌های پیش‌نمایش قدیمی
        foreach ($shiftRequestRows as $request) {
            foreach ([3, 5] as $field) {
                $shiftId = trim((string)($request[$field] ?? ''));

                if (preg_match('/^PV-(\d{4})(\d{2})(\d{2})-(.+)$/', $shiftId, $matches)) {
                    $shiftIdMap[$shiftId] = [
                        'date' => $matches[1] . '-' . $matches[2] . '-' . $matches[3],
                        'code' => $matches[4],
                    ];
                }
            }
        }

        $usedPreviewIndexes = [];

        foreach ($shiftRequestRows as $request) {
            if (!in_array(trim((string)($request[7] ?? '')), ['تأیید شد', 'تأیید شده و اعمال‌نشده'], true)) {
                continue;
            }

            $first = $shiftIdMap[trim((string)($request[3] ?? ''))] ?? null;
            $second = $shiftIdMap[trim((string)($request[5] ?? ''))] ?? null;

            if (!$first || !$second) {
                continue;
            }

            if ($first['date'] < $startDate || $first['date'] > $endDate
                || $second['date'] < $startDate || $second['date'] > $endDate) {
                continue;
            }

            $firstIndex = null;
            $secondIndex = null;

            foreach ($preview as $i => $item) {
                if ($item['date'] === $first['date'] && $item['code'] === $first['code']) {
                    $firstIndex = $i;
                }

                if ($item['date'] === $second['date'] && $item['code'] === $second['code']) {
                    $secondIndex = $i;
                }
            }

            if ($firstIndex === null || $secondIndex === null
                || $firstIndex === $secondIndex
                || isset($usedPreviewIndexes[$firstIndex])
                || isset($usedPreviewIndexes[$secondIndex])) {
                $errors[] = 'درخواست تعویض شیفت با پیش‌نمایش قابل تطبیق نیست یا با درخواست دیگری تداخل دارد.';
                continue;
            }

            [$preview[$firstIndex]['code'], $preview[$secondIndex]['code']] =
                [$preview[$secondIndex]['code'], $preview[$firstIndex]['code']];

            [$preview[$firstIndex]['name'], $preview[$secondIndex]['name']] =
                [$preview[$secondIndex]['name'], $preview[$firstIndex]['name']];

            $usedPreviewIndexes[$firstIndex] = true;
            $usedPreviewIndexes[$secondIndex] = true;
        }

        // اعمال تعویض آف‌های تأییدشده روی پیش‌نمایش
        foreach ($offRequestRows as $request) {
            if (!in_array(trim((string)($request[7] ?? '')), ['تأیید شد', 'تأیید شده و اعمال‌نشده'], true)) {
                continue;
            }

            $code1 = trim((string)($request[2] ?? ''));
            $date1 = trim((string)($request[3] ?? ''));
            $code2 = trim((string)($request[4] ?? ''));
            $date2 = trim((string)($request[5] ?? ''));

            if ($date1 < $startDate || $date1 > $endDate
                || $date2 < $startDate || $date2 > $endDate) {
                continue;
            }

            $index1 = null;
            $index2 = null;
            foreach ($preview as $i => $item) {
                if ($item['date'] === $date1 && $item['code'] === $code1) {
                    $index1 = $i;
                }
                if ($item['date'] === $date2 && $item['code'] === $code2) {
                    $index2 = $i;
                }
            }

            if ($index1 === null || $index2 === null || $index1 === $index2
                || isset($usedPreviewIndexes[$index1]) || isset($usedPreviewIndexes[$index2])) {
                $errors[] = 'درخواست تعویض آف با پیش‌نمایش قابل تطبیق نیست یا با درخواست دیگری تداخل دارد.';
                continue;
            }

            [$preview[$index1]['date'], $preview[$index2]['date']] =
                [$preview[$index2]['date'], $preview[$index1]['date']];
            [$preview[$index1]['weekday'], $preview[$index2]['weekday']] =
                [$preview[$index2]['weekday'], $preview[$index1]['weekday']];

            $usedPreviewIndexes[$index1] = true;
            $usedPreviewIndexes[$index2] = true;
        }

        // محاسبه مجدد آمار پس از اعمال درخواست‌ها
        $shiftCounts = [];
        foreach ($preview as $item) {
            $name = $item['name'];
            $shift = $item['shift'];
            if (!isset($shiftCounts[$name])) {
                $shiftCounts[$name] = ['صبح' => 0, 'عصر' => 0, 'روزهای کاری' => 0];
            }
            if (isset($shiftCounts[$name][$shift])) {
                $shiftCounts[$name][$shift]++;
            }
            $shiftCounts[$name]['روزهای کاری']++;
        }

        return [
            'ready' => count($errors) === 0,
            'errors' => array_values(array_unique($errors)),
            'warnings' => array_values(array_unique($warnings)),
            'preview' => $preview,
            'summary' => $shiftCounts,
            'long_shift_candidates' => $longShiftCandidates,
            'long_shift_choices' => $longShiftChoices,
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'note' => 'این خروجی فقط پیش‌نمایش است و هیچ داده‌ای در Google Sheets ثبت نشده است.',
        ];
    }

    private function weekdayName(int $weekday): string
    {
        return [
            0 => 'یکشنبه',
            1 => 'دوشنبه',
            2 => 'سه‌شنبه',
            3 => 'چهارشنبه',
            4 => 'پنجشنبه',
            5 => 'جمعه',
            6 => 'شنبه',
        ][$weekday] ?? '';
    }




public function validate(array $personnelRows, array $templateRows): array
    {
        return $this->generatePreview($personnelRows, $templateRows);
    }
}
