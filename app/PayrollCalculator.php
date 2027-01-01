<?php
declare(strict_types=1);

/**
 * محاسبه مستقل حقوق و دستمزد بر مبنای تومان.
 * این کلاس به Google Sheets یا فایل‌های دیگر دسترسی ندارد.
 */
final class PayrollCalculator
{
    /**
     * @param array{
     *   personnel_code:string,
     *   base_salary_toman:int|float,
     *   overtime_minutes?:int,
     *   overtime_rate_toman_per_hour?:int|float,
     *   overtime_approved?:bool,
     *   underwork_minutes?:int,
     *   underwork_rate_toman_per_hour?:int|float,
     *   bonuses_toman?:int|float,
     *   bonuses_approved?:bool,
     *   penalties_toman?:int|float,
     *   penalties_approved?:bool,
     *   fixed_salary?:bool
     * } $input
     */
    public static function calculate(array $input): array
    {
        $code = trim((string)($input['personnel_code'] ?? ''));

        if ($code === '') {
            throw new InvalidArgumentException('Personnel code is required.');
        }

        // PM0007 در محاسبات حقوق و دستمزد کاملاً مستثنا است.
        if ($code === 'PM0007') {
            return [
                'personnel_code' => $code,
                'currency' => 'TOMAN',
                'excluded_from_payroll' => true,
                'exclusion_reason' => 'این کد پرسنلی از محاسبه حقوق مستثنا است.',
                'net_payable_toman' => 0,
            ];
        }

        $base = self::money($input['base_salary_toman'] ?? null, 'base_salary_toman');

        // حقوق پایه PM0001 ثابت و برابر ۴۰ میلیون تومان است.
        if ($code === 'PM0001') {
            $base = 40000000.0;
        }

        $overtimeMinutes = self::nonNegativeInt($input['overtime_minutes'] ?? 0, 'overtime_minutes');
        $underworkMinutes = self::nonNegativeInt($input['underwork_minutes'] ?? 0, 'underwork_minutes');

        $overtimeRate = self::money(
            $input['overtime_rate_toman_per_hour'] ?? 0,
            'overtime_rate_toman_per_hour'
        );
        $underworkRate = self::money(
            $input['underwork_rate_toman_per_hour'] ?? 0,
            'underwork_rate_toman_per_hour'
        );

        $bonuses = self::money($input['bonuses_toman'] ?? 0, 'bonuses_toman');
        $penalties = self::money($input['penalties_toman'] ?? 0, 'penalties_toman');

        $overtimeApproved = (bool)($input['overtime_approved'] ?? false);
        $bonusesApproved = (bool)($input['bonuses_approved'] ?? false);
        $penaltiesApproved = (bool)($input['penalties_approved'] ?? false);

        // سرپرست PM0001 حقوق ثابت دارد؛ کم‌کاری و اضافه‌کاری روی آن اثر ندارند.
        $fixedSalary = (bool)($input['fixed_salary'] ?? false)
            || $code === 'PM0001';

        $overtimeAmount = 0.0;
        $underworkDeduction = 0.0;

        if (!$fixedSalary && $overtimeApproved) {
            $overtimeAmount = ($overtimeMinutes / 60) * $overtimeRate;
        }

        if (!$fixedSalary) {
            $underworkDeduction = ($underworkMinutes / 60) * $underworkRate;
        }

        $approvedBonus = $bonusesApproved ? $bonuses : 0.0;
        $approvedPenalty = $penaltiesApproved ? $penalties : 0.0;

        $net = $base
            + $overtimeAmount
            - $underworkDeduction
            + $approvedBonus
            - $approvedPenalty;

        return [
            'personnel_code' => $code,
            'currency' => 'TOMAN',
            'excluded_from_payroll' => false,
            'base_salary_toman' => $base,
            'fixed_salary' => $fixedSalary,
            'overtime_minutes_calculated' => $overtimeMinutes,
            'overtime_approved' => $overtimeApproved,
            'overtime_amount_toman' => self::roundMoney($overtimeAmount),
            'underwork_minutes' => $fixedSalary ? 0 : $underworkMinutes,
            'underwork_deduction_toman' => self::roundMoney($underworkDeduction),
            'bonuses_submitted_toman' => $bonuses,
            'bonuses_approved' => $bonusesApproved,
            'approved_bonus_toman' => self::roundMoney($approvedBonus),
            'penalties_submitted_toman' => $penalties,
            'penalties_approved' => $penaltiesApproved,
            'approved_penalty_toman' => self::roundMoney($approvedPenalty),
            'net_payable_toman' => self::roundMoney($net),
        ];
    }

    private static function money(mixed $value, string $field): float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new InvalidArgumentException("Invalid monetary value: {$field}");
        }

        $number = (float)$value;

        if (!is_finite($number) || $number < 0) {
            throw new InvalidArgumentException("Monetary value must be non-negative: {$field}");
        }

        return $number;
    }

    private static function nonNegativeInt(mixed $value, string $field): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new InvalidArgumentException("Invalid integer value: {$field}");
        }

        $number = (int)$value;

        if ($number < 0) {
            throw new InvalidArgumentException("Value must be non-negative: {$field}");
        }

        return $number;
    }

    private static function roundMoney(float $amount): int
    {
        return (int)round($amount, 0, PHP_ROUND_HALF_UP);
    }
}
