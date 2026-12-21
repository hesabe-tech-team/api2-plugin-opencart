<?php
namespace Hesabe\OpenCart;

/**
 * What the settlement rules need from the shop. OpenCartStore is the shop; the tests use one
 * held in memory.
 */
interface Store
{
    /**
     * Takes the order's lock, waiting up to $seconds. Holds across requests.
     */
    public function lock(int $orderId, int $seconds): bool;

    public function unlock(int $orderId): void;

    /**
     * The order as it is now, read past any cache.
     *
     * @return array{status_id:int,total:string,currency:string}|null `total` is in the order's
     *                                                               currency. Null when no such order.
     */
    public function order(int $orderId): ?array;

    /**
     * The payment sessions the order started, keyed by Hesabe's token.
     *
     * @return array<string, array{amount:string,currency:string,status:string}> `status` is
     *         `started`, `paid`, `failed`, or `conflict` for a payment a person has to look at.
     */
    public function checkouts(int $orderId): array;

    public function markCheckout(string $token, string $status, string $paymentId): void;

    /**
     * Moves the order to the merchant's "paid" status, which confirms it to the customer.
     *
     * @throws \Throwable When OpenCart does not complete the order. It sends the order's emails
     *                    before it stores the status, so a mail server that refuses them stops it.
     */
    public function completeOrder(int $orderId, string $comment): void;

    /**
     * Adds a line to the order's history without changing its status or notifying anyone.
     */
    public function note(int $orderId, string $comment): void;

    public function log(string $message): void;
}
