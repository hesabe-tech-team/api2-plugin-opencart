<?php
namespace Hesabe\OpenCart;

/**
 * Anything that stops a call to Hesabe: no connection, an HTTP error, an answer that cannot be
 * read, or Hesabe's own refusal. The message is safe to log and to show to the merchant. It
 * never holds a key. The code is Hesabe's own when its answer carried one, otherwise 0.
 */
final class HesabeException extends \RuntimeException
{
    /**
     * Hesabe's code for an amount outside the range of the payment type that was asked for:
     * "Amount is not valid for the selected payment type. It must be within the allowed range."
     * A Deema session is refused with it under 10.000 KWD (sandbox, December 2026). The checkout
     * lists Deema from that amount, so a shopper meets this refusal only where the shop's amount
     * in KWD is not known or differs from Hesabe's.
     */
    public const AMOUNT_OUT_OF_RANGE = 527;
}
