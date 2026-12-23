<?php
namespace Hesabe\OpenCart;

/**
 * The payment flow both OpenCart packages run: which methods the checkout lists, starting a
 * session for an order, and what happens when the shopper returns or Hesabe's webhook arrives.
 * The controllers of each OpenCart version only build addresses and pages around it.
 */
final class Gateway
{
    /** Every setting of the extension starts with this. */
    public const SETTING = 'payment_hesabe_';

    /** @var object OpenCart's registry. */
    private $registry;

    /** @var object OpenCart's config. */
    private $config;

    /** @var object OpenCart's database object. */
    private $db;

    /**
     * @param object $registry OpenCart's registry.
     */
    public function __construct($registry)
    {
        $this->registry = $registry;
        $this->config = $registry->get('config');
        $this->db = $registry->get('db');
    }

    /** Whether the extension is switched on and has its four keys. */
    public function isConfigured(): bool
    {
        return $this->config->get(self::SETTING . 'status') && $this->hasKeys();
    }

    /**
     * Whether the four keys are stored. A payment that is on its way is still settled after the
     * merchant switches the extension off, so the return and the webhook ask for the keys alone.
     */
    private function hasKeys(): bool
    {
        foreach (['merchant_code', 'access_code', 'secret_key', 'iv_key'] as $name) {
            if (trim((string)$this->config->get(self::SETTING . $name)) === '') {
                return false;
            }
        }

        return true;
    }

    /** Null without the keys: nothing can be asked of Hesabe, so nothing changes. */
    private function settlement(): ?Settlement
    {
        return $this->hasKeys() ? new Settlement(new OpenCartStore($this->registry), $this->client()) : null;
    }

    public function client(): Client
    {
        return new Client(
            (string)$this->config->get(self::SETTING . 'merchant_code'),
            (string)$this->config->get(self::SETTING . 'access_code'),
            (string)$this->config->get(self::SETTING . 'secret_key'),
            (string)$this->config->get(self::SETTING . 'iv_key'),
            $this->config->get(self::SETTING . 'environment') !== 'production'
        );
    }

    /**
     * The methods the checkout lists, in the order the settings page shows them. One entry,
     * Methods::ALL, when the merchant chose Hesabe's own page or ticked nothing.
     *
     * Given the order's total, a method is left out of an order under its minimum, which keeps
     * Deema off a checkout it cannot take. The minimum is in KWD. A total the shop cannot turn
     * into KWD leaves the method listed, and Hesabe then refuses a session that is too small.
     *
     * @param float|null $total The order's total in the shop's default currency, as OpenCart
     *                          hands it to a payment extension. Null lists the methods for
     *                          any amount.
     *
     * @return array<int, string>
     */
    public function listedMethods(?float $total = null): array
    {
        if (!$this->isConfigured()) {
            return [];
        }
        if ($this->config->get(self::SETTING . 'display') === 'page') {
            return [Methods::ALL];
        }
        $ticked = $this->config->get(self::SETTING . 'methods');
        $ticked = is_array($ticked) ? $ticked : [];
        $types = $this->accountTypes();
        $listed = [];
        foreach (Methods::keys() as $key) {
            if (in_array($key, $ticked, true) && Methods::isAvailable($key, $types)) {
                $listed[] = $key;
            }
        }

        if (!$listed) {
            return [Methods::ALL];
        }
        $kwd = $total === null ? null : $this->inKwd($total);
        if ($kwd === null) {
            return $listed;
        }

        return array_values(array_filter($listed, static function (string $key) use ($kwd): bool {
            return Methods::takes($key, $kwd);
        }));
    }

    /**
     * A total of the shop's default currency in KWD, at the shop's own rate. Null when the shop
     * does not have KWD among its currencies, so the amount in KWD is not known.
     */
    private function inKwd(float $total): ?float
    {
        $currency = $this->registry->get('currency');
        $default = (string)$this->config->get('config_currency');
        if (!$currency->has('KWD') || !$currency->has($default)) {
            return null;
        }

        return (float)$currency->convert($total, $default, 'KWD');
    }

    /**
     * The payment types Hesabe listed for the account when the settings were last saved.
     *
     * @return array<int, int>
     */
    public function accountTypes(): array
    {
        $types = $this->config->get(self::SETTING . 'account_types');

        return is_array($types) ? array_values(array_map('intval', $types)) : [];
    }

