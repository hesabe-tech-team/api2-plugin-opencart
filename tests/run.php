<?php
/**
 * Tests for the shared core, with no test framework: `php tests/run.php`.
 * Exits 1 when a check fails. Nothing here calls Hesabe.
 */
declare(strict_types=1);

use Hesabe\OpenCart\Client;
use Hesabe\OpenCart\Crypt;
use Hesabe\OpenCart\Gateway;
use Hesabe\OpenCart\HesabeException;
use Hesabe\OpenCart\Methods;
use Hesabe\OpenCart\Settings;
use Hesabe\OpenCart\Settlement;
use Hesabe\OpenCart\Store;
use Hesabe\OpenCart\Text;
use Hesabe\OpenCart\Webhook;

require __DIR__ . '/../core/autoload.php';

const SECRET = '0123456789abcdef0123456789abcdef';
const IV = 'abcdef0123456789';
const ACCESS = 'ACCESSCODE-0000';

$failures = 0;
$checks = 0;

function check(string $what, bool $passed): void
{
    global $failures, $checks;
    $checks++;
    if (!$passed) {
        $failures++;
        echo "FAIL  $what\n";
    }
}

function same(string $what, $expected, $actual): void
{
    check($what . ($expected === $actual ? '' : ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)), $expected === $actual);
}

function throws(string $what, callable $work, string $contains = ''): void
{
    try {
        $work();
        check("$what: nothing was thrown", false);
    } catch (HesabeException $exception) {
        check("$what: message was \"{$exception->getMessage()}\"", $contains === '' || strpos($exception->getMessage(), $contains) !== false);
    }
}

/** A shop held in memory. */
final class FakeStore implements Store
{
    /** @var array<int, array{status_id:int,total:string,currency:string}> */
    public array $orders = [];

    /** @var array<int, array<string, array{amount:string,currency:string,status:string}>> */
    public array $checkouts = [];

    /** @var array<int, string> */
    public array $completed = [];

    /** @var array<int, string> */
    public array $notes = [];

    /** @var array<int, string> */
    public array $logs = [];

    public bool $busy = false;
    public int $held = 0;

    /** When set, completeOrder() fails with it, the way OpenCart does when its mail server refuses the order's email. */
    public ?string $refuses = null;

    public function lock(int $orderId, int $seconds): bool
    {
        if ($this->busy) {
            return false;
        }
        $this->held++;

        return true;
    }

    public function unlock(int $orderId): void
    {
        $this->held--;
    }

    public function order(int $orderId): ?array
    {
        return $this->orders[$orderId] ?? null;
    }

    public function checkouts(int $orderId): array
    {
        return $this->checkouts[$orderId] ?? [];
    }

    public function markCheckout(string $token, string $status, string $paymentId): void
    {
        foreach ($this->checkouts as $orderId => $checkouts) {
            if (isset($checkouts[$token])) {
                $this->checkouts[$orderId][$token]['status'] = $status;
            }
        }
    }

    public function completeOrder(int $orderId, string $comment): void
    {
        if ($this->refuses !== null) {
            throw new RuntimeException($this->refuses);
        }
        $this->orders[$orderId]['status_id'] = 2;
        $this->completed[] = $comment;
    }

    public function note(int $orderId, string $comment): void
    {
        $this->notes[] = $comment;
    }

    public function log(string $message): void
    {
        $this->logs[] = $message;
    }
}

/**
 * A client whose transport answers from a queue and records what it was sent.
 *
 * @param array<int, array{0:int,1:string}> $answers
 * @param array<int, array<string, mixed>>  $sent
 */
function client(array $answers, array &$sent = []): Client
{
    return new Client('000000', ACCESS, SECRET, IV, true, static function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$answers, &$sent): array {
        $sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

        return array_shift($answers) ?? [0, ''];
    });
}

/** @param array<int, array<string, string>> $records */
function enquiryAnswer(array $records): array
{
    return [200, (string)json_encode(['status' => true, 'results' => ['data' => $records]])];
}

