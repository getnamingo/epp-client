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

// Run with php tests/fees.php. No registry connection required.

error_reporting(E_ALL);
libxml_use_internal_errors(true);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Pinga\\Tembo\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Pinga\Tembo\Registries\GenericEpp;

function verifyFee(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$client = new class extends GenericEpp {
    public array $requests = [];
    public string $reply = '';

    public function __construct()
    {
        $this->isLoggedIn = true;
    }

    public function writeRequest($xml)
    {
        $this->requests[] = $xml;
        verifyFee(simplexml_load_string($xml) !== false, 'Malformed request: ' . $xml);
        if (str_contains($xml, '<domain:info')) {
            return simplexml_load_string('<epp><response><resData><infData xmlns="urn:ietf:params:xml:ns:domain-1.0"><exDate>2030-01-01</exDate></infData></resData></response></epp>');
        }
        if ($this->reply !== '') {
            return simplexml_load_string($this->reply);
        }
        throw new RuntimeException('Request captured');
    }
};

$base = ['domainname' => 'example.test', 'period' => 1, 'regperiod' => 1, 'years' => 1,
    'op' => 'request', 'authInfoPw' => 'example', 'dnssec_records' => 1, 'keyTag_1' => 123,
    'alg_1' => 13, 'digestType_1' => 2, 'digest_1' => 'abcd', 'noticeID' => 'notice',
    'acceptedDate' => '2026-01-01T00:00:00Z', 'notAfter' => '2026-01-02T00:00:00Z', 'encodedSignedMark' => 'test'];
foreach (['0.9' => 'urn:ietf:params:xml:ns:fee-0.9', '1.0' => 'urn:ietf:params:xml:ns:epp:fee-1.0'] as $version => $ns) {
    $params = ['feeVersion' => $version, 'currency' => 'USD', 'command' => 'create'] + $base;
    $fees = '<fee>100.00</fee><fee>0.50</fee>';
    $data = $version === '1.0'
        ? '<currency>USD</currency><cd><objID>example.test</objID><command name="create">' . $fees . '</command></cd>'
        : '<cd><objID>example.test</objID><currency>USD</currency><command>create</command>' . $fees . '</cd>';
    $client->reply = '<epp><response><result code="1000"><msg>OK</msg></result><resData><chkData xmlns="urn:ietf:params:xml:ns:domain-1.0"><cd><name avail="1">example.test</name></cd></chkData></resData><extension><chkData xmlns="' . $ns . '">' . $data . '</chkData></extension></response></epp>';
    $quote = $client->domainCheckFee($params);
    verifyFee($quote['feeAmounts'] === ['100.00', '0.50'] && $quote['feeAmount'] === '100.00', 'Check ' . $version);
    $client->reply = '';
    foreach (['Create' => 'create', 'CreateClaims' => 'create', 'CreateDNSSEC' => 'create',
        'CreateSunrise' => 'create', 'Renew' => 'renew', 'Transfer' => 'transfer', 'Restore' => 'update'] as $method => $command) {
        $client->requests = [];
        $result = $client->{'domain' . $method}($params + ['feeAmount' => $quote['feeAmounts']]);
        verifyFee(($result['error'] ?? '') === 'Request captured', $method . ' XML');
        $xml = end($client->requests);
        verifyFee(substr_count($xml, '<extension>') === 1 && str_contains($xml, '<fee:' . $command . ' xmlns:fee="' . $ns . '">')
            && str_contains($xml, '<fee:currency>USD</fee:currency><fee:fee>100.00</fee:fee><fee:fee>0.50</fee:fee>'), $method);
    }
}
$client->requests = [];
foreach ([null, [], '-1', '1e5', '1</fee:fee>'] as $bad) {
    $client->domainCreate(['feeAmount' => $bad] + $params);
}
$client->domainTransfer(['op' => 'query', 'feeAmount' => '1'] + $params);
verifyFee(!$client->requests, 'Invalid fee was sent');
$client->domainCreate(['feeAmount' => '0.00'] + $params);
verifyFee(str_contains(end($client->requests), '<fee:fee>0.00</fee:fee>'), 'Zero fee');
$client->domainCreate($base);
verifyFee(!str_contains(end($client->requests), 'fee:'), 'Unexpected fee');
echo "Fee checks passed.\n";
