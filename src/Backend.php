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
}
