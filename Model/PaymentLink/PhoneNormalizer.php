<?php
declare(strict_types=1);

namespace Amwal\Payments\Model\PaymentLink;

/**
 * Normalises a phone number to a Saudi mobile number in E.164 (+9665XXXXXXXX) without libphonenumber.
 * Handles Arabic-Indic digits, spaces/dashes, 00/+ prefixes and leading zeros. Amwal rejects the whole
 * payment link for any other number, and the phone is optional, so anything that is not a valid
 * Saudi mobile returns null and is left out of the request.
 */
class PhoneNormalizer
{
    private const DEFAULT_COUNTRY_CODE = '966';

    public function normalize(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $phone = strtr($phone, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        $hasPlus = str_starts_with(trim($phone), '+') || str_starts_with(trim($phone), '00');
        $digits = (string)preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (ltrim($digits, '0') === '') {
            return null;
        }

        if (!$hasPlus) {
            $digits = self::DEFAULT_COUNTRY_CODE . ltrim($digits, '0');
        }

        $e164 = '+' . $digits;

        return preg_match('/^\+9665\d{8}$/', $e164) === 1 ? $e164 : null;
    }

    /**
     * Any international mobile number as E.164, for the Buy now form and its one-time code (the code
     * can go to any country; only a Saudi number is ever passed on to Amwal, see normalize()).
     * The number must start with + or 00 and have 8 to 15 digits.
     */
    public function normalizeInternational(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        $phone = trim(strtr($phone, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]));

        if (!str_starts_with($phone, '+') && !str_starts_with($phone, '00')) {
            return null;
        }

        $digits = (string)preg_replace('/\D+/', '', $phone);
        if (str_starts_with($phone, '00')) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^[1-9]\d{7,14}$/', $digits) === 1 ? '+' . $digits : null;
    }
}