function attempt(string $token, string $status, string $amount, string $datetime = '2026-12-20 12:00:00', string $reference = '41'): array
{
    return ['reference_number' => $reference, 'token' => $token, 'status' => $status, 'amount' => $amount, 'PaymentID' => 'P-' . $token, 'datetime' => $datetime, 'email' => 'someone@example.com'];
}

function shop(string $total = '1.000', string $currency = 'KWD', string $started = '1.000'): FakeStore
{
    $store = new FakeStore();
    $store->orders[41] = ['status_id' => 0, 'total' => $total, 'currency' => $currency];
    $store->checkouts[41] = ['T1' => ['amount' => $started, 'currency' => $currency, 'status' => 'started']];

    return $store;
}

// --- Crypt: vectors made with a separate Node implementation that is proven on the sandbox ---

$plain = '{"merchantCode":"000000","amount":"1.000","note":"دينار"}';
$hex = '8bb6aad322c978300da5a1499f1a3cb627fc3bb5bc46fe96495721973bd38620ad189703fa37b6600505acb20d3fe08941eb03cd5257c19aa042b7c2220f04f2';
same('encrypt matches the reference', $hex, Crypt::encrypt($plain, SECRET, IV));
same('decrypt matches the reference', $plain, Crypt::decrypt($hex, SECRET, IV));
same('decrypt reads a zero-padded answer', '{"status":true}', Crypt::decrypt('e05c82b35743fc532060acc60927e1f031d8e6468c888e965bc06a9543858e2f', SECRET, IV));
same('decrypt refuses text that is not hex', null, Crypt::decrypt('not hex', SECRET, IV));
same('decrypt refuses half a block', null, Crypt::decrypt('abcd', SECRET, IV));
same('encrypt pads a full block when the text fills one', 128, strlen(Crypt::encrypt(str_repeat('a', 32), SECRET, IV)));
throws('a short Secret Key is refused', static function (): void { Crypt::encrypt('x', 'short', IV); }, '32 characters');
throws('a short IV Key is refused', static function () use ($hex): void { Crypt::decrypt($hex, SECRET, 'short'); }, '16 characters');

// --- Text ---

same('amount gets three decimals', '1.500', Text::amount('1.5'));
same('amount drops separators', '1234.500', Text::amount('1,234.5'));
same('amount refuses text', null, Text::amount('abc'));
same('plain strips tags and control characters', 'ab c', Text::plain("<b>a</b>b\x00\nc"));
same('plain refuses arrays', '', Text::plain(['a']));
same('amount formats a float without the locale', '1.250', Text::amount(1.25));
same('amount formats an integer', '2.000', Text::amount(2));
same('amount refuses a boolean', null, Text::amount(true));
$arabic = Text::plain(str_repeat('ع', 40), 30);
same('plain cuts by character, not by byte', 60, strlen($arabic));
same('and leaves text that JSON takes', 1, preg_match('//u', $arabic));
same('a cut on an odd byte still gives whole letters', str_repeat('ع', 3) . 'a', Text::plain(str_repeat('ع', 3) . 'a' . str_repeat('ع', 9), 4));
same('plain keeps the ASCII of text that is not UTF-8', 'a(b', Text::plain("a\xC3\x28b\xFF"));

// --- Webhook signature ---

$webhook = json_decode('{"reference_number":"41","token":"84221717000000000000000000001","status":"SUCCESSFUL","amount":1.5,"paid":true,"blocks":[{"a":1}]}', true);
$signature = '81b077857224522b3aa3387c3dfdebdec24036366f87e73cb18cc60c47e1f385';
check('a signed webhook is accepted', Webhook::isSignatureValid($webhook, $signature, ACCESS));
check('the signature may be upper case', Webhook::isSignatureValid($webhook, strtoupper($signature), ACCESS));
check('a changed value is refused', !Webhook::isSignatureValid(['amount' => 2.5] + $webhook, $signature, ACCESS));
check('another access code is refused', !Webhook::isSignatureValid($webhook, $signature, 'OTHER'));
check('a missing signature is refused', !Webhook::isSignatureValid($webhook, '', ACCESS));
check('a nested value is refused', !Webhook::isSignatureValid($webhook + ['extra' => ['x']], $signature, ACCESS));
same('webhook fields are text', ['reference_number' => '41', 'token' => '84221717000000000000000000001', 'status' => 'SUCCESSFUL', 'amount' => '1.5'], Webhook::fields($webhook));

