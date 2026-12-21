<?php
namespace Hesabe\OpenCart;

/**
 * Values read from a return, a webhook or an enquiry are text from outside the shop, whoever
 * signed or encrypted them. Each one the extension keeps passes through here first.
 */
final class Text
{
    /**
     * @param mixed $value
     */
    public static function plain($value, int $max = 255): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = strip_tags((string)$value);
        $text = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        // Text that is not UTF-8 cannot be sent as JSON. Its ASCII is kept.
        if (preg_match('//u', $text) !== 1) {
            $text = (string)preg_replace('/[^\x20-\x7E]+/', '', $text);
        }
        // Cut by character: a cut between the two bytes of an Arabic letter leaves text that
        // json_encode() refuses.
        preg_match('/^.{0,' . max(0, $max) . '}/us', trim($text), $cut);

        return trim($cut[0] ?? '');
    }

    /**
     * An amount as three-decimal text without separators, the way Hesabe takes it, or null when
     * the value is not a number.
     *
     * @param mixed $value
     */
    public static function amount($value): ?string
    {
        // A number is formatted as it is. Turned into text first, PHP 7 writes a float with the
        // decimal comma of the server's locale, and 1,25 would be read as 125.
        if (is_int($value) || is_float($value)) {
            return is_finite((float)$value) ? number_format((float)$value, 3, '.', '') : null;
        }
        $text = is_string($value) ? str_replace(',', '', trim($value)) : '';

        return is_numeric($text) ? number_format((float)$text, 3, '.', '') : null;
    }
}
