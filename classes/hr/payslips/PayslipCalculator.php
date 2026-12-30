<?php

class PayslipCalculator
{
    public static function amountToCents($value, string $field = 'amount', bool $allowNegative = false): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException($field . ' must be a decimal string or integer.');
        }

        $value = trim((string)$value);
        $pattern = $allowNegative
            ? '/^(-?)(?:0|[1-9][0-9]*)(?:\\.([0-9]{1,2}))?$/D'
            : '/^(?:0|[1-9][0-9]*)(?:\\.([0-9]{1,2}))?$/D';
        if (!preg_match($pattern, $value, $matches)) {
            throw new InvalidArgumentException($field . ' must have at most two decimal places.');
        }

        $negative = $allowNegative && ($matches[1] ?? '') === '-';
        if ($allowNegative) {
            $unsigned = $negative ? substr($value, 1) : $value;
            $parts = explode('.', $unsigned, 2);
        } else {
            $parts = explode('.', $value, 2);
        }

        $whole = (int)$parts[0];
        $fraction = (int)str_pad($parts[1] ?? '', 2, '0');
        $cents = $whole * 100 + $fraction;

        return $negative ? -$cents : $cents;
    }

    public static function paidDaysToHundredths($value): int
    {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('paid_days must be a non-negative decimal value.');
        }

        $value = trim((string)$value);
        if (!preg_match('/^(?:0|[1-9][0-9]*)(?:\\.([0-9]{1,2}))?$/D', $value, $matches)) {
            throw new InvalidArgumentException('paid_days must have at most two decimal places.');
        }

        $parts = explode('.', $value, 2);
        return ((int)$parts[0] * 100) + (int)str_pad($parts[1] ?? '', 2, '0');
    }

    public static function prorate($monthlyAmount, $paidDays, int $calendarDays): string
    {
        if ($calendarDays < 1) {
            throw new InvalidArgumentException('calendar_days must be a positive integer.');
        }

        $monthlyCents = self::amountToCents($monthlyAmount, 'monthly_amount');
        $paidHundredths = self::paidDaysToHundredths($paidDays);
        $numerator = $monthlyCents * $paidHundredths;
        $denominator = 100 * $calendarDays;
        $roundedCents = intdiv($numerator + intdiv($denominator, 2), $denominator);

        return self::centsToAmount($roundedCents);
    }

    public static function prorateWhole($monthlyAmount, $paidDays, int $calendarDays): string
    {
        $proratedCents = self::amountToCents(
            self::prorate($monthlyAmount, $paidDays, $calendarDays)
        );

        return self::centsToAmount(intdiv($proratedCents + 50, 100) * 100);
    }

    public static function professionalTax(
        $state,
        $gender,
        $monthlyGross,
        $earnedGross,
        string $payrollPeriod
    ): string {
        $normalizedState = strtoupper(preg_replace('/\s+/', ' ', trim((string)$state)));
        $normalizedGender = strtoupper(trim((string)$gender));
        $monthlyCents = self::amountToCents($monthlyGross, 'monthly_gross');
        $earnedCents = self::amountToCents($earnedGross, 'earned_gross');

        if ($normalizedState === '') {
            throw new InvalidArgumentException('Office location state is required for professional tax.');
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])-01$/D', $payrollPeriod)) {
            throw new InvalidArgumentException('payroll_period must be the first day of a month (YYYY-MM-01).');
        }

        if ($normalizedState === 'ANDHRA PRADESH') {
            $taxCents = $monthlyCents <= 1500000
                ? 0
                : ($monthlyCents <= 2000000 ? 15000 : 20000);
        } elseif ($normalizedState === 'MAHARASHTRA' || $normalizedState === 'MAHARASTRA') {
            if (!in_array($normalizedGender, ['MALE', 'FEMALE'], true)) {
                throw new InvalidArgumentException('Gender must be Male or Female for Maharashtra professional tax.');
            }

            if ($earnedCents <= 750000) {
                $taxCents = 0;
            } elseif ($earnedCents <= 1000000) {
                $taxCents = $normalizedGender === 'MALE' ? 17500 : 0;
            } elseif ($earnedCents <= 2500000) {
                $taxCents = $normalizedGender === 'MALE'
                    ? (substr($payrollPeriod, 5, 2) === '02' ? 30000 : 20000)
                    : 0;
            } else {
                $taxCents = substr($payrollPeriod, 5, 2) === '02' ? 30000 : 20000;
            }
        } elseif ($normalizedState === 'GUJARAT') {
            $taxCents = $earnedCents < 1200000 ? 20000 : 0;
        } elseif ($normalizedState === 'TAMIL NADU' || $normalizedState === 'TAMILNADU') {
            $taxCents = $earnedCents > 1250000 ? 20900 : 0;
        } elseif ($normalizedState === 'TELANGANA') {
            $taxCents = $earnedCents <= 1500000
                ? 0
                : ($earnedCents <= 2000000 ? 15000 : 20000);
        } else {
            $taxCents = 0;
        }

        return self::centsToAmount($taxCents);
    }

    public static function centsToAmount(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);
        return $sign . intdiv($absolute, 100) . '.' . str_pad((string)($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
