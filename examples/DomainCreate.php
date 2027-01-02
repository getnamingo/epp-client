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

/**
 * To run this demo using a second test account:
 *
 * Replace the include:
 *    require_once __DIR__ . '/Connection.php';
 *  with:
 *    require_once __DIR__ . '/Connection2.php';
 *
 * And update the connection call:
 *    $epp = connect();
 * to:
 *    $epp = connect2();
 *
 * This allows testing with two separate credentials
 * without changing the code logic.
 */

require_once __DIR__ . '/Connection.php';

try
{
    $epp = connect();

    /**
     * DOMAIN CREATE PARAMS
     *
     * Adjust ONLY the blocks marked:
     *   - [A] Nameservers as <domain:hostObj>
     *   - [B] Nameservers as <domain:hostAttr>
     *   - [C] Contacts (remove if registry does not use them)
     */

    $params = [
        'domainname' => 'test.example',
        'period'     => 1,

        // ------------------------------------------------------------------
        // [A] NAMESERVERS AS <domain:hostObj>
        // ------------------------------------------------------------------
        //
        // Use this if the registry expects hostObj (just hostnames, often when
        // glue/host objects are handled separately).
        //
        // - KEEP this block if you want hostObj
        // - COMMENT this block out if you want hostAttr (see [B] below)
        //
        'nss' => [
            'ns1.google.com',
            'ns2.google.com',
        ],

        // ------------------------------------------------------------------
        // [B] NAMESERVERS AS <domain:hostAttr>
        // ------------------------------------------------------------------
        //
        // Use this if the registry expects hostAttr (host + optional IPs)
        // directly inside the domain:create.
        //
        // - COMMENT OUT the block in [A] above
        // - UNCOMMENT the block below
        //
        /*
        'nss' => [
            [
                'hostName' => 'ns.test.it',
                'ipv4'     => '192.168.100.10',
            ],
            [
                'hostName' => 'ns2.test.it',
                'ipv4'     => '192.168.100.20',
            ],
            [
                'hostName' => 'ns3.foo.com', // no glue IP
            ],
        ],
        */

        // ------------------------------------------------------------------
        // [C] CONTACTS
        // ------------------------------------------------------------------
        //
        // If the registry DOES support registrant/admin/tech/billing contacts,
        // keep or adjust this block.
        //
        // If the registry does NOT use contacts, DELETE or COMMENT OUT
        // the whole section below.
        //
        'registrant' => 'tembo007',
        'contacts' => [
            'admin'   => 'tembo007',
            'tech'    => 'tembo007',
            'billing' => 'tembo007',
        ],

        // ------------------------------------------------------------------
        // AUTH-INFO PASSWORD
        // ------------------------------------------------------------------
        'authInfoPw' => 'Domainpw123@',

        // ------------------------------------------------------------------
        // OPTIONAL EPP EXTENSIONS
        // ------------------------------------------------------------------
        // Uncomment and adjust only if supported by the registry.
        /*
        'extensions' => [
            // Fee extension (RFC 8748)
            '<fee:create xmlns:fee="urn:ietf:params:xml:ns:epp:fee-1.0">
                <fee:currency>USD</fee:currency>
                <fee:fee>5.00</fee:fee>
            </fee:create>',

            // Allocation Token extension (RFC 8495)
            '<allocationToken:allocationToken xmlns:allocationToken="urn:ietf:params:xml:ns:allocationToken-1.0">
                abc123
            </allocationToken:allocationToken>',
        ],
        */
    ];

    $domainCreate = $epp->domainCreate($params);

    if (array_key_exists('error', $domainCreate))
    {
        echo 'DomainCreate Error: ' . $domainCreate['error'] . PHP_EOL;
    }
    else
    {
        echo 'DomainCreate Result: ' . $domainCreate['code'] . ': ' . $domainCreate['msg'] . PHP_EOL;
        echo 'New Domain: ' . $domainCreate['name'] . PHP_EOL;
        echo 'Created On: ' . $domainCreate['crDate'] . PHP_EOL;
        echo 'Expires On: ' . $domainCreate['exDate'] . PHP_EOL;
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