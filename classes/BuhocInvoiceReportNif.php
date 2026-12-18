<?php
/**
 * Buhoc Invoice Report for Accountants · format of tax IDs.
 *
 * Checks the format and the control character of Spanish NIF, NIE and CIF, and the general
 * format of EU VAT numbers. It does not ask VIES whether a VAT number is registered.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportNif
{
    /** Format of the VAT number after the country prefix (EL for Greece). */
    private const EU_FORMATS = [
        'AT' => 'U\d{8}', 'BE' => '[01]\d{9}', 'BG' => '\d{9,10}', 'CY' => '\d{8}[A-Z]', 'CZ' => '\d{8,10}',
        'DE' => '\d{9}', 'DK' => '\d{8}', 'EE' => '\d{9}', 'EL' => '\d{9}', 'ES' => '[A-Z0-9]\d{7}[A-Z0-9]',
        'FI' => '\d{8}', 'FR' => '[A-Z0-9]{2}\d{9}', 'HR' => '\d{11}', 'HU' => '\d{8}', 'IE' => '\d{7}[A-Z]{1,2}|\d[A-Z+*]\d{5}[A-Z]',
        'IT' => '\d{11}', 'LT' => '\d{9}|\d{12}', 'LU' => '\d{8}', 'LV' => '\d{11}', 'MT' => '\d{8}', 'NL' => '\d{9}B\d{2}',
        'PL' => '\d{10}', 'PT' => '\d{9}', 'RO' => '\d{2,10}', 'SE' => '\d{12}', 'SI' => '\d{8}', 'SK' => '\d{10}',
    ];

    /**
     * @param string $value tax ID as written in the address
     * @param string $countryIso country of the address
     *
     * @return bool|null null when the country has no known format
     */
    public static function isValid($value, $countryIso)
    {
        $value = strtoupper(preg_replace('/[\s.\-\/]/', '', (string) $value));
        // Empty, or a placeholder such as «SIN-NIF» or «N/A» written by a point of sale: no tax ID.
        if (!preg_match('/\d/', $value)) {
            return null;
        }
        $countryIso = strtoupper((string) $countryIso);
        if ($countryIso === 'ES') {
            if (strpos($value, 'ES') === 0 && strlen($value) === 11) {
                $value = substr($value, 2);
            }

            return self::isValidSpanish($value);
        }
        $prefix = $countryIso === 'GR' ? 'EL' : $countryIso;
        if (!isset(self::EU_FORMATS[$prefix])) {
            return null;
        }
        if (strpos($value, $prefix) === 0) {
            $value = substr($value, 2);
        }

        return (bool) preg_match('/^(' . self::EU_FORMATS[$prefix] . ')$/', $value);
    }

    /** Spanish NIF (DNI), NIE or CIF with its control character. */
    public static function isValidSpanish($value)
    {
        $letters = 'TRWAGMYFPDXBNJZSQVHLCKE';
        if (preg_match('/^(\d{8})([A-Z])$/', $value, $m)) {
            return $letters[(int) $m[1] % 23] === $m[2];
        }
        if (preg_match('/^([XYZ])(\d{7})([A-Z])$/', $value, $m)) {
            $number = (int) (strpos('XYZ', $m[1]) . $m[2]);

            return $letters[$number % 23] === $m[3];
        }
        if (preg_match('/^([KLM])(\d{7})([A-Z])$/', $value, $m)) {
            return $letters[(int) $m[2] % 23] === $m[3];
        }
        if (preg_match('/^([ABCDEFGHJNPQRSUVW])(\d{7})([0-9A-J])$/', $value, $m)) {
            $sum = 0;
            for ($i = 0; $i < 7; ++$i) {
                $digit = (int) $m[2][$i];
                if ($i % 2 === 0) {
                    $digit *= 2;
                    $digit = (int) ($digit / 10) + $digit % 10;
                }
                $sum += $digit;
            }
            $control = (10 - $sum % 10) % 10;
            $letter = 'JABCDEFGHI'[$control];
            if (strpos('PQRSNW', $m[1]) !== false) {
                return $m[3] === $letter;
            }
            if (strpos('ABEH', $m[1]) !== false) {
                return $m[3] === (string) $control;
            }

            return $m[3] === (string) $control || $m[3] === $letter;
        }

        return false;
    }
}