// --- Methods ---

same('the methods, in order', ['knet', 'card', 'amex', 'applepay', 'applepay_knet', 'googlepay', 'samsungpay', 'deema'], Methods::keys());
same('KNET is type 1', 1, Methods::paymentType('knet', [1, 2]));
same('cards use CyberSource when the account has no MPGS', 5, Methods::paymentType('card', [1, 5, 7]));
same('cards use MPGS before the account was read', 2, Methods::paymentType('card', []));
same('Apple Pay opens type 13 on an account that has it', 13, Methods::paymentType('applepay', [1, 9, 10, 11, 13, 14]));
same('Apple Pay opens type 13 before the account was read', 13, Methods::paymentType('applepay', []));
same('Apple Pay uses another of its types on an account without 13', 9, Methods::paymentType('applepay', [1, 9, 11, 14]));
same('Apple Pay (KNET) opens type 11 on an account that has it', 11, Methods::paymentType('applepay_knet', [1, 9, 11, 12, 13]));
same('Apple Pay (KNET) uses KNET credit on an account without 11', 12, Methods::paymentType('applepay_knet', [1, 12, 13]));
check('Apple Pay is not offered on an account with KNET Apple Pay alone', !Methods::isAvailable('applepay', [1, 11]) && Methods::isAvailable('applepay_knet', [1, 11]));
check('Apple Pay (KNET) is not offered on an account with card Apple Pay alone', Methods::isAvailable('applepay', [1, 9]) && !Methods::isAvailable('applepay_knet', [1, 9]));
check('an account with both gets both entries', Methods::isAvailable('applepay', [10, 11]) && Methods::isAvailable('applepay_knet', [10, 11]));
same('Deema is type 18', 18, Methods::paymentType('deema', [1, 18]));
check('Deema is offered on an account that has it', Methods::isAvailable('deema', [1, 18]) && !Methods::isAvailable('deema', [1, 2]));
same('the Hesabe page is type 0', 0, Methods::paymentType(Methods::ALL, [1, 2]));
check('a method the account lacks is not offered', !Methods::isAvailable('amex', [1, 2]));
check('a ticked method is offered before the account was read', Methods::isAvailable('amex', []));
check('the Hesabe page is always offered', Methods::isAvailable(Methods::ALL, [1]));
check('an unknown method is not offered', !Methods::isAvailable('cash', []) && !Methods::isKnown('cash'));
check('Deema takes an order of 10.000 KWD', Methods::takes('deema', 10.0) && Methods::takes('deema', 5000.0));
check('Deema does not take an order of 9.999 KWD', !Methods::takes('deema', 9.999) && !Methods::takes('deema', 0.2));
check('an amount counts to three decimals', Methods::takes('deema', 9.9996) && !Methods::takes('deema', 9.9994));
check('a method without a minimum takes any order', Methods::takes('knet', 0.2) && Methods::takes(Methods::ALL, 0.2));

// --- Gateway: what the checkout lists for an order ---

/** OpenCart's registry, as far as the checkout's list reads it. */
final class FakeRegistry
{
    /** @var array<string, object> */
    private $things;

    /**
     * @param array<string, mixed>  $settings   The shop's settings, by key.
     * @param array<string, float>  $currencies The shop's currencies and their rates.
     */
    public function __construct(array $settings, array $currencies)
    {
        $this->things = [
            'config' => new class($settings) {
                /** @var array<string, mixed> */
                private $settings;

                public function __construct(array $settings)
                {
                    $this->settings = $settings;
                }

                public function get(string $key)
                {
                    return $this->settings[$key] ?? null;
                }
            },
            // The two methods of OpenCart's currency library the list uses, as OpenCart writes them.
            'currency' => new class($currencies) {
                /** @var array<string, float> */
                private $currencies;

                public function __construct(array $currencies)
                {
                    $this->currencies = $currencies;
                }

                public function has(string $currency): bool
                {
                    return isset($this->currencies[$currency]);
                }

                public function convert(float $value, string $from, string $to): float
                {
                    return $value * (($this->currencies[$to] ?? 1) / ($this->currencies[$from] ?? 1));
                }
            },
        ];
    }

