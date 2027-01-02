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

namespace Pinga\Tembo\Tests\Integration;

/**
 * Frames larger than one TLS record (about 16 KB, often read 8 KB at a time):
 * the response must be read whole, and the next one must stay in sync.
 */
final class EppLargeFrameTest extends IntegrationTestCase
{
    private static ?MockServer $server = null;

    public function setUp(): void
    {
        self::$server ??= MockServer::epp($this);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server = null;
    }

    /** 100 names of 63-character labels: a request and an answer of about 12 KB each. */
    private function longNames(string $prefix): array
    {
        $names = [];
        for ($i = 0; $i < 100; $i++) {
            $names[] = str_pad("{$prefix}{$i}-", 63, 'x') . '.example';
        }

        return $names;
    }

    public function testAResponseLargerThanOneTlsRecordIsReadWhole(): void
    {
        $epp = $this->client(self::$server);
        $names = $this->longNames('a');
        $result = $epp->domainCheck(['domains' => $names]);
        $this->assertCode(1000, $result);
        $this->assertSame($names, array_column($result['domains'], 'name'));
    }

    public function testTheSessionStaysInSyncAfterLargeResponses(): void
    {
        $epp = $this->client(self::$server);
        for ($round = 0; $round < 5; $round++) {
            $this->assertCount(100, $epp->domainCheck(['domains' => $this->longNames("r{$round}-")])['domains']);
            $small = $epp->domainCheck(['domains' => ["small{$round}.example"]]);
            $this->assertSame("small{$round}.example", $small['domains'][0]['name'], "round {$round}: " . json_encode($small));
        }
        $this->assertCode(1500, $epp->logout());
    }

    public function testALargeInfoResponse(): void
    {
        $epp = $this->client(self::$server);
        $contact = ['type' => 'int', 'firstname' => str_repeat('N', 200), 'lastname' => str_repeat('D', 50),
            'companyname' => str_repeat('O', 250), 'address1' => str_repeat('S', 250), 'address2' => str_repeat('T', 250),
            'city' => str_repeat('C', 250), 'state' => str_repeat('P', 250), 'postcode' => '1010', 'country' => 'AT',
            'fullphonenumber' => '+43.15555555', 'email' => 'big@example.test', 'authInfoPw' => 'C0ntact-Pw!'];
        $this->assertCode(1000, $epp->contactCreate(['id' => 'BIG-1'] + $contact));
        $hosts = [];
        for ($i = 1; $i <= 13; $i++) {
            $hosts[] = $host = str_pad("ns{$i}-", 60, 'h') . '.large-ns.example';
            $this->assertCode(1000, $epp->hostCreate(['hostname' => $host, 'ipaddress' => '']));
        }
        $this->assertCode(1000, $epp->domainCreate(['domainname' => str_repeat('l', 63) . '.example', 'period' => 1,
            'registrant' => 'BIG-1', 'contacts' => ['admin' => 'BIG-1', 'tech' => 'BIG-1', 'billing' => 'BIG-1'],
            'nss' => $hosts, 'authInfoPw' => 'D0main-Pw!']));
        $info = $epp->domainInfo(['domainname' => str_repeat('l', 63) . '.example']);
        $this->assertCode(1000, $info);
        $ns = array_values($info['ns']);
        sort($ns);
        sort($hosts);
        $this->assertSame($hosts, $ns);
    }

    public function testALargeRequestIsWrittenWhole(): void
    {
        $epp = $this->client(self::$server);
        // About 300 KB: many TLS records. The mock answers 2001 for the filler,
        // but only if the whole frame arrived; the next command proves sync.
        $filler = str_repeat('<!-- ' . str_repeat('f', 1000) . ' -->', 300);
        $result = $epp->rawXml(['xml' => '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0">'
            . $filler . '<command><check><domain:check xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">'
            . '<domain:name>large-request.example</domain:name></domain:check></check><clTRID>big-1</clTRID></command></epp>']);
        $this->assertCode(1000, $result);
        $this->assertStringContainsString('large-request.example', $result['xml']);
        $this->assertSame('next.example', $epp->domainCheck(['domains' => ['next.example']])['domains'][0]['name']);
    }

    public function testARequestOverTheServersFrameLimitFailsCleanly(): void
    {
        $epp = $this->client(self::$server);
        $result = $epp->rawXml(['xml' => '<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><!-- ' . str_repeat('x', 1100000) . ' --></epp>']);
        $this->assertArrayHasKey('error', $result, 'the server drops a frame over its 1 MiB limit; the client reports it');
    }
}
