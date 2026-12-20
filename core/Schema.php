<?php
namespace Hesabe\OpenCart;

/**
 * The extension's one table: every payment session an order started. Hesabe's token names the
 * payment in the webhook and the Transaction Enquiry, and `checkout_key` names the session in
 * the shopper's return address.
 *
 * Uninstalling the extension leaves the table: a payment that is still on its way can only be
 * matched to its order through it.
 */
final class Schema
{
    public const TABLE = 'hesabe_checkout';

    /**
     * @param object $db OpenCart's database object.
     */
    public static function install($db): void
    {
        $db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . self::TABLE . "` (
            `hesabe_checkout_id` INT(11) NOT NULL AUTO_INCREMENT,
            `order_id` INT(11) NOT NULL,
            `checkout_key` VARCHAR(64) NOT NULL,
            `token` VARCHAR(64) NOT NULL,
            `method` VARCHAR(32) NOT NULL,
            `payment_type` INT(11) NOT NULL,
            `amount` VARCHAR(20) NOT NULL,
            `currency` VARCHAR(3) NOT NULL,
            `status` VARCHAR(16) NOT NULL DEFAULT 'started',
            `payment_id` VARCHAR(64) NOT NULL DEFAULT '',
            `date_added` DATETIME NOT NULL,
            `date_modified` DATETIME NOT NULL,
            PRIMARY KEY (`hesabe_checkout_id`),
            KEY `order_id` (`order_id`),
            KEY `checkout_key` (`checkout_key`),
            KEY `token` (`token`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    }
}
