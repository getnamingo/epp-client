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

use PHPUnit\Framework\Attributes\Depends;

/**
 * Contacts, hosts and domains through their whole life on a stateful
 * registry: every command the generic client offers, and the registry
 * errors it must pass on.
 */
final class EppLifecycleTest extends IntegrationTestCase
{
    private static ?MockServer $server = null;
    private const DOMAIN = 'lifecycle-test.example';

    public function setUp(): void
    {
        self::$server ??= MockServer::epp($this, ['--transfer-window=0'], admin: true);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server = null;
    }

    private function contact(string $id): array
    {
        return ['id' => $id, 'type' => 'int', 'firstname' => 'Jane', 'lastname' => 'Doe', 'companyname' => 'Example Ltd',
            'address1' => '1 Main Street', 'address2' => 'Floor 2', 'city' => 'Vienna', 'state' => 'W', 'postcode' => '1010',
            'country' => 'AT', 'fullphonenumber' => '+43.15555555', 'email' => strtolower($id) . '@example.test', 'authInfoPw' => 'C0ntact-Pw!'];
    }

    public function testContacts(): void
    {
        $epp = $this->client(self::$server);
        foreach (['LC-REG', 'LC-ADM', 'LC-TECH', 'LC-NEW'] as $id) {
            $this->assertCode(1000, $epp->contactCreate($this->contact($id)), "create {$id}");
        }
        $check = $epp->contactCheck(['contact' => ['LC-REG', 'LC-FREE']]);
        $this->assertCode(1000, $check);
        $this->assertSame([false, true], array_column($check['contacts'], 'avail'), json_encode($check));

        $info = $epp->contactInfo(['contact' => 'LC-REG', 'authInfoPw' => 'C0ntact-Pw!']);
        $this->assertCode(1000, $info);
        $this->assertSame('LC-REG', $info['id']);
        $this->assertSame('lc-reg@example.test', $info['email']);

        $this->assertCode(1000, $epp->contactUpdate(['email' => 'new@example.test'] + $this->contact('LC-REG')));
        $this->assertSame('new@example.test', $epp->contactInfo(['contact' => 'LC-REG'])['email']);
        $this->assertCode(1000, $epp->contactUpdateAuthinfo(['contactid' => 'LC-REG', 'authInfo' => 'N3w-Contact-Pw!']));
        $this->assertCode(1000, $epp->contactUpdateStatus(['contactid' => 'LC-REG', 'command' => 'add', 'status' => 'clientDeleteProhibited']));
        $this->assertCode(2304, $epp->contactDelete(['contact' => 'LC-REG']), 'delete of a prohibited contact');
        $this->assertCode(1000, $epp->contactUpdateStatus(['contactid' => 'LC-REG', 'command' => 'rem', 'status' => 'clientDeleteProhibited']));

        $this->assertCode(1000, $epp->contactCreate($this->contact('LC-GONE')));
        $this->assertCode(1000, $epp->contactDelete(['contact' => 'LC-GONE']));
        $this->assertCode(2303, $epp->contactInfo(['contact' => 'LC-GONE']), 'info of a deleted contact');

        $this->assertCode(2302, $epp->contactCreate($this->contact('LC-REG')), 'create of an existing contact');
        $this->assertCode(2303, $epp->contactInfo(['contact' => 'LC-MISSING']), 'info of an unknown contact');
    }

    #[Depends('testContacts')]
    public function testHosts(): void
    {
        $epp = $this->client(self::$server);
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns1.other-host.example', 'ipaddress' => '']));
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns2.other-host.example', 'ipaddress' => '']));
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns3.other-host.example', 'ipaddress' => '']));
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns4.other-host.example', 'ipaddress' => '']));
        $check = $epp->hostCheck(['hostname' => 'ns1.other-host.example']);
        $this->assertCode(1000, $check);
        $this->assertSame(0, $check['hosts'][1]['avail']);

        $info = $epp->hostInfo(['hostname' => 'ns1.other-host.example']);
        $this->assertCode(1000, $info);
        $this->assertSame('ns1.other-host.example', $info['name']);
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns1.lifecycle-glue.example', 'ipaddress' => '']));
        $this->assertCode(1000, $epp->hostUpdateStatus(['hostname' => 'ns3.other-host.example', 'command' => 'add', 'status' => 'clientUpdateProhibited']));
        $this->assertCode(1000, $epp->hostUpdateStatus(['hostname' => 'ns3.other-host.example', 'command' => 'rem', 'status' => 'clientUpdateProhibited']));
        $this->assertCode(1000, $epp->hostDelete(['hostname' => 'ns3.other-host.example']));
        $this->assertCode(2303, $epp->hostInfo(['hostname' => 'ns3.other-host.example']), 'info of a deleted host');
    }

