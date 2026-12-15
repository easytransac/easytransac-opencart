<?php

namespace EasyTransac\OpenCart;

/**
 * What differs between OpenCart 3 and 4, and between the catalog and the admin.
 */
interface Backend
{
    /** Order of the extension, null when it does not exist or was paid with another method */
    public function order(int $orderId): ?array;

    /** Changes the status and records a history line (OpenCart order history rules: stock, emails...) */
    public function addHistory(int $orderId, int $statusId, string $comment, bool $notify = false): void;

    public function setting(string $key);

    public function db();

    /**
     * Re-reads the transaction and applies it as a notification would. The admin asks the shop front over HTTP,
     * so that order statuses change through the regular order history (stock, vouchers, e-mails).
     *
     * @return string|null Error message, null on success
     */
    public function sync(int $orderId): ?string;
}
