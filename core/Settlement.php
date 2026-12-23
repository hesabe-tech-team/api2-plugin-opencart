<?php
namespace Hesabe\OpenCart;

/**
 * Applies what Hesabe reports about a payment to its order.
 *
 * Two things report a payment: the shopper's return and Hesabe's webhook. Neither marks an order
 * paid on its own word. An order is paid when Hesabe says so, in its answer to the Transaction
 * Enquiry or in a webhook it signed, and only for a payment session the order itself started,
 * for the total the order has now.
 *
 * The return comes first: it asks the Transaction Enquiry while the shopper waits, so the page
 * they land on shows the order as Hesabe has it. The webhook is the backup for a shopper who
 * never comes back. The two often arrive within a second of each other, and Hesabe retries a
 * webhook, so every change happens under a per-order lock.
 *
 * An unpaid order stays what OpenCart calls a missing order (status 0). Giving it any other
 * status would make OpenCart send the order confirmation, so a failed payment only leaves a line
 * in the order's history.
 */
final class Settlement
{
    /** The order is now paid. */
    public const PAID = 'paid';

    /** Hesabe confirms a payment the order already has. */
    public const ALREADY_PAID = 'already_paid';

    /** The payment session is now marked failed. */
    public const FAILED = 'failed';

    /** Hesabe reports a failed payment the extension already knew about. */
    public const ALREADY_FAILED = 'already_failed';

    /** Hesabe confirms the payment, but OpenCart did not complete the order; the next report tries again. */
    public const INCOMPLETE = 'incomplete';

    /** Hesabe has no final answer for the order's sessions; nothing changed. */
    public const WAITING = 'waiting';

    /** Hesabe and the order disagree; nothing changed, the order has a note for a person. */
    public const CONFLICT = 'conflict';

    /** A webhook for a payment the order did not start; nothing changed. */
    public const IGNORED = 'ignored';

    /** Hesabe could not be asked; nothing changed. */
    public const UNREACHABLE = 'unreachable';

    /** Another request is updating the order; nothing changed. */
    public const BUSY = 'busy';

    /** No such order. */
    public const NOT_FOUND = 'not_found';

    /** How long a request waits for another one to finish with the order, in seconds. */
    private const LOCK_SECONDS = 15;

    private Store $store;
    private Client $client;

    public function __construct(Store $store, Client $client)
    {
        $this->store = $store;
        $this->client = $client;
    }

    /**
     * Asks Hesabe's Transaction Enquiry about the order and applies what it holds: every
     * confirmed payment of the order's own sessions, or else the newest attempt. The order's id
     * is the reference its sessions were started with.
     *
     * @param string $source What asked, for the order's history.
     */
    public function enquire(int $orderId, string $source): string
    {
        try {
            $attempts = $this->client->attempts((string)$orderId);
        } catch (HesabeException $exception) {
            $this->store->log(sprintf('Order %d: the Transaction Enquiry failed (%s). %s', $orderId, $source, $exception->getMessage()));

            return self::UNREACHABLE;
        }

        return $this->locked($orderId, function (array $order) use ($orderId, $attempts, $source): string {
            $checkouts = $this->store->checkouts($orderId);
            $own = [];
            foreach ($attempts as $attempt) {
                if (isset($checkouts[$attempt['token'] ?? ''])) {
                    $own[] = $attempt;
                }
            }
            $confirmed = self::confirmed($own);
            if (!$confirmed) {
                $record = self::newest($own);

                return $record === null ? self::WAITING : $this->apply($orderId, $order, $checkouts, $record, $source);
            }

            // Oldest first: the first payment that fits pays the order, and one more is left on
            // the order as a note for a person. A shopper can pay two sessions of one order.
            $outcomes = [];
            foreach ($confirmed as $record) {
                $outcomes[] = $this->apply($orderId, $order, $checkouts, $record, $source);
                $order = $this->store->order($orderId) ?? $order;
                $checkouts = $this->store->checkouts($orderId);
            }
            foreach ([self::PAID, self::ALREADY_PAID, self::INCOMPLETE] as $outcome) {
                if (in_array($outcome, $outcomes, true)) {
                    return $outcome;
                }
            }

            return $outcomes[0];
        });
    }

    /**
     * Applies a webhook whose signature has been checked.
     *
     * @param array<string, string> $webhook The fields from Webhook::fields().
     */
    public function fromWebhook(array $webhook): string
    {
        $reference = $webhook['reference_number'] ?? '';
        if ($reference === '' || !ctype_digit($reference)) {
            return self::NOT_FOUND;
        }
        $orderId = (int)$reference;

        return $this->locked($orderId, function (array $order) use ($orderId, $webhook): string {
            $checkouts = $this->store->checkouts($orderId);
            // On an account several shops share, another shop's order can have the same number.
            if (!isset($checkouts[$webhook['token'] ?? ''])) {
                return self::IGNORED;
            }

            return $this->apply($orderId, $order, $checkouts, $webhook, 'Hesabe webhook');
        });
    }

