<?php
namespace Hesabe\OpenCart;

/**
 * The three calls the extension makes to Hesabe: start a payment, ask what Hesabe recorded for
 * an order, and read which payment methods the account has.
 *
 * A POST is never sent twice: Hesabe has no idempotency keys, so a second `checkout` after a
 * timeout could leave two payment sessions for one order.
 */
final class Client
{
    public const SANDBOX = 'https://sandbox.hesabe.com';
    public const PRODUCTION = 'https://api.hesabe.com';

    private const CHECKOUT_TIMEOUT = 45;
    private const ENQUIRY_TIMEOUT = 20;

    private string $merchantCode;
    private string $accessCode;
    private string $secretKey;
    private string $ivKey;
    private string $baseUrl;

    /** @var callable(string, string, array<int, string>, ?string, int): array{0:int,1:string} */
    private $transport;

    /**
     * The keys are marked sensitive so that PHP 8.2 and later leave them out of a stack trace.
     * On its own line the attribute is a comment to PHP 7.4.
     *
     * @param callable|null $transport Sends one HTTP request and returns `[status, body]`. The
     *                                 default uses cURL; the tests pass their own.
     */
    public function __construct(
        string $merchantCode,
        #[\SensitiveParameter]
        string $accessCode,
        #[\SensitiveParameter]
        string $secretKey,
        #[\SensitiveParameter]
        string $ivKey,
        bool $sandbox,
        ?callable $transport = null
    ) {
        $this->merchantCode = trim($merchantCode);
        $this->accessCode = trim($accessCode);
        $this->secretKey = trim($secretKey);
        $this->ivKey = trim($ivKey);
        $this->baseUrl = $sandbox ? self::SANDBOX : self::PRODUCTION;
        $this->transport = $transport ?? [self::class, 'curl'];

        if ($this->merchantCode === '' || $this->accessCode === '') {
            throw new HesabeException('The Merchant Code and the Access Code are required.');
        }
    }

    /** The page the shopper is sent to for a session `checkout()` returned. */
    public function paymentUrl(string $data): string
    {
        return $this->baseUrl . '/payment?data=' . rawurlencode($data);
    }

