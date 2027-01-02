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

    $pollReq = $epp->pollReq();

    if ($pollReq['messages'] == 0) {
        echo 'No messages in poll queue' . PHP_EOL;
    } else {
        echo 'Messages in Poll: ' . $pollReq['messages'] . PHP_EOL;
        echo 'Last message ID: ' . $pollReq['last_id'] . PHP_EOL;
        echo 'Last message date: ' . $pollReq['qDate'] . PHP_EOL;
        echo 'Last message content: ' . $pollReq['last_msg'] . PHP_EOL;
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