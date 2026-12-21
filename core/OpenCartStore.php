<?php
namespace Hesabe\OpenCart;

/**
 * The shop, for the settlement rules: OpenCart's orders and the extension's own table. The same
 * class serves OpenCart 3 and 4, which differ here in one method name.
 */
final class OpenCartStore implements Store
{
    /** @var object OpenCart's registry. */
    private $registry;

    /** @var object OpenCart's database object. */
    private $db;

    /**
     * @param object $registry OpenCart's registry.
     */
    public function __construct($registry)
    {
        $this->registry = $registry;
        $this->db = $registry->get('db');
    }

    public function lock(int $orderId, int $seconds): bool
    {
        // MySQL's named lock: it holds across requests, and the server releases it when the
        // connection ends.
        $query = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($this->lockName($orderId)) . "', " . (int)$seconds . ") AS `locked`");

        return isset($query->row['locked']) && (string)$query->row['locked'] === '1';
    }

    public function unlock(int $orderId): void
    {
        $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->lockName($orderId)) . "')");
    }

    public function order(int $orderId): ?array
    {
        $query = $this->db->query("SELECT `order_status_id`, `total`, `currency_code`, `currency_value` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$orderId . "'");
        if (!$query->num_rows) {
            return null;
        }
        $row = $query->row;

        return [
            'status_id' => (int)$row['order_status_id'],
            'total' => $this->orderTotal($row),
            'currency' => strtoupper((string)$row['currency_code']),
        ];
    }

    public function checkouts(int $orderId): array
    {
        $query = $this->db->query("SELECT `token`, `amount`, `currency`, `status` FROM `" . DB_PREFIX . Schema::TABLE . "` WHERE `order_id` = '" . (int)$orderId . "' ORDER BY `hesabe_checkout_id`");
        $checkouts = [];
        foreach ($query->rows as $row) {
            $checkouts[(string)$row['token']] = ['amount' => (string)$row['amount'], 'currency' => (string)$row['currency'], 'status' => (string)$row['status']];
        }

        return $checkouts;
    }

    public function markCheckout(string $token, string $status, string $paymentId): void
    {
        $this->db->query("UPDATE `" . DB_PREFIX . Schema::TABLE . "` SET `status` = '" . $this->db->escape($status) . "'"
            . ($paymentId === '' ? '' : ", `payment_id` = '" . $this->db->escape(substr($paymentId, 0, 64)) . "'")
            . ", `date_modified` = NOW() WHERE `token` = '" . $this->db->escape($token) . "'");
    }

    public function completeOrder(int $orderId, string $comment): void
    {
        $this->registry->get('load')->model('checkout/order');
        $orders = $this->registry->get('model_checkout_order');
        $statusId = (int)$this->registry->get('config')->get('payment_hesabe_order_status_id');

        // OpenCart confirms the order to the customer when it leaves status 0. The comment is
        // for the merchant, so the history line itself is not emailed (notify = false).
        if (version_compare(VERSION, '4.0.0.0', '>=')) {
            $orders->addHistory($orderId, $statusId, $comment, false);
        } else {
            $orders->addOrderHistory($orderId, $statusId, $comment, false);
        }
    }

    public function note(int $orderId, string $comment): void
    {
        // Written straight to the table: OpenCart's own method would run its status rules, and
        // a note changes no status.
        $this->db->query("INSERT INTO `" . DB_PREFIX . "order_history` SET `order_id` = '" . (int)$orderId . "', `order_status_id` = (SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$orderId . "'), `notify` = '0', `comment` = '" . $this->db->escape($comment) . "', `date_added` = NOW()");
    }

    public function log(string $message): void
    {
        $this->registry->get('log')->write('Hesabe: ' . $message);
    }

    /**
     * The order's total in the currency the customer chose, as OpenCart shows it: the stored
     * total is in the shop's default currency.
     *
     * @param array<string, mixed> $row A row of the order table.
     */
    public function orderTotal(array $row): string
    {
        $total = $this->registry->get('currency')->format((float)$row['total'], (string)$row['currency_code'], (float)$row['currency_value'], false);

        return (string)Text::amount($total);
    }

    private function lockName(int $orderId): string
    {
        return 'hesabe_' . substr(md5(DB_DATABASE . DB_PREFIX), 0, 12) . '_' . $orderId;
    }
}