    /**
     * Records that the shopper came back from a session without a payment, when Hesabe has
     * nothing final for it: a shopper who cancelled on Hesabe's page, or a method the account
     * does not have. A payment Hesabe confirms later still pays the order.
     *
     * @param string $reason Hesabe's own words from the return, as plain text, or ''.
     */
    public function returnedUnpaid(int $orderId, string $token, string $reason): string
    {
        return $this->locked($orderId, function (array $order) use ($orderId, $token, $reason): string {
            $checkouts = $this->store->checkouts($orderId);
            if (!isset($checkouts[$token])) {
                return self::IGNORED;
            }
            if ($checkouts[$token]['status'] === 'paid') {
                return self::ALREADY_PAID;
            }
            if ($checkouts[$token]['status'] !== 'started') {
                return self::ALREADY_FAILED;
            }
            $this->store->markCheckout($token, 'failed', '');
            $this->store->note($orderId, $reason === ''
                ? sprintf('The customer returned from Hesabe without paying (token %s).', $token)
                : sprintf('The customer returned from Hesabe without paying (token %s): %s', $token, $reason));

            return self::FAILED;
        });
    }

    /**
     * Applies one record, from the enquiry or the webhook, to a locked order. The record's token
     * is one of the order's own sessions.
     *
     * @param array{status_id:int,total:string,currency:string}                 $order
     * @param array<string, array{amount:string,currency:string,status:string}> $checkouts
     * @param array<string, string>                                             $record
     */
    private function apply(int $orderId, array $order, array $checkouts, array $record, string $source): string
    {
        $token = $record['token'];
        $checkout = $checkouts[$token];
        $status = strtoupper(trim($record['status'] ?? ''));
        $paymentId = $record['PaymentID'] ?? '';

        if ($status === 'SUCCESSFUL') {
            // A session marked paid whose order is still unpaid was cut short while OpenCart
            // completed the order. It goes through the checks again.
            if ($checkout['status'] === 'paid' && $order['status_id'] !== 0) {
                // A webhook paid it without a payment id; the enquiry has one.
                if ($paymentId !== '') {
                    $this->store->markCheckout($token, 'paid', $paymentId);
                }

                return self::ALREADY_PAID;
            }
            // Already noted on the order. Hesabe retries a webhook, and the return asks as well.
            if ($checkout['status'] === 'conflict') {
                return self::CONFLICT;
            }
            $charged = Text::amount($record['amount'] ?? null);
            $total = Text::amount($order['total']);
            $paidBefore = self::paidToken($checkouts, $token);

            if ($paidBefore !== null) {
                return $this->conflict($orderId, $token, 'paid', $paymentId, sprintf(
                    'Hesabe reports a second payment for this order (%s, token %s). It was already paid with token %s. Check both in the Hesabe Merchant Panel.',
                    $source,
                    $token,
                    $paidBefore
                ));
            }
            if ($order['status_id'] !== 0) {
                return $this->conflict($orderId, $token, 'conflict', $paymentId, sprintf(
                    'Hesabe reports this order paid (%s, %s, token %s), but the order was no longer awaiting payment, so it was not changed. Check it in the Hesabe Merchant Panel.',
                    $source,
                    $charged ?? '?',
                    $token
                ));
            }
            if ($checkout['amount'] !== $total || $checkout['currency'] !== $order['currency']) {
                return $this->conflict($orderId, $token, 'conflict', $paymentId, sprintf(
                    'Hesabe reports a payment (%s, token %s) for a session of %s %s, but the order is now %s %s. The order was not changed.',
                    $source,
                    $token,
                    $checkout['amount'],
                    $checkout['currency'],
                    $total ?? '?',
                    $order['currency']
                ));
            }
            // In another currency Hesabe reports the dinars it charged after converting (1.00 USD
            // came back as 0.311, sandbox, November 2026), so only a KWD amount can be compared.
            if ($charged === null || ($order['currency'] === 'KWD' && $charged !== $total)) {
                return $this->conflict($orderId, $token, 'conflict', $paymentId, sprintf(
                    'Hesabe reports a payment of %s (%s, token %s) for this order of %s %s. The order was not changed.',
                    $charged ?? '?',
                    $source,
                    $token,
                    $total ?? '?',
                    $order['currency']
                ));
            }

            $this->store->markCheckout($token, 'paid', $paymentId);
            $payment = $paymentId === '' ? sprintf('token %s', $token) : sprintf('token %s, payment ID %s', $token, $paymentId);
            try {
                $this->store->completeOrder($orderId, $order['currency'] === 'KWD'
                    ? sprintf('Hesabe confirms the payment (%s, %s).', $source, $payment)
                    : sprintf('Hesabe confirms the payment (%s, %s): %s KWD charged for %s %s.', $source, $payment, $charged, $total, $order['currency']));
            } catch (\Throwable $error) {
                // OpenCart sends the order's emails before it stores the new status, and a mail
                // server that refuses them ends the request there (OpenCart 3.0 and 4.1). The
                // session goes back to started, so the next report completes the order.
                $this->store->markCheckout($token, 'started', $paymentId);
                $this->store->log(sprintf(
                    'Order %d: Hesabe confirms the payment (%s, %s), but OpenCart did not complete the order: %s The order stays a missing order until Hesabe reports the payment again.',
                    $orderId,
                    $source,
                    $payment,
                    Text::plain($error->getMessage(), 300)
                ));

                return self::INCOMPLETE;
            }

            return self::PAID;
        }

        if ($status === 'FAILED') {
            if ($checkout['status'] === 'paid') {
                return self::ALREADY_PAID;
            }
            if ($checkout['status'] !== 'started') {
                return self::ALREADY_FAILED;
            }
            $this->store->markCheckout($token, 'failed', $paymentId);
            $this->store->note($orderId, sprintf('Hesabe reports the payment failed (%s, token %s).', $source, $token));

            return self::FAILED;
        }

        return self::WAITING;
    }

