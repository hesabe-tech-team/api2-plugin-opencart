<?php
namespace Hesabe\OpenCart;

/**
 * Hesabe's payload encryption: AES-256-CBC over text padded to 32-byte blocks, sent as lowercase
 * hex. Decrypting an answer shows that it was written with the merchant's keys and nothing more:
 * it carries no integrity check.
 */
final class Crypt
{
    /** Hesabe pads to 32 bytes, twice the cipher's block, with the pad length as the pad byte. */
    private const PAD_BLOCK = 32;

    public static function encrypt(
        string $plain,
        #[\SensitiveParameter]
        string $secretKey,
        #[\SensitiveParameter]
        string $ivKey
    ): string {
        self::requireKeys($secretKey, $ivKey);
        $pad = self::PAD_BLOCK - (strlen($plain) % self::PAD_BLOCK);
        $cipher = openssl_encrypt(
            $plain . str_repeat(chr($pad), $pad),
            'AES-256-CBC',
            $secretKey,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            $ivKey
        );
        if ($cipher === false) {
            throw new HesabeException('The request to Hesabe could not be encrypted.');
        }

        return bin2hex($cipher);
    }

    /**
     * @return string|null The text, or null when the value is not something these keys wrote.
     */
    public static function decrypt(
        string $hex,
        #[\SensitiveParameter]
        string $secretKey,
        #[\SensitiveParameter]
        string $ivKey
    ): ?string {
        self::requireKeys($secretKey, $ivKey);
        $hex = trim($hex);
        if ($hex === '' || strlen($hex) % (2 * 16) !== 0 || !ctype_xdigit($hex)) {
            return null;
        }
        $plain = openssl_decrypt(
            (string)hex2bin($hex),
            'AES-256-CBC',
            $secretKey,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            $ivKey
        );
        if ($plain === false || $plain === '') {
            return null;
        }
        $length = strlen($plain);
        $pad = ord($plain[$length - 1]);
        if ($pad >= 1 && $pad <= self::PAD_BLOCK && $pad <= $length && strspn($plain, chr($pad), $length - $pad) === $pad) {
            return substr($plain, 0, $length - $pad);
        }

        // Some of Hesabe's answers are padded with zero bytes instead (sandbox, 2026).
        return rtrim($plain, "\0");
    }

    /**
     * OpenSSL pads a short key with zero bytes and only warns about a short IV, so a mistyped
     * key would be sent to Hesabe as a different key. The lengths are checked here instead.
     */
    private static function requireKeys(
        #[\SensitiveParameter]
        string $secretKey,
        #[\SensitiveParameter]
        string $ivKey
    ): void {
        if (strlen($secretKey) !== 32 || strlen($ivKey) !== 16) {
            throw new HesabeException('The Secret Key must be 32 characters and the IV Key 16 characters.');
        }
    }
}
