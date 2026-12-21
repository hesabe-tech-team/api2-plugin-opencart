<?php
namespace Hesabe\OpenCart;

/**
 * Anything that stops a call to Hesabe: no connection, an HTTP error, an answer that cannot be
 * read, or Hesabe's own refusal. The message is safe to log and to show to the merchant. It
 * never holds a key.
 */
final class HesabeException extends \RuntimeException
{
}
