<?php

/*
 * Namingo EPP Client
 *
 * Copyright (c) 2023-2027 Association NAMINGO
 * Copyright (c) 2025-2027 Namingo contributors
 *
 * Originally developed by Taras Kondratyuk,
 * with contributions from Terbora Ltd.
 *
 * Based in part on xpanel/epp-bundle
 * Copyright (c) 2017 Lilian Rudenco
 * https://github.com/xpanel/epp-bundle
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

require_once __DIR__ . '/Connection.php';

try
{
    $epp = connect();

    $domainCheck = $epp->domainCheck([
        'domains' => ['test.example', 'tembo.example'],
    ]);

    if (isset($domainCheck['error'])) {
        echo 'DomainCheck Error: ' . $domainCheck['error'] . PHP_EOL;
        return;
    }

    echo "DomainCheck result: {$domainCheck['code']}: {$domainCheck['msg']}" . PHP_EOL;

    foreach (($domainCheck['domains'] ?? []) as $i => $domain) {
        $name  = $domain['name'] ?? 'unknown';
        $avail = filter_var($domain['avail'] ?? false, FILTER_VALIDATE_BOOL);

        if ($avail) {
            echo 'Domain ' . ($i + 1) . ": {$name} is available" . PHP_EOL;
            continue;
        }

        $reason = $domain['reason'] ?? 'no reason given';
        echo 'Domain ' . ($i + 1) . ": {$name} is not available because: {$reason}" . PHP_EOL;
    }

    $logout = $epp->logout();

    echo 'Logout Result: ' . $logout['code'] . ': ' . $logout['msg'][0] . PHP_EOL;

} catch (\Pinga\Tembo\Exception\EppException $e) {
    echo "Error : " . $e->getMessage() . PHP_EOL;
    exit(1);
} catch (Throwable $e) {
    echo "Error : " . $e->getMessage() . PHP_EOL;
    exit(1);
}