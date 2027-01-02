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

    $domainRenew = $epp->domainRenew([
        'domainname' => 'test.example',
        'regperiod'  => 1,
    ]);

    if (isset($domainRenew['error'])) {
        echo 'DomainRenew Error: ' . $domainRenew['error'] . PHP_EOL;
        return;
    }

    echo "DomainRenew result: {$domainRenew['code']}: {$domainRenew['msg']}" . PHP_EOL;

    $fields = [
        'Domain Name'          => 'name',
        'New Expiration Date'  => 'exDate',
    ];

    foreach ($fields as $label => $key) {
        if (isset($domainRenew[$key]) && $domainRenew[$key] !== '') {
            echo "{$label}: {$domainRenew[$key]}" . PHP_EOL;
        }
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