    public function get(string $key)
    {
        return $this->things[$key] ?? null;
    }
}

/**
 * @param array<string, mixed> $changes    Settings that differ from a shop with every method ticked.
 * @param array<string, float> $currencies The shop's currencies and their rates.
 */
function checkout(array $changes = [], array $currencies = ['KWD' => 1.0, 'USD' => 3.25]): Gateway
{
    return new Gateway(new FakeRegistry($changes + [
        'config_currency' => 'KWD',
        'payment_hesabe_status' => 1, 'payment_hesabe_merchant_code' => '000000', 'payment_hesabe_access_code' => ACCESS,
        'payment_hesabe_secret_key' => SECRET, 'payment_hesabe_iv_key' => IV, 'payment_hesabe_display' => 'methods',
        'payment_hesabe_methods' => ['knet', 'card', 'deema'], 'payment_hesabe_account_types' => [1, 2, 18],
    ], $currencies));
}

same('an order of 10.000 KWD lists Deema', ['knet', 'card', 'deema'], checkout()->listedMethods(10.0));
same('an order of 9.999 KWD does not list Deema', ['knet', 'card'], checkout()->listedMethods(9.999));
same('without a total every ticked method is listed', ['knet', 'card', 'deema'], checkout()->listedMethods());
same('a shop with Deema alone lists nothing for a small order', [], checkout(['payment_hesabe_methods' => ['deema']])->listedMethods(1.5));
same('a shop with Deema alone lists it from the minimum', ['deema'], checkout(['payment_hesabe_methods' => ['deema']])->listedMethods(12.5));
same('the one entry is listed for any order', [Methods::ALL], checkout(['payment_hesabe_display' => 'page'])->listedMethods(1.5));
same('an account without Deema never lists it', ['knet', 'card'], checkout(['payment_hesabe_account_types' => [1, 2]])->listedMethods(50.0));
same('a shop that is switched off lists nothing', [], checkout(['payment_hesabe_status' => 0])->listedMethods(50.0));
// A shop that keeps its prices in USD: 1 USD is 0.307 KWD at the shop's rate.
$dollars = ['USD' => 1.0, 'KWD' => 0.307];
same('32.000 USD is under the minimum at the shop\'s rate', ['knet', 'card'], checkout(['config_currency' => 'USD'], $dollars)->listedMethods(32.0));
same('33.000 USD is over the minimum at the shop\'s rate', ['knet', 'card', 'deema'], checkout(['config_currency' => 'USD'], $dollars)->listedMethods(33.0));
same('a shop without KWD lists Deema and leaves the amount to Hesabe', ['knet', 'card', 'deema'], checkout(['config_currency' => 'USD'], ['USD' => 1.0])->listedMethods(1.5));

// --- Settings ---

$posted = [
    'payment_hesabe_status' => '1', 'payment_hesabe_environment' => 'production', 'payment_hesabe_merchant_code' => ' 000000 ',
    'payment_hesabe_access_code' => ACCESS, 'payment_hesabe_secret_key' => SECRET, 'payment_hesabe_iv_key' => IV,
    'payment_hesabe_order_status_id' => '2', 'payment_hesabe_display' => 'methods', 'payment_hesabe_methods' => ['card', 'knet', 'cash'],
    'payment_hesabe_geo_zone_id' => '0', 'payment_hesabe_sort_order' => '3',
];
[$settings, $errors] = Settings::fromPost($posted, ['merchant_code' => '000000', 'environment' => 'production', 'account_types' => ['1', '2']]);
same('a complete form has no errors', [], $errors);
same('the form becomes settings', ['status' => 1, 'environment' => 'production', 'merchant_code' => '000000', 'methods' => ['knet', 'card'], 'sort_order' => 3], array_intersect_key($settings, array_flip(['status', 'environment', 'merchant_code', 'methods', 'sort_order'])));
same('the account\'s methods stay while the account stays', [1, 2], $settings['account_types']);
same('the account\'s methods are forgotten when the environment changes', [], Settings::fromPost(['payment_hesabe_environment' => 'sandbox'] + $posted, ['merchant_code' => '000000', 'environment' => 'production', 'account_types' => [1]])[0]['account_types']);
same('a form that is switched on needs everything', ['merchant_code', 'access_code', 'secret_key', 'iv_key', 'methods', 'order_status'], array_keys(Settings::fromPost(['payment_hesabe_status' => '1'], [])[1]));
same('a form that is switched off may be empty', [], Settings::fromPost(['payment_hesabe_status' => '0'], [])[1]);
same('a key of the wrong length is refused even when switched off', ['secret_key' => 'error_secret_key'], Settings::fromPost(['payment_hesabe_status' => '0', 'payment_hesabe_secret_key' => 'short'], [])[1]);
same('the settings are stored under their prefix', ['payment_hesabe_status' => 1], Settings::prefixed(['status' => 1]));