    /**
     * The payments Hesabe confirms among the order's own attempts, one per session, oldest
     * first.
     *
     * @param array<int, array<string, string>> $attempts Newest first, as Hesabe lists them.
     *
     * @return array<int, array<string, string>>
     */
    private static function confirmed(array $attempts): array
    {
        $byToken = [];
        foreach (array_reverse($attempts) as $attempt) {
            if (strtoupper(trim($attempt['status'] ?? '')) === 'SUCCESSFUL' && !isset($byToken[$attempt['token']])) {
                $byToken[$attempt['token']] = $attempt;
            }
        }
        $timed = [];
        foreach (array_values($byToken) as $position => $attempt) {
            $timed[] = [self::kuwaitTime($attempt['datetime'] ?? '') ?? PHP_INT_MAX, $position, $attempt];
        }
        // The position settles a tie: usort() keeps equal items in order only from PHP 8.0.
        usort($timed, static function (array $a, array $b): int {
            return [$a[0], $a[1]] <=> [$b[0], $b[1]];
        });

        return array_column($timed, 2);
    }

    /**
     * The newest of the order's own attempts, or null when there is none.
     *
     * @param array<int, array<string, string>> $attempts
     *
     * @return array<string, string>|null
     */
    private static function newest(array $attempts): ?array
    {
        $latest = null;
        $latestTime = null;
        foreach ($attempts as $attempt) {
            $time = self::kuwaitTime($attempt['datetime'] ?? '');
            if ($latest === null || ($time !== null && ($latestTime === null || $time > $latestTime))) {
                $latest = $attempt;
                $latestTime = $time;
            }
        }

        return $latest;
    }

    /**
     * Another session of the order that is marked paid, or null.
     *
     * @param array<string, array{amount:string,currency:string,status:string}> $checkouts
     */
    private static function paidToken(array $checkouts, string $except): ?string
    {
        foreach ($checkouts as $token => $checkout) {
            if ($checkout['status'] === 'paid' && (string)$token !== $except) {
                return (string)$token;
            }
        }

        return null;
    }

    /**
     * Runs $work on the order as it is now, while holding the order's lock.
     *
     * @param callable(array{status_id:int,total:string,currency:string}): string $work
     */
    private function locked(int $orderId, callable $work): string
    {
        if (!$this->store->lock($orderId, self::LOCK_SECONDS)) {
            return self::BUSY;
        }
        try {
            $order = $this->store->order($orderId);

            return $order === null ? self::NOT_FOUND : $work($order);
        } finally {
            $this->store->unlock($orderId);
        }
    }

    /**
     * Hesabe took a payment the order cannot take. The session remembers it (`paid` for a second
     * payment of a paid order, else `conflict`), the order gets a note, and a person decides.
     */
    private function conflict(int $orderId, string $token, string $mark, string $paymentId, string $note): string
    {
        $this->store->markCheckout($token, $mark, $paymentId);
        $this->store->note($orderId, $note);
        $this->store->log(sprintf('Order %d: %s', $orderId, $note));

        return self::CONFLICT;
    }

    /**
     * Hesabe's times are Kuwait time without a zone (production, October 2026).
     */
    private static function kuwaitTime(string $value): ?int
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', trim($value), new \DateTimeZone('Asia/Kuwait'));

        return $time === false ? null : $time->getTimestamp();
    }
}
