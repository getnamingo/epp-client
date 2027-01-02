<?php

/*
 * Namingo EPP Client
 * SPDX-License-Identifier: MIT
 */

require_once __DIR__ . '/Connection.php';

try {
    // Enable the balance-0.4 login object in Connection.php first.
    $epp = connect();
    $balance = $epp->balanceInfo();
    $epp->logout();

    if (isset($balance['error'])) {
        throw new RuntimeException($balance['error']);
    }
    print_r($balance);
} catch (Throwable $e) {
    echo 'Error: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