// --- Client ---

$sent = [];
$answer = Crypt::encrypt('{"status":true,"code":200,"message":"Authentication success!","response":{"data":"SESSIONDATA"},"token":84221717000000000000000000001}', SECRET, IV);
$session = client([[200, $answer]], $sent)->checkout(['amount' => '1.000', 'paymentType' => 1]);
same('checkout returns the session', ['data' => 'SESSIONDATA', 'token' => '84221717000000000000000000001'], $session);
same('checkout posts to the sandbox', 'POST https://sandbox.hesabe.com/checkout', $sent[0]['method'] . ' ' . $sent[0]['url']);
check('checkout sends the access code as a header', in_array('accessCode: ' . ACCESS, $sent[0]['headers'], true));
same('checkout sends the fields encrypted, merchant code first', '{"merchantCode":"000000","amount":"1.000","paymentType":1}', Crypt::decrypt(substr((string)$sent[0]['body'], 5), SECRET, IV));
check('the keys are not in the request body', strpos((string)$sent[0]['body'], SECRET) === false && strpos((string)$sent[0]['body'], ACCESS) === false);

throws('a refusal keeps Hesabe\'s reason', static function (): void { client([[422, Crypt::encrypt('{"status":false,"code":506,"message":"The email must be a valid email address."}', SECRET, IV)]])->checkout([]); }, 'The email must be a valid email address. (code 506)');
try {
    client([[200, Crypt::encrypt('{"status":false,"code":527,"message":"Amount is not valid for the selected payment type. It must be within the allowed range."}', SECRET, IV)]])->checkout(['paymentType' => 18]);
    check('an amount out of range is refused', false);
} catch (HesabeException $exception) {
    same('a refusal keeps Hesabe\'s code', HesabeException::AMOUNT_OUT_OF_RANGE, $exception->getCode());
    check('and its words', strpos($exception->getMessage(), 'within the allowed range. (code 527)') !== false);
}
try {
    client([[0, '']])->checkout([]);
} catch (HesabeException $exception) {
    same('a failure without a code has code 0', 0, $exception->getCode());
}
throws('an answer that cannot be read names the keys', static function (): void { client([[200, 'ffff']])->checkout([]); }, 'Check the keys');
throws('no answer says so', static function (): void { client([[0, '']])->checkout([]); }, 'could not be reached');
throws('a session without a token is refused', static function (): void { client([[200, Crypt::encrypt('{"status":true,"response":{"data":"D"}}', SECRET, IV)]])->checkout([]); }, 'without a payment session');
$sent = [];
client([[200, $answer]], $sent)->checkout(['name' => Text::plain(str_repeat('ع', 40), 30)]);
check('an Arabic name reaches Hesabe whole', strpos((string)Crypt::decrypt(substr((string)$sent[0]['body'], 5), SECRET, IV), str_repeat('ع', 30) . '"') !== false);
$sent = [];
throws('text that JSON refuses stops the checkout', static function () use ($answer, &$sent): void { client([[200, $answer]], $sent)->checkout(['name' => "\xC3\x28"]); }, 'could not be written');
same('before anything is sent', 0, count($sent));
throws('the merchant code is required', static function (): void { new Client('', ACCESS, SECRET, IV, true); }, 'required');

