<?php

namespace App\Support;

use App\Models\Account;
use Illuminate\Support\Facades\DB;

class AccountNumber
{
    protected static function incrementNumericString(string $number): string
    {
        // Increment arbitrary-length numeric string without integer overflow.
        $digits = str_split($number === '' ? '0' : $number);
        $carry = 1;

        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $sum = (int) $digits[$i] + $carry;
            $carry = $sum >= 10 ? 1 : 0;
            $digits[$i] = (string) ($sum % 10);

            if ($carry === 0) {
                break;
            }
        }

        if ($carry === 1) {
            array_unshift($digits, '1');
        }

        $incremented = ltrim(implode('', $digits), '0');

        return $incremented === '' ? '0' : $incremented;
    }

    public static function generate(): string
    {
        // Find the largest purely numeric account number without DB-specific casting.
        $maxNumeric = Account::query()
            ->pluck('number')
            ->filter(fn ($number) => is_string($number) && ctype_digit($number))
            ->reduce(function (?string $carry, string $number) {
                $normalized = ltrim($number, '0');
                $normalized = $normalized === '' ? '0' : $normalized;

                if ($carry === null) {
                    return $normalized;
                }

                $carryNorm = ltrim($carry, '0');
                $carryNorm = $carryNorm === '' ? '0' : $carryNorm;

                if (strlen($normalized) === strlen($carryNorm)) {
                    return $normalized > $carryNorm ? $normalized : $carryNorm;
                }

                return strlen($normalized) > strlen($carryNorm) ? $normalized : $carryNorm;
            }, null);

        $candidate = self::incrementNumericString($maxNumeric ?? '0');

        $tries = 0;
        while (Account::where('number', (string) $candidate)->exists() && $tries < 1000000) {
            $candidate = self::incrementNumericString((string) $candidate);
            $tries++;
        }

        return (string) $candidate;
    }
}