    #[Depends('testHosts')]
    public function testDomainLifecycle(): void
    {
        $epp = $this->client(self::$server);
        $check = $epp->domainCheck(['domains' => [self::DOMAIN]]);
        $this->assertTrue($check['domains'][0]['avail'], json_encode($check));

        $create = $epp->domainCreate(['domainname' => self::DOMAIN, 'period' => 1, 'registrant' => 'LC-REG',
            'contacts' => ['admin' => 'LC-ADM', 'tech' => 'LC-TECH'], 'nss' => ['ns1.other-host.example', 'ns2.other-host.example'], 'authInfoPw' => 'D0main-Pw!']);
        $this->assertCode(1000, $create);
        $this->assertSame(self::DOMAIN, $create['name']);
        $this->assertCode(2302, $epp->domainCreate(['domainname' => self::DOMAIN, 'period' => 1, 'registrant' => 'LC-REG',
            'contacts' => [], 'authInfoPw' => 'D0main-Pw!']), 'create of an existing domain');
        $this->assertFalse($epp->domainCheck(['domains' => [self::DOMAIN]])['domains'][0]['avail']);

        $info = $epp->domainInfo(['domainname' => self::DOMAIN]);
        $this->assertCode(1000, $info);
        $this->assertSame('LC-REG', $info['registrant']);
        $this->assertSame(['ns1.other-host.example', 'ns2.other-host.example'], array_values($info['ns']));
        $this->assertSame('D0main-Pw!', $info['authInfo']);
        $exDate = $info['exDate'];

        $result = $epp->domainUpdateNS(['domainname' => self::DOMAIN, 'nss' => []]);
        $this->assertStringStartsWith('No nameservers given', $result['error'] ?? '', 'empty nss must not remove the delegation');
        $this->assertSame(['ns1.other-host.example', 'ns2.other-host.example'],
            array_values($epp->domainInfo(['domainname' => self::DOMAIN])['ns']));

        $this->assertCode(1000, $epp->domainUpdateNS(['domainname' => self::DOMAIN,
            'nss' => ['ns1.other-host.example', 'ns4.other-host.example']]));
        $ns = array_values($epp->domainInfo(['domainname' => self::DOMAIN])['ns']);
        sort($ns);
        $this->assertSame(['ns1.other-host.example', 'ns4.other-host.example'], $ns);

        $this->assertCode(1000, $epp->domainUpdateNS(['domainname' => self::DOMAIN, 'ns1' => 'ns2.other-host.example', 'ns2' => 'ns4.other-host.example']));
        $ns = array_values($epp->domainInfo(['domainname' => self::DOMAIN])['ns']);
        sort($ns);
        $this->assertSame(['ns2.other-host.example', 'ns4.other-host.example'], $ns);

        $this->assertCode(1000, $epp->domainUpdateContact(['domainname' => self::DOMAIN, 'contacttype' => 'tech',
            'old_contactid' => 'LC-TECH', 'new_contactid' => 'LC-NEW']));
        $contacts = $epp->domainInfo(['domainname' => self::DOMAIN])['contact'];
        $this->assertContains(['type' => 'tech', 'id' => 'LC-NEW'], $contacts);

        $this->assertCode(1000, $epp->domainUpdateStatus(['domainname' => self::DOMAIN, 'command' => 'add', 'status' => 'clientHold']));
        $this->assertContains('clientHold', $epp->domainInfo(['domainname' => self::DOMAIN])['status']);
        $this->assertCode(1000, $epp->domainUpdateStatus(['domainname' => self::DOMAIN, 'command' => 'rem', 'status' => 'clientHold']));

        $this->assertCode(1000, $epp->domainUpdateDNSSEC(['domainname' => self::DOMAIN, 'command' => 'add',
            'keyTag_1' => 12345, 'alg_1' => 13, 'digestType_1' => 2, 'digest_1' => str_repeat('AB', 32)]));
        $info = $epp->domainInfo(['domainname' => self::DOMAIN]);
        $this->assertSame(12345, $info['dsData'][0]['keyTag'] ?? null, json_encode($info));
        $this->assertCode(1000, $epp->domainUpdateDNSSEC(['domainname' => self::DOMAIN, 'command' => 'rem',
            'keyTag_1' => 12345, 'alg_1' => 13, 'digestType_1' => 2, 'digest_1' => str_repeat('AB', 32)]));

        $renew = $epp->domainRenew(['domainname' => self::DOMAIN, 'regperiod' => 2]);
        $this->assertCode(1000, $renew);
        $this->assertSame((int) substr($exDate, 0, 4) + 2, (int) substr($epp->domainInfo(['domainname' => self::DOMAIN])['exDate'], 0, 4));

        $this->assertCode(1000, $epp->domainUpdateAuthinfo(['domainname' => self::DOMAIN, 'authInfo' => 'Tr4nsfer-Pw!']));
        $this->assertSame('Tr4nsfer-Pw!', $epp->domainInfo(['domainname' => self::DOMAIN])['authInfo']);
    }