$sent = [];
same('an enquiry that finds nothing is empty (404)', [], client([[404, '']], $sent)->attempts('41'));
same('the enquiry asks by order reference', 'GET https://sandbox.hesabe.com/api/transaction/41?isOrderReference=1', $sent[0]['method'] . ' ' . $sent[0]['url']);
same('an enquiry that finds nothing is empty (message)', [], client([[200, '{"status":false,"message":"Transaction not found"}']])->attempts('41'));
$attempts = client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000'), attempt('T9', 'FAILED', '1.000', '2026-12-20 11:00:00', '410')])])->attempts('41');
same('the enquiry keeps the records of the reference', 1, count($attempts));
same('the enquiry keeps only the fields it acts on', ['reference_number', 'token', 'status', 'amount', 'PaymentID', 'datetime'], array_keys($attempts[0]));
throws('an enquiry Hesabe refuses is an error', static function (): void { client([[200, '{"status":false,"message":"Invalid token"}']])->attempts('41'); }, 'Invalid token');

$sent = [];
$types = client([[200, $answer], [200, '{"status":true,"response":{"paymentMethods":[1,2,"5",7,7,"x"]}}']], $sent)->accountPaymentTypes('https://example.com/');
same('the account\'s payment types are read', [1, 2, 5, 7], $types);
same('the details are asked for the new session', 'https://sandbox.hesabe.com/api/checkout-details?data=SESSIONDATA', $sent[1]['url']);

// --- Settlement ---

$store = shop();
same('a confirmed payment pays the order', Settlement::PAID, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000')])])))->enquire(41, 'customer return'));
same('the order was completed once', 1, count($store->completed));
check('the order\'s history names the payment', strpos($store->completed[0], 'customer return, token T1, payment ID P-T1') !== false);
same('the session is marked paid', 'paid', $store->checkouts[41]['T1']['status']);
same('the lock was released', 0, $store->held);
same('a second confirmation changes nothing', Settlement::ALREADY_PAID, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000')])])))->enquire(41, 'customer return'));
same('the order is still completed once', 1, count($store->completed));

$store = shop();
same('another shop\'s payment for the same order number is not ours', Settlement::WAITING, (new Settlement($store, client([enquiryAnswer([attempt('OTHER', 'SUCCESSFUL', '1.000')])])))->enquire(41, 'customer return'));
same('nothing was completed', 0, count($store->completed));

$store = shop();
same('a payment of another amount is a conflict', Settlement::CONFLICT, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '0.500')])])))->enquire(41, 'customer return'));
same('the conflict left a note and a log line', [1, 1, 0], [count($store->notes), count($store->logs), count($store->completed)]);

