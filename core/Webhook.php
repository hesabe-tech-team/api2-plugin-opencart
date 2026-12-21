<?php
namespace Hesabe\OpenCart;

/**
 * Hesabe's webhook for Checkout API 3.0, the backup to the shopper's return.
 */
final class Webhook
{
    /**
     * Checks the `x-signature` header.
     *
     * As seen on the sandbox in November 2026 and confirmed by Hesabe: HMAC-SHA256 in lowercase
     * hex, keyed with the merchant's access code, over every top-level value of the JSON body
     * except `blocks` (a display layout), in the order Hesabe sends them, joined without a
     * separator. A webhook for a version 2.0 checkout carries no signature and is never accepted.
     *
     * @param array<string, mixed> $body The decoded body, as received.
     */
    public static function isSignatureValid(
        array $body,
        string $signature,
        #[\SensitiveParameter]
        string $accessCode
    ): bool {
        $signature = strtolower(trim($signature));
        if ($accessCode === '' || $signature === '') {
            return false;
        }
        unset($body['blocks']);
        foreach ($body as $value) {
            if (is_array($value) || is_object($value)) {
                return false;
            }
        }

        // implode() turns numbers and booleans into text the way Hesabe's PHP sender does.
        return hash_equals(hash_hmac('sha256', implode('', $body), $accessCode), $signature);
    }

    /**
     * The fields of a webhook the extension acts on. The rest of the body goes no further. A
     * webhook names the payment by its token alone: it carries no payment id (sandbox, December
     * 2026).
     *
     * @param array<string, mixed> $body The decoded body, as received.
     *
     * @return array{reference_number:string,token:string,status:string,amount:string}
     */
    public static function fields(array $body): array
    {
        $fields = [];
        foreach (['reference_number', 'token', 'status', 'amount'] as $name) {
            $fields[$name] = Text::plain($body[$name] ?? '');
        }

        return $fields;
    }
}