    /**
     * A new key for a session's return address. It names the session to the shop without the
     * shopper's cookie, which a browser may hold back on the way in from another site.
     */
    public static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Starts a payment session for an order and returns the address to send the shopper to.
     *
     * @param string $key        A key from newKey(), already part of $returnUrl.
     * @param string $returnUrl  The shop's return address.
     * @param string $webhookUrl The shop's webhook address.
     */
    public function start(int $orderId, string $method, string $key, string $returnUrl, string $webhookUrl): string
    {
        $query = $this->db->query("SELECT `order_status_id`, `total`, `currency_code`, `currency_value`, `firstname`, `lastname`, `email`, `telephone` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$orderId . "'");
        if (!$query->num_rows || (int)$query->row['order_status_id'] !== 0) {
            throw new HesabeException(sprintf('Order %d is not awaiting payment.', $orderId));
        }
        if (!in_array($method, $this->listedMethods(), true)) {
            throw new HesabeException(sprintf('The payment method "%s" is not offered.', Text::plain($method, 32)));
        }
        $order = $query->row;
        $amount = (new OpenCartStore($this->registry))->orderTotal($order);
        $currency = strtoupper((string)$order['currency_code']);
        $type = Methods::paymentType($method, $this->accountTypes());

        $fields = [
            'amount' => $amount,
            'currency' => $currency,
            'paymentType' => $type,
            // 3.0 makes Hesabe sign its webhook (`x-signature`). A 2.0 webhook is unsigned.
            'version' => '3.0',
            'orderReferenceNumber' => (string)$orderId,
            'variable1' => (string)$orderId,
            'responseUrl' => $returnUrl,
            'failureUrl' => $returnUrl,
            'webhookUrl' => $webhookUrl,
        ];
        $customer = [];
        $name = trim(Text::plain($order['firstname'], 60) . ' ' . Text::plain($order['lastname'], 60));
        if ($name !== '') {
            $customer['name'] = $name;
        }
        if (filter_var((string)$order['email'], FILTER_VALIDATE_EMAIL)) {
            $customer['email'] = (string)$order['email'];
        }
        $mobile = (string)preg_replace('/\D+/', '', (string)$order['telephone']);
        if (strlen($mobile) >= 8 && strlen($mobile) <= 15) {
            $customer['mobile_number'] = $mobile;
        }

        $client = $this->client();
        try {
            $session = $client->checkout($fields + $customer);
        } catch (HesabeException $exception) {
            // Hesabe checks the customer's details: an address at a domain that takes no mail is
            // refused with "The email must be a valid email address." (HTTP 422, code 506,
            // sandbox, November 2026). A refused request made no session, so the payment is
            // asked for again without the details, which Hesabe does not need to take it.
            if (!$customer || !preg_match('/email|mobile|name/i', $exception->getMessage())) {
                throw $exception;
            }
            $session = $client->checkout($fields);
        }

        $this->db->query("INSERT INTO `" . DB_PREFIX . Schema::TABLE . "` SET `order_id` = '" . (int)$orderId . "', `checkout_key` = '" . $this->db->escape($key) . "', `token` = '" . $this->db->escape($session['token']) . "', `method` = '" . $this->db->escape($method) . "', `payment_type` = '" . (int)$type . "', `amount` = '" . $this->db->escape($amount) . "', `currency` = '" . $this->db->escape($currency) . "', `status` = 'started', `date_added` = NOW(), `date_modified` = NOW()");

        return $client->paymentUrl($session['data']);
    }

    /**
     * The shopper is back from Hesabe. Hesabe is asked what it recorded, and the session's row
     * is returned as it is afterwards: `status` is `paid`, `failed`, `conflict` or still
     * `started`.
     *
     * The return's own `data` decides nothing. It is read only when Hesabe has no final record,
     * to tell a shopper who gave up from one whose payment is still on its way.
     *
     * @param string $key  The `key` parameter of the return address.
     * @param string $data The `data` parameter Hesabe added, or ''.
     *
     * @return array<string, string>|null Null when the key names no session.
     */
    public function handleReturn(string $key, string $data): ?array
    {
        $checkout = $this->checkout($key);
        $settlement = $checkout === null ? null : $this->settlement();
        if ($checkout === null || $settlement === null) {
            return $checkout;
        }
        $orderId = (int)$checkout['order_id'];
        // Settled: opening the return address again asks Hesabe nothing.
        if ($checkout['status'] === 'paid' && $this->isPaid($orderId)) {
            return $checkout;
        }
        $outcome = $settlement->enquire($orderId, 'customer return');

        if ($outcome === Settlement::WAITING && $data !== '') {
            $reason = $this->unpaidReason($data);
            if ($reason !== null) {
                $settlement->returnedUnpaid($orderId, $checkout['token'], $reason);
            }
        }

        return $this->checkout($key);
    }

    /**
     * Whether Hesabe has confirmed a payment for the order: one of its sessions is marked paid
     * and the order has a status.
     */
    public function isPaid(int $orderId): bool
    {
        $query = $this->db->query("SELECT c.`hesabe_checkout_id` FROM `" . DB_PREFIX . Schema::TABLE . "` c INNER JOIN `" . DB_PREFIX . "order` o ON (o.`order_id` = c.`order_id`) WHERE c.`order_id` = '" . (int)$orderId . "' AND c.`status` = 'paid' AND o.`order_status_id` > '0' LIMIT 1");

        return (bool)$query->num_rows;
    }

    /**
     * A session's row for the page the shopper lands on. A session with no final answer yet is
     * asked about again, so reloading that page is how the shopper checks.
     *
     * @return array<string, string>|null Null when the key names no session.
     */
    public function outcome(string $key): ?array
    {
        $checkout = $this->checkout($key);
        $settlement = $checkout !== null && $checkout['status'] === 'started' ? $this->settlement() : null;
        if ($settlement !== null) {
            $settlement->enquire((int)$checkout['order_id'], 'customer return');
            $checkout = $this->checkout($key);
        }

        return $checkout;
    }

    /**
     * A payment session by the key in its return address.
     *
     * @return array<string, string>|null
     */
    public function checkout(string $key): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $key)) {
            return null;
        }
        $query = $this->db->query("SELECT `order_id`, `token`, `method`, `amount`, `currency`, `status` FROM `" . DB_PREFIX . Schema::TABLE . "` WHERE `checkout_key` = '" . $this->db->escape($key) . "'");

        return $query->num_rows ? array_map('strval', $query->row) : null;
    }

    /**
     * Handles one webhook delivery.
     *
     * Only a webhook with a valid signature changes anything. Hesabe retries a delivery that
     * does not get a 200 up to three times, so the answer is 503 when the order is busy or
     * OpenCart did not complete it, and the next try should do the work.
     *
     * @param string $raw       The request body, as received.
     * @param string $signature The `x-signature` header.
     *
     * @return array{0:int,1:array<string, mixed>} The HTTP status and the JSON answer.
     */
    public function handleWebhook(string $raw, string $signature): array
    {
        $settlement = $this->settlement();
        $body = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
        if ($settlement === null || !is_array($body) || !Webhook::isSignatureValid($body, $signature, trim((string)$this->config->get(self::SETTING . 'access_code')))) {
            $this->registry->get('log')->write('Hesabe: a webhook was refused. Its signature is missing or does not match.');

            return [401, ['received' => false]];
        }
        $outcome = $settlement->fromWebhook(Webhook::fields($body));
        if ($outcome === Settlement::NOT_FOUND) {
            return [404, ['received' => false]];
        }
        $retry = $outcome === Settlement::BUSY || $outcome === Settlement::INCOMPLETE;

        return [$retry ? 503 : 200, ['received' => true, 'outcome' => $outcome]];
    }

    /**
     * Why a return reports no payment, in Hesabe's words, or null when the return reports a
     * payment or cannot be read.
     */
    private function unpaidReason(string $data): ?string
    {
        try {
            $plain = Crypt::decrypt($data, trim((string)$this->config->get(self::SETTING . 'secret_key')), trim((string)$this->config->get(self::SETTING . 'iv_key')));
        } catch (HesabeException $exception) {
            return null;
        }
        $json = json_decode((string)$plain, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($json) || !array_key_exists('status', $json) || !empty($json['status'])) {
            return null;
        }
        $parts = [Text::plain($json['message'] ?? '', 120)];
        if (isset($json['response']) && is_array($json['response'])) {
            $parts[] = Text::plain($json['response']['response'] ?? '', 200);
            $parts[] = Text::plain($json['response']['resultCode'] ?? '', 40);
        }

        return implode(' ', array_filter($parts, static function (string $part): bool {
            return $part !== '';
        }));
    }
}