$store = shop('2.000', 'KWD', '1.000');
same('a session started for another total is a conflict', Settlement::CONFLICT, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000')])])))->enquire(41, 'customer return'));

$store = shop('3.250', 'USD', '3.250');
same('another currency is confirmed by its own session', Settlement::PAID, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.011')])])))->enquire(41, 'customer return'));
check('the note names the dinars charged', strpos($store->completed[0], '1.011 KWD charged for 3.250 USD') !== false);

$store = shop();
$store->orders[41]['status_id'] = 7;
same('an order that is no longer awaiting payment is not changed', Settlement::CONFLICT, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000')])])))->enquire(41, 'customer return'));
same('its session is kept for a person to look at', 'conflict', $store->checkouts[41]['T1']['status']);
same('Hesabe saying it again adds no second note', Settlement::CONFLICT, (new Settlement($store, client([])))->fromWebhook(['reference_number' => '41', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000', 'PaymentID' => 'P1']));
same('the order has one note', 1, count($store->notes));

$store = shop();
$store->checkouts[41]['T2'] = ['amount' => '1.000', 'currency' => 'KWD', 'status' => 'started'];
same('a failed attempt is recorded', Settlement::FAILED, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'FAILED', '1.000')])])))->enquire(41, 'customer return'));
same('the order has a note and is not completed', [1, 0], [count($store->notes), count($store->completed)]);
same('the same failure again changes nothing', Settlement::ALREADY_FAILED, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'FAILED', '1.000')])])))->enquire(41, 'customer return'));
same('a later paid attempt wins over a newer failed one', Settlement::PAID, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'FAILED', '1.000', '2026-12-20 13:00:00'), attempt('T2', 'SUCCESSFUL', '1.000', '2026-12-20 12:30:00')])])))->enquire(41, 'customer return'));
same('a second payment for a paid order is a conflict', Settlement::CONFLICT, (new Settlement($store, client([])))->fromWebhook(['reference_number' => '41', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000', 'PaymentID' => 'P2']));
same('the order was completed once', 1, count($store->completed));

$store = shop();
$settlement = new Settlement($store, client([]));
same('a webhook for a session the order did not start is ignored', Settlement::IGNORED, $settlement->fromWebhook(['reference_number' => '41', 'token' => 'OTHER', 'status' => 'SUCCESSFUL', 'amount' => '1.000']));
same('a webhook without an order number finds nothing', Settlement::NOT_FOUND, $settlement->fromWebhook(['reference_number' => 'abc', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000']));
same('a webhook for an order that does not exist finds nothing', Settlement::NOT_FOUND, $settlement->fromWebhook(['reference_number' => '99', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000']));
same('a signed webhook pays the order', Settlement::PAID, $settlement->fromWebhook(['reference_number' => '41', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000', 'PaymentID' => 'P1']));
same('a status that is not final changes nothing', Settlement::WAITING, (new Settlement(shop(), client([])))->fromWebhook(['reference_number' => '41', 'token' => 'T1', 'status' => 'INITIATED', 'amount' => '1.000']));

$store = shop();
$settlement = new Settlement($store, client([]));
same('a shopper who returns without paying fails the session', Settlement::FAILED, $settlement->returnedUnpaid(41, 'T1', 'Transaction cancelled'));
check('the note keeps Hesabe\'s reason', strpos($store->notes[0], 'Transaction cancelled') !== false);
same('returning again changes nothing', Settlement::ALREADY_FAILED, $settlement->returnedUnpaid(41, 'T1', ''));
same('a return for a session the order did not start is ignored', Settlement::IGNORED, $settlement->returnedUnpaid(41, 'OTHER', ''));
same('a payment Hesabe confirms later still pays the order', Settlement::PAID, $settlement->fromWebhook(['reference_number' => '41', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000', 'PaymentID' => 'P1']));
same('a paid session is not failed by a late return', Settlement::ALREADY_PAID, $settlement->returnedUnpaid(41, 'T1', ''));

// OpenCart did not complete the order: nothing is lost, and the next report completes it.
$store = shop();
$store->refuses = 'Error: MAIL FROM not accepted from server!';
$paid = enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000')]);
same('an order OpenCart does not complete is not called paid', Settlement::INCOMPLETE, (new Settlement($store, client([$paid])))->enquire(41, 'customer return'));
same('its session is open again', 'started', $store->checkouts[41]['T1']['status']);
same('the order is still unpaid', 0, $store->orders[41]['status_id']);
check('the log says why', count($store->logs) === 1 && strpos($store->logs[0], 'MAIL FROM not accepted') !== false);
same('a webhook meets the same', Settlement::INCOMPLETE, (new Settlement($store, client([])))->fromWebhook(['reference_number' => '41', 'token' => 'T1', 'status' => 'SUCCESSFUL', 'amount' => '1.000']));
$store->refuses = null;
same('the next report completes the order', Settlement::PAID, (new Settlement($store, client([$paid])))->enquire(41, 'customer return'));
same('once', 1, count($store->completed));

$store = shop();
$store->checkouts[41]['T1']['status'] = 'paid';
same('a session marked paid whose order is still unpaid is completed', Settlement::PAID, (new Settlement($store, client([$paid])))->enquire(41, 'customer return'));
same('and the order has its status', 2, $store->orders[41]['status_id']);

// Two sessions of one order, both paid, and no webhook reached the shop.
$store = shop();
$store->checkouts[41]['T2'] = ['amount' => '1.000', 'currency' => 'KWD', 'status' => 'started'];
$both = enquiryAnswer([attempt('T2', 'SUCCESSFUL', '1.000', '2026-12-20 12:05:00'), attempt('T1', 'SUCCESSFUL', '1.000', '2026-12-20 12:00:00')]);
same('two confirmed payments pay the order', Settlement::PAID, (new Settlement($store, client([$both])))->enquire(41, 'customer return'));
same('with the older one', 1, count($store->completed));
check('the older payment is the order\'s', strpos($store->completed[0], 'token T1') !== false);
check('the other is left as a note for a person', count($store->notes) === 1 && strpos($store->notes[0], 'second payment') !== false && strpos($store->notes[0], 'token T2') !== false);
same('asking again adds nothing', Settlement::ALREADY_PAID, (new Settlement($store, client([$both])))->enquire(41, 'customer return'));
same('no second note', 1, count($store->notes));

$store = shop();
$store->checkouts[41]['T2'] = ['amount' => '1.000', 'currency' => 'KWD', 'status' => 'started'];
(new Settlement($store, client([])))->fromWebhook(['reference_number' => '41', 'token' => 'T2', 'status' => 'SUCCESSFUL', 'amount' => '1.000']);
same('a payment found after the order was paid by another session is noted', Settlement::ALREADY_PAID, (new Settlement($store, client([$both])))->enquire(41, 'customer return'));
check('as a second payment', count($store->notes) === 1 && strpos($store->notes[0], 'token T1') !== false && count($store->completed) === 1);

$store = shop();
$store->busy = true;
same('a busy order is left alone', Settlement::BUSY, (new Settlement($store, client([enquiryAnswer([attempt('T1', 'SUCCESSFUL', '1.000')])])))->enquire(41, 'customer return'));

$store = shop();
same('an enquiry that cannot reach Hesabe changes nothing', Settlement::UNREACHABLE, (new Settlement($store, client([[0, '']])))->enquire(41, 'customer return'));
same('and is logged', 1, count($store->logs));

// --- Language files: the two packages say the same, and Arabic has every string ---

/** @return array<string, string> */
function strings(string $file): array
{
    $_ = [];
    require __DIR__ . '/../' . $file;

    return $_;
}

$three = 'opencart-3/src/upload/';
$four = 'opencart-4/src/';
same('the settings page reads the same on both versions', strings($four . 'admin/language/en-gb/payment/hesabe.php'), strings($three . 'admin/language/en-gb/extension/payment/hesabe.php'));
foreach ([$three . 'catalog/language/%s/extension/payment/hesabe.php', $four . 'catalog/language/%s/payment/hesabe.php'] as $pattern) {
    $english = strings(sprintf($pattern, 'en-gb'));
    $arabic = strings(sprintf($pattern, 'ar'));
    same("Arabic has every string of $pattern", array_keys($english), array_keys($arabic));
    foreach ($english as $key => $text) {
        same("the placeholders of $key match in $pattern", substr_count($text, '%'), substr_count($arabic[$key] ?? '', '%'));
    }
}
foreach (Methods::keys() as $key) {
    check("the checkout has a name for $key on both versions", isset(strings($three . 'catalog/language/en-gb/extension/payment/hesabe.php')['text_method_' . $key], strings($four . 'catalog/language/en-gb/payment/hesabe.php')['text_method_' . $key]));
    check("OpenCart 3 has an extension for $key", is_file(__DIR__ . "/../{$three}catalog/model/extension/payment/hesabe_method_$key.php") && is_file(__DIR__ . "/../{$three}catalog/controller/extension/payment/hesabe_method_$key.php") && is_file(__DIR__ . "/../{$three}admin/controller/extension/payment/hesabe_method_$key.php") && is_file(__DIR__ . "/../{$three}admin/language/en-gb/extension/payment/hesabe_method_$key.php"));
}

echo $failures === 0 ? "OK    $checks checks\n" : "\n$failures of $checks checks failed\n";
exit($failures === 0 ? 0 : 1);