    /**
     * Starts a payment session.
     *
     * @param array<string, scalar> $fields Checkout fields, without `merchantCode`.
     *
     * @return array{data:string,token:string} `data` opens the payment page. `token` names the
     *                                         payment in the webhook and the Transaction Enquiry.
     */
    public function checkout(array $fields): array
    {
        $json = json_encode(['merchantCode' => $this->merchantCode] + $fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new HesabeException('The checkout request could not be written as JSON.');
        }
        $body = 'data=' . Crypt::encrypt($json, $this->secretKey, $this->ivKey);

        [$status, $answer] = ($this->transport)(
            'POST',
            $this->baseUrl . '/checkout',
            ['accessCode: ' . $this->accessCode, 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
            $body,
            self::CHECKOUT_TIMEOUT
        );

        $json = $this->read($answer);
        if ($status < 200 || $status >= 300 || $json === null || empty($json['status'])) {
            throw $this->refused($status, $json);
        }
        $data = isset($json['response']['data']) && is_string($json['response']['data']) ? $json['response']['data'] : '';
        $token = isset($json['token']) && is_scalar($json['token']) ? (string)$json['token'] : '';
        if ($data === '' || $token === '') {
            throw new HesabeException('Hesabe answered the checkout without a payment session.');
        }

        return ['data' => $data, 'token' => $token];
    }

    /**
     * Every payment attempt Hesabe holds for an order reference: the Transaction Enquiry.
     *
     * Hesabe finds attempts by reference alone. On an account that several shops share, like
     * the public sandbox, the list also holds other shops' payments for the same order number,
     * so the caller keeps the ones whose `token` it started.
     *
     * @return array<int, array<string, string>> Newest first. Empty when Hesabe has none.
     */
    public function attempts(string $reference): array
    {
        [$status, $answer] = ($this->transport)(
            'GET',
            $this->baseUrl . '/api/transaction/' . rawurlencode($reference) . '?isOrderReference=1',
            ['accessCode: ' . $this->accessCode, 'Accept: application/json'],
            null,
            self::ENQUIRY_TIMEOUT
        );
        if ($status === 404) {
            return [];
        }
        $json = $this->read($answer);
        if ($status !== 200 || $json === null) {
            throw $this->refused($status, $json);
        }
        if (array_key_exists('status', $json) && $json['status'] === false) {
            $message = isset($json['message']) && is_string($json['message']) ? $json['message'] : '';
            if (stripos($message, 'not found') !== false) {
                return [];
            }
            throw $this->refused($status, $json);
        }

        $records = isset($json['results']['data']) && is_array($json['results']['data']) ? $json['results']['data'] : [];
        if (!$records && isset($json['data']) && is_array($json['data'])) {
            $records = [$json['data']];
        }
        $attempts = [];
        foreach ($records as $record) {
            if (is_array($record) && isset($record['reference_number']) && (string)$record['reference_number'] === $reference) {
                $attempt = [];
                // A record also holds the customer's name, email and phone, which go no further.
                foreach (['reference_number', 'token', 'status', 'amount', 'PaymentID', 'datetime'] as $name) {
                    $attempt[$name] = Text::plain($record[$name] ?? '');
                }
                $attempts[] = $attempt;
            }
        }

        return $attempts;
    }

    /**
     * The payment type ids Hesabe lists for the account, read the way Hesabe's own payment page
     * reads them: a session is created and its details are asked for. The session is never
     * opened, so nothing is charged and no transaction is recorded.
     *
     * @param string $returnUrl Any address of the shop; a session needs one.
     *
     * @return array<int, int>
     */
    public function accountPaymentTypes(string $returnUrl): array
    {
        $session = $this->checkout([
            'amount' => '1.000',
            'currency' => 'KWD',
            'paymentType' => 0,
            'orderReferenceNumber' => 'opencart-check-' . time(),
            'responseUrl' => $returnUrl,
            'failureUrl' => $returnUrl,
            'version' => '2.0',
        ]);

        [$status, $answer] = ($this->transport)(
            'GET',
            $this->baseUrl . '/api/checkout-details?data=' . rawurlencode($session['data']),
            ['Accept: application/json'],
            null,
            self::ENQUIRY_TIMEOUT
        );
        $json = $this->read($answer);
        $listed = $json['response']['paymentMethods'] ?? null;
        if ($status !== 200 || !is_array($listed)) {
            throw $this->refused($status, $json);
        }

        $types = [];
        foreach ($listed as $type) {
            if (is_int($type) || (is_string($type) && ctype_digit($type))) {
                $types[] = (int)$type;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Hesabe answers in JSON, or in hex that decrypts to JSON.
     *
     * @return array<string, mixed>|null
     */
    private function read(string $answer): ?array
    {
        $answer = trim($answer);
        if ($answer !== '' && ctype_xdigit($answer)) {
            $answer = (string)Crypt::decrypt($answer, $this->secretKey, $this->ivKey);
        }
        $json = json_decode($answer, true, 512, JSON_BIGINT_AS_STRING);

        return is_array($json) ? $json : null;
    }

    /**
     * The exception for a call Hesabe did not accept, with Hesabe's own code when it gave one.
     *
     * @param array<string, mixed>|null $json
     */
    private function refused(int $status, ?array $json): HesabeException
    {
        $code = $json['code'] ?? null;

        return new HesabeException($this->refusal($status, $json), is_int($code) || (is_string($code) && ctype_digit($code)) ? (int)$code : 0);
    }

    /**
     * Why a call failed, in words for the merchant. Hesabe's own message is kept when there is
     * one, for example "The email must be a valid email address." (HTTP 422, code 506).
     *
     * @param array<string, mixed>|null $json
     */
    private function refusal(int $status, ?array $json): string
    {
        if ($status === 0) {
            return 'Hesabe could not be reached.';
        }
        $message = $json !== null && isset($json['message']) && is_string($json['message']) ? Text::plain($json['message'], 200) : '';
        $code = $json !== null && isset($json['code']) && is_scalar($json['code']) ? Text::plain($json['code'], 10) : '';
        if ($message === '') {
            return $status === 401 || $status === 403 || $json === null
                ? sprintf('Hesabe did not accept the request (HTTP %d). Check the keys and the environment.', $status)
                : sprintf('Hesabe answered HTTP %d.', $status);
        }

        return $code === '' ? sprintf('Hesabe: %s', $message) : sprintf('Hesabe: %s (code %s)', $message, $code);
    }

    /**
     * @param array<int, string> $headers
     *
     * @return array{0:int,1:string} Status 0 when no answer arrived.
     */
    private static function curl(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            return [0, ''];
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string)$body);
        }
        $answer = curl_exec($curl);
        $status = $answer === false ? 0 : (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        // No curl_close(): it has done nothing since PHP 8.0 and is deprecated in PHP 8.5.
        return [$status, $answer === false ? '' : (string)$answer];
    }
}
