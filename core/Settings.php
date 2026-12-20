<?php
namespace Hesabe\OpenCart;

/**
 * The settings page's rules, shared by both OpenCart packages: what a posted form becomes, what
 * is wrong with it, and the check against Hesabe that reads the account's payment methods.
 */
final class Settings
{
    /**
     * The settings of a new installation. Every method is ticked: the checkout lists the ones
     * the Hesabe account has.
     *
     * @return array<string, mixed> Keyed without the `payment_hesabe_` prefix.
     */
    public static function defaults(): array
    {
        return [
            'status' => 0,
            'environment' => 'sandbox',
            'merchant_code' => '',
            'access_code' => '',
            'secret_key' => '',
            'iv_key' => '',
            'order_status_id' => 0,
            'display' => 'methods',
            'methods' => Methods::keys(),
            'geo_zone_id' => 0,
            'sort_order' => 0,
            'account_types' => [],
        ];
    }

    /**
     * Turns the posted form into settings and lists what is wrong with it.
     *
     * @param array<string, mixed> $post    The posted fields, keyed with the prefix.
     * @param array<string, mixed> $current The stored settings, keyed without it.
     *
     * @return array{0:array<string, mixed>,1:array<string, string>} The settings, keyed without
     *         the prefix, and for each field in error the language key of its message.
     */
    public static function fromPost(array $post, array $current): array
    {
        $text = static function (string $name) use ($post): string {
            $value = $post[Gateway::SETTING . $name] ?? '';

            // OpenCart escapes what a form posts; a key is stored as the merchant typed it.
            return is_scalar($value) ? trim(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8')) : '';
        };

        $settings = [
            'status' => $text('status') === '1' ? 1 : 0,
            'environment' => $text('environment') === 'production' ? 'production' : 'sandbox',
            'merchant_code' => $text('merchant_code'),
            'access_code' => $text('access_code'),
            'secret_key' => $text('secret_key'),
            'iv_key' => $text('iv_key'),
            'order_status_id' => (int)$text('order_status_id'),
            'display' => $text('display') === 'page' ? 'page' : 'methods',
            'methods' => array_values(array_intersect(Methods::keys(), (array)($post[Gateway::SETTING . 'methods'] ?? []))),
            'geo_zone_id' => (int)$text('geo_zone_id'),
            'sort_order' => (int)$text('sort_order'),
            'account_types' => [],
        ];

        // What Hesabe listed stays true while the account and the environment stay the same.
        if ($settings['merchant_code'] === (string)($current['merchant_code'] ?? '') && $settings['environment'] === (string)($current['environment'] ?? '')) {
            $settings['account_types'] = array_values(array_map('intval', (array)($current['account_types'] ?? [])));
        }

        $errors = [];
        $on = $settings['status'] === 1;
        if ($on && $settings['merchant_code'] === '') {
            $errors['merchant_code'] = 'error_merchant_code';
        }
        if ($on && $settings['access_code'] === '') {
            $errors['access_code'] = 'error_access_code';
        }
        if (($on || $settings['secret_key'] !== '') && strlen($settings['secret_key']) !== 32) {
            $errors['secret_key'] = 'error_secret_key';
        }
        if (($on || $settings['iv_key'] !== '') && strlen($settings['iv_key']) !== 16) {
            $errors['iv_key'] = 'error_iv_key';
        }
        if ($on && $settings['display'] === 'methods' && !$settings['methods']) {
            $errors['methods'] = 'error_methods';
        }
        if ($on && $settings['order_status_id'] <= 0) {
            $errors['order_status'] = 'error_order_status';
        }

        return [$settings, $errors];
    }

    /**
     * Asks Hesabe which payment types the account has. This is also the check that the four
     * keys and the environment belong together: Hesabe refuses the call otherwise.
     *
     * @param array<string, mixed> $settings Keyed without the prefix.
     * @param string               $shopUrl  The shop's address.
     *
     * @return array<int, int>
     */
    public static function accountTypes(array $settings, string $shopUrl): array
    {
        $client = new Client(
            (string)$settings['merchant_code'],
            (string)$settings['access_code'],
            (string)$settings['secret_key'],
            (string)$settings['iv_key'],
            $settings['environment'] !== 'production'
        );

        return $client->accountPaymentTypes($shopUrl);
    }

    /**
     * Adds the prefix OpenCart stores the settings under.
     *
     * @param array<string, mixed> $settings
     *
     * @return array<string, mixed>
     */
    public static function prefixed(array $settings): array
    {
        $prefixed = [];
        foreach ($settings as $name => $value) {
            $prefixed[Gateway::SETTING . $name] = $value;
        }

        return $prefixed;
    }
}
