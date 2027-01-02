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

    $contactUpdate = $epp->contactUpdate([
        'id'               => 'tembo007',
        'type'             => 'int',
        'firstname'        => 'Svyatoslav',
        'lastname'         => 'Petrenko',
        'companyname'      => 'TOV TEMBO',
        'address1'         => 'vul. Stryiska 100',
        'address2'         => 'kv. 2',
        'city'             => 'Lviv',
        'state'            => 'Lviv',
        'postcode'         => '48000',
        'country'          => 'UA',
        'fullphonenumber'  => '+380.7654321',
        'email'            => 'test@tembo.lviv.ua',
        'authInfoPw'       => 'ABCLviv@345',
    ]);

    if (isset($contactUpdate['error'])) {
        echo 'ContactUpdate Error: ' . $contactUpdate['error'] . PHP_EOL;
        return;
    }

    echo "ContactUpdate Result: {$contactUpdate['code']}: {$contactUpdate['msg']}" . PHP_EOL;

    $logout = $epp->logout();

    echo 'Logout Result: ' . $logout['code'] . ': ' . $logout['msg'][0] . PHP_EOL;

} catch (\Pinga\Tembo\Exception\EppException $e) {
    echo "Error : " . $e->getMessage() . PHP_EOL;
    exit(1);
} catch (Throwable $e) {
    echo "Error : " . $e->getMessage() . PHP_EOL;
    exit(1);
}