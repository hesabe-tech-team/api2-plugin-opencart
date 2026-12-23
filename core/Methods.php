<?php
namespace Hesabe\OpenCart;

/**
 * The payment methods the extension can list at checkout, and the Hesabe payment type each one
 * opens. A session created with one payment type opens Hesabe's page for that method alone
 * (KNET's own page for type 1), as seen on the sandbox in December 2026.
 */
final class Methods
{
    /** The entry that opens Hesabe's payment page with every method the account has. */
    public const ALL = 'all';

    /**
     * OpenCart 3 shows one checkout entry per payment extension, so each method has an extension
     * of its own there, named with this prefix and the method's key. `hesabe_knet` without it is
     * the KNET extension of 2020, which a shop may still have installed.
     */
    public const EXTENSION_PREFIX = 'hesabe_method_';

    /**
     * For each method, the payment types that stand for it. A session is started with the first
     * one the account has. An account has one card gateway or the other (2 MPGS, 5 CyberSource),
     * and one American Express type.
     *
     * Apple Pay is two entries, the two Hesabe's own page lists. Hesabe names one type for
     * each (December 2026): "Apple Pay" opens 13, its credit type, and "Apple Pay (KNET)" opens
     * 11, KNET debit. The other types stand in on an account without those: 9 MPGS, 10
     * CyberSource and 14 American Express for "Apple Pay", 12 KNET credit for "Apple Pay
     * (KNET)". On the sandbox in December 2026 a session of type 13 or 10 opens Hesabe's page
     * with "Apple Pay", one of type 11 with "Apple Pay (Knet)", and one of type 9 with both.
     *
     * Deema (18) is paid on Deema's own page, and has a smallest order: see MINIMUM_KWD.
     */
    private const TYPES = [
        'knet' => [1],
        'card' => [2, 5],
        'amex' => [7, 8],
        'applepay' => [13, 9, 10, 14],
        'applepay_knet' => [11, 12],
        'googlepay' => [16],
        'samsungpay' => [20],
        'deema' => [18],
    ];

    /**
     * The smallest order a method takes, in KWD. Deema requires 10.000 KWD (Hesabe, December
     * 2026): on the sandbox a Deema session of 9.999 KWD is refused with
     * HesabeException::AMOUNT_OUT_OF_RANGE, and one of 10.000 KWD opens.
     */
    private const MINIMUM_KWD = [
        'deema' => 10.0,
    ];

    /**
     * @return array<int, string> The methods, in the order the settings page lists them.
     */
    public static function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public static function isKnown(string $key): bool
    {
        return $key === self::ALL || isset(self::TYPES[$key]);
    }

    /**
     * Whether a method can be offered. Until the account's types have been read from Hesabe
     * (an empty list), every method the merchant ticked is offered.
     *
     * @param array<int, int> $accountTypes The payment types Hesabe lists for the account.
     */
    public static function isAvailable(string $key, array $accountTypes): bool
    {
        if ($key === self::ALL) {
            return true;
        }
        if (!isset(self::TYPES[$key])) {
            return false;
        }

        return !$accountTypes || (bool)array_intersect(self::TYPES[$key], $accountTypes);
    }

    /**
     * Whether a method takes an order of this many KWD. The amount counts to three decimals,
     * as it is sent to Hesabe.
     */
    public static function takes(string $key, float $kwd): bool
    {
        return !isset(self::MINIMUM_KWD[$key]) || round($kwd, 3) >= self::MINIMUM_KWD[$key];
    }

    /**
     * The `paymentType` to start a session with: 0 for Hesabe's own list, otherwise the first of
     * the method's types the account has.
     *
     * @param array<int, int> $accountTypes The payment types Hesabe lists for the account.
     */
    public static function paymentType(string $key, array $accountTypes): int
    {
        if ($key === self::ALL || !isset(self::TYPES[$key])) {
            return 0;
        }
        foreach (self::TYPES[$key] as $type) {
            if (in_array($type, $accountTypes, true)) {
                return $type;
            }
        }

        return self::TYPES[$key][0];
    }
}