    #[Depends('testDomainLifecycle')]
    public function testTransferBetweenRegistrars(): void
    {
        $gaining = $this->client(self::$server, 'registrar-b');
        $this->assertCode(2202, $gaining->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'request', 'authInfoPw' => 'wrong', 'years' => 1]),
            'request with a wrong authInfo');
        $this->assertCode(1001, $gaining->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'request', 'authInfoPw' => 'Tr4nsfer-Pw!', 'years' => 1]));
        $query = $gaining->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'query']);
        $this->assertCode(1000, $query);
        $this->assertSame('pending', $query['trStatus'] ?? null, json_encode($query));

        $losing = $this->client(self::$server, 'registrar-a');
        $poll = $losing->pollReq();
        $this->assertCode(1301, $poll);
        $this->assertGreaterThan(0, $poll['messages']);
        $this->assertCode(1000, $losing->pollAck(['msgID' => (string) $poll['last_id']]));

        $this->assertCode(1000, $losing->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'reject']));
        $this->assertCode(1001, $gaining->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'request', 'authInfoPw' => 'Tr4nsfer-Pw!', 'years' => 1]));
        $this->assertCode(1000, $gaining->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'cancel']));
        $this->assertCode(1001, $gaining->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'request', 'authInfoPw' => 'Tr4nsfer-Pw!', 'years' => 1]));
        $this->assertCode(1000, $losing->domainTransfer(['domainname' => self::DOMAIN, 'op' => 'approve']));
        $this->assertSame('registrar-b', $gaining->domainInfo(['domainname' => self::DOMAIN])['clID']);
        $this->assertCode(2201, $losing->domainUpdateStatus(['domainname' => self::DOMAIN, 'command' => 'add', 'status' => 'clientHold']),
            'the old sponsor can no longer update');
    }

    #[Depends('testTransferBetweenRegistrars')]
    public function testDelete(): void
    {
        $epp = $this->client(self::$server, 'registrar-b');
        $this->assertCode(1000, $epp->domainDelete(['domainname' => self::DOMAIN]));
        $this->assertCode(2303, $epp->domainInfo(['domainname' => self::DOMAIN]), 'info of a deleted domain');
    }

    public function testRedemptionGracePeriodRestore(): void
    {
        $server = MockServer::epp($this, ['--rgp']);
        $epp = $this->client($server);
        $this->assertCode(1000, $epp->contactCreate($this->contact('RGP-REG')));
        $this->assertCode(1000, $epp->domainCreate(['domainname' => 'rgp-test.example', 'period' => 1, 'registrant' => 'RGP-REG',
            'contacts' => [], 'authInfoPw' => 'D0main-Pw!']));
        $this->assertCode(1001, $epp->domainDelete(['domainname' => 'rgp-test.example']));
        $this->assertContains('pendingDelete', $epp->domainInfo(['domainname' => 'rgp-test.example'])['status']);
        $this->assertCode(1000, $epp->domainRestore(['domainname' => 'rgp-test.example']), 'restore request');
        $this->assertCode(2304, $epp->domainRestore(['domainname' => 'rgp-test.example']), 'a second request while pendingRestore');
        $this->assertCode(1000, $epp->domainReport(['domainname' => 'rgp-test.example', 'preData' => 'rgp-test.example, registrant RGP-REG',
            'postData' => 'rgp-test.example, registrant RGP-REG', 'delTime' => new \DateTimeImmutable('-1 hour'), 'resTime' => new \DateTimeImmutable(),
            'resReason' => 'Deleted by mistake.', 'other' => false]), 'restore report with real data');
        $this->assertNotContains('pendingDelete', $epp->domainInfo(['domainname' => 'rgp-test.example'])['status']);
    }

    public function testContactTransferIsUnimplementedByDefault(): void
    {
        $owner = $this->client(self::$server, 'registrar-c');
        $this->assertCode(1000, $owner->contactCreate($this->contact('CT-OFF')));
        // Without --contact-transfer the mock answers 2101; the client passes it on.
        $this->assertCode(2101, $this->client(self::$server, 'registrar-d')
            ->contactTransfer(['contactid' => 'CT-OFF', 'op' => 'request', 'authInfoPw' => 'C0ntact-Pw!']));
    }

    public function testContactTransfer(): void
    {
        $server = MockServer::epp($this, ['--contact-transfer', '--transfer-window=0']);
        $owner = $this->client($server, 'registrar-c');
        $gaining = $this->client($server, 'registrar-d');
        $this->assertCode(1000, $owner->contactCreate($this->contact('CT-1')));
        $transfer = static fn (string $op, $epp): array => $epp->contactTransfer(['contactid' => 'CT-1', 'op' => $op, 'authInfoPw' => 'C0ntact-Pw!']);

        $this->assertCode(2202, $gaining->contactTransfer(['contactid' => 'CT-1', 'op' => 'request', 'authInfoPw' => 'wrong']),
            'request with a wrong authInfo');
        $request = $transfer('request', $gaining);
        $this->assertCode(1001, $request);
        $this->assertSame('pending', $request['trStatus']);
        $this->assertSame('registrar-d', $request['reID']);
        $this->assertCode(2300, $transfer('request', $gaining), 'a second request while pending');
        $query = $transfer('query', $gaining);
        $this->assertCode(1000, $query);
        $this->assertSame('pending', $query['trStatus']);

        $this->assertSame('clientRejected', $transfer('reject', $owner)['trStatus'] ?? null);
        $this->assertCode(1001, $transfer('request', $gaining));
        $this->assertSame('clientCancelled', $transfer('cancel', $gaining)['trStatus'] ?? null);
        $this->assertCode(1001, $transfer('request', $gaining));
        $this->assertCode(2201, $transfer('approve', $gaining), 'only the sponsor approves');
        $approve = $transfer('approve', $owner);
        $this->assertCode(1000, $approve);
        $this->assertSame('clientApproved', $approve['trStatus']);

        $info = $gaining->contactInfo(['contact' => 'CT-1']);
        $this->assertSame('registrar-d', $info['clID'] ?? null, json_encode($info));
        $this->assertCode(2301, $transfer('cancel', $gaining), 'nothing is pending any more');
    }

    public function testHostAddressUpdate(): void
    {
        $epp = $this->client(self::$server);
        $this->assertCode(1000, $epp->contactCreate($this->contact('GLUE-REG')));
        $this->assertCode(1000, $epp->domainCreate(['domainname' => 'glue-test.example', 'period' => 1, 'registrant' => 'GLUE-REG',
            'contacts' => [], 'authInfoPw' => 'D0main-Pw!']));
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns1.glue-test.example', 'ipaddress' => '192.0.2.10']));
        $this->assertSame(['192.0.2.10'], $epp->hostInfo(['hostname' => 'ns1.glue-test.example'])['addr']);
        $this->assertCode(1000, $epp->hostUpdate(['hostname' => 'ns1.glue-test.example', 'currentipaddress' => '192.0.2.10', 'newipaddress' => '2001:db8::10']));
        $this->assertSame(['2001:db8::10'], $epp->hostInfo(['hostname' => 'ns1.glue-test.example'])['addr']);
    }

    public function testRegistryReasonIsPassedOn(): void
    {
        $epp = $this->client(self::$server);
        $this->assertCode(1000, $epp->contactCreate($this->contact('WHY-REG')));
        $this->assertCode(1000, $epp->hostCreate(['hostname' => 'ns1.why-host.net', 'ipaddress' => '']));
        $result = $epp->domainCreate(['domainname' => 'why-test.example', 'period' => 1, 'registrant' => 'WHY-REG',
            'contacts' => [], 'nss' => ['ns1.why-host.net'], 'authInfoPw' => 'D0main-Pw!']);
        $this->assertCode(2306, $result);
        $this->assertSame('Registry supplied additional validation details.', $result['reason'] ?? null);
    }

    public function testValuesWithDollarAndBackslashReachTheRegistryIntact(): void
    {
        $epp = $this->client(self::$server);
        $this->assertCode(1000, $epp->contactCreate($this->contact('DLR-REG')));
        $password = 'Pa$1w\\0rd${0}';
        $this->assertCode(1000, $epp->domainCreate(['domainname' => 'dollar-test.example', 'period' => 1, 'registrant' => 'DLR-REG',
            'contacts' => [], 'authInfoPw' => $password]));
        $this->assertSame($password, $epp->domainInfo(['domainname' => 'dollar-test.example'])['authInfo'],
            'the registry stores the authInfo the caller set');
        $this->assertCode(1000, $epp->contactUpdate(['firstname' => 'Jo$1'] + $this->contact('DLR-REG')));
        $this->assertSame('Jo$1 Doe', $epp->contactInfo(['contact' => 'DLR-REG'])['name'] ?? null);
    }

    public function testUnchangedNameserversSendNothing(): void
    {
        $epp = $this->client(self::$server);
        $this->assertCode(1000, $epp->contactCreate($this->contact('SAME-REG')));
        foreach (['ns1.same-host.net', 'ns2.same-host.net'] as $host) {
            $this->assertCode(1000, $epp->hostCreate(['hostname' => $host, 'ipaddress' => '']));
        }
        $this->assertCode(1000, $epp->domainCreate(['domainname' => 'same-ns.example', 'period' => 1, 'registrant' => 'SAME-REG',
            'contacts' => [], 'nss' => ['ns1.same-host.net', 'ns2.same-host.net'], 'authInfoPw' => 'D0main-Pw!']));
        $result = $epp->domainUpdateNS(['domainname' => 'same-ns.example', 'ns1' => 'ns2.same-host.net', 'ns2' => 'ns1.same-host.net']);
        $this->assertSame(['code' => 1000, 'msg' => 'Nameservers unchanged; nothing sent.'], $result);
    }

    public function testPollQueueFromTheRegistry(): void
    {
        $epp = $this->client(self::$server, 'registrar-poll');
        $this->assertCode(1300, $epp->pollReq(), 'empty queue');
        self::$server->admin('/poll/enqueue', ['registrar' => 'registrar-poll', 'msg' => 'Maintenance tonight']);
        $poll = $epp->pollReq();
        $this->assertCode(1301, $poll);
        $this->assertSame('Maintenance tonight', $poll['last_msg']);
        $this->assertCode(1000, $epp->pollAck(['msgID' => (string) $poll['last_id']]));
        $this->assertCode(2303, $epp->pollAck(['msgID' => (string) $poll['last_id']]), 'ack of an acknowledged message');
    }

    public function testRawXml(): void
    {
        $epp = $this->client(self::$server);
        $result = $epp->rawXml(['xml' => '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><command><check>'
            . '<domain:check xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"><domain:name>raw-test.example</domain:name></domain:check>'
            . '</check><clTRID>raw-1</clTRID></command></epp>']);
        $this->assertCode(1000, $result);
        $this->assertStringContainsString('raw-test.example', $result['xml']);
    }

    public function testEscapedValuesReachTheRegistryIntact(): void
    {
        $epp = $this->client(self::$server);
        $contact = ['id' => 'ESC-1', 'companyname' => 'Smith & Sons <Ltd>', 'address1' => '"Quoted" Street'] + $this->contact('ESC-1');
        $this->assertCode(1000, $epp->contactCreate($contact));
        $info = $epp->contactInfo(['contact' => 'ESC-1']);
        $this->assertSame('Smith & Sons <Ltd>', $info['org'] ?? null, json_encode($info));
        $check = $epp->domainCheck(['domains' => ['a&b.example']]);
        $this->assertCode(1000, $check, 'a name with "&" is escaped, so the registry answers instead of 2001');
    }
}
