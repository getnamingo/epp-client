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

/*
 * Runs every command of every registry backend against a fake registry.
 *
 * Run: php tests/commands.php [RegistryClass ...]
 *
 * For each backend created by EppRegistryFactory, and for each command in
 * EppRegistryInterface, it checks that:
 *  - a command sent before login returns 2002 and writes nothing;
 *  - the request is well-formed EPP XML;
 *  - a successful answer is parsed without PHP warnings or notices;
 *  - an error answer returns the registry's message and result code.
 *
 * The socket backends talk to an in-memory stream that returns at most
 * 8 KB per read, like TLS; the cURL backends (.gr, .it, .pl) to PHP's
 * built-in web server. No registry, PHPUnit or Composer package is needed.
 */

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
require __DIR__ . '/fake-registry.php';

use Pinga\Tembo\Epp;
use Pinga\Tembo\EppRegistryFactory;
use Pinga\Tembo\EppRegistryInterface;
use Pinga\Tembo\Exception\EppException;

$failures = 0;
$passes = 0;
function check(bool $ok, string $name, string $detail = ''): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        return;
    }
    $failures++;
    echo "FAIL  {$name}" . ($detail !== '' ? "\n      " . str_replace("\n", "\n      ", $detail) : '') . "\n";
}

// PHP warnings, notices and deprecations raised while a command runs.
$diagnostics = [];
set_error_handler(static function (int $errno, string $message, string $file, int $line) use (&$diagnostics): bool {
    if (!(error_reporting() & $errno)) {
        return false; // silenced with @
    }
    $diagnostics[] = basename($file) . ":{$line} {$message}";
    return true;
});

// ---------------------------------------------------------------------------
// Parameters. One set drives every command; a backend can override keys.

$params = [
    'domainname' => 'example.test', 'domains' => ['example.test', 'example2.test'],
    'hostname' => 'ns1.example.test', 'ipaddress' => '192.0.2.1',
    'currentipaddress' => '192.0.2.1', 'newipaddress' => '192.0.2.2',
    'oldhostname' => 'ns1.example.test', 'newhostname' => 'ns3.example.test',
    'id' => 'C-1', 'contact' => 'C-1', 'contactid' => 'C-1', 'contacts' => ['admin' => 'C-2', 'tech' => 'C-3'],
    'registrant' => 'C-1', 'admin' => 'C-2', 'tech' => 'C-3', 'contacttype' => 'admin',
    'old_contactid' => 'C-2', 'new_contactid' => 'C-4', 'newRegistrant' => 'C-5',
    'nss' => ['ns1.example.test', 'ns2.example.test'], 'ns' => ['ns1.example.test', 'ns2.example.test'],
    'ns1' => 'ns3.example.test', 'ns2' => 'ns4.example.test', // domainUpdateNS: a change
    'nsid' => 'NSS-1', 'nstech' => 'C-3', 'nstech_old' => 'C-3', 'nstech_new' => 'C-4', 'hostname2' => 'ns2.example.test', 'ipaddress2' => '192.0.2.3',
    'period' => 1, 'regperiod' => 1, 'years' => 1,
    'authInfoPw' => 'Secr3t-Pw', 'authInfo' => 'Secr3t-Pw', 'authinfo' => 'Secr3t-Pw', 'newAuthInfo' => 'N3w-Secr3t', 'password' => 'Secr3t-Pw', 'old_pw' => 'Secr3t-Pw',
    'type' => 'int', 'status' => 'clientHold', 'command' => 'add', 'op' => 'request',
    'firstname' => 'Jane', 'lastname' => 'Doe', 'surname' => 'Doe', 'companyname' => 'Example Ltd',
    'address1' => '1 Main St', 'address2' => 'Floor 2', 'address3' => 'Unit 3', 'city' => 'Town', 'state' => 'ST',
    'postcode' => '12345', 'country' => 'FI', 'fullphonenumber' => '+1.5555555555', 'fax' => '+1.5555555556',
    'mobile' => '+1.5555555557', 'email' => 'jane@example.test',
    'dnssec_records' => 2,
    'keyTag_1' => 12345, 'alg_1' => 13, 'digestType_1' => 2, 'digest_1' => str_repeat('AB', 32),
    'keyTag_2' => 23456, 'alg_2' => 8, 'digestType_2' => 2, 'digest_2' => str_repeat('CD', 32),
    'noticeID' => 'abc123', 'notAfter' => '2027-01-01T00:00:00Z', 'acceptedDate' => '2026-01-01T00:00:00Z',
    'encodedSignedMark' => 'c2lnbmVkTWFyaw==', 'msgID' => '42', 'xml' => '',
    'currency' => 'USD', 'feeVersion' => '1.0',
    // Registry-specific fields, set so that every backend has what it needs.
    'vat' => 'FI12345678', 'vatNr' => 'FI12345678', 'vatno' => 'FI12345678', 'regNr' => '1234567-8', 'regCode' => '12345678',
    'registernumber' => '1234567-8', 'registration_number' => '1234567-8', 'companyid' => '1234567-8', 'orgno' => '1234567-8', 'orgcode' => '1234567-8',
    'ident_type' => 'priv', 'ident_id' => '38001010000', 'ident_cc' => 'EE', 'ident_pdf' => '',
    'identity' => '123456', 'isfinnish' => 1, 'birthDate' => '1980-01-01', 'nationalityCode' => 'EE',
    'nin' => '1234567890', 'nin_type' => 'person', 'person_type' => 'person', 'role' => 5, 'cttype' => 'person', 'isType' => 'person',
    'entityType' => '1', 'euType' => 'billing', 'consentForPublishing' => 1, 'industry' => '1',
    'cnp_fiscal_code' => '1234567890123', 'docType' => 'id', 'docNum' => '123', 'docCC' => 'GR', 'type_e' => 'person',
    'contact_sid' => 'C-1', 'no_contype' => 'person', 'reg_pers' => 'Jane', 'reg_date' => '2026-01-01',
    'trans_pers' => 'Jane', 'trans_date' => '2026-01-01', 'trType' => 'transfer', 'validated' => 1, 'validatedDate' => '2026-01-01',
    'domain_card_id' => '1', 'domain_card_cvc' => '123', 'additionalfields' => [],
    // login
    'clID' => 'registrar', 'pw' => 'L0gin-Pw', 'prefix' => 'test',
];

// Keys a backend reads in a different shape, by backend or backend::command.
$hostAttr = ['nss' => [['hostName' => 'ns1.example.test', 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1'],
    ['hostName' => 'ns2.example.test']]];
$overrides = [
    'BeEpp' => ['contacts' => ['billing' => 'C-2', 'tech' => 'C-3'], 'contacttype' => 'tech',
        'beType' => 'licensee', 'lang' => 'nl', 'status' => 'clientTransferProhibited',
        'pubKey_1' => 'AQID', 'pubKey_2' => 'BAUG'],
    'SkEpp::contactCreate' => ['legalForm' => 'CORP', 'corpIdent' => '12345678'],
    'EeEpp' => $hostAttr, 'EuEpp' => $hostAttr, 'FiEpp' => $hostAttr, 'GeEpp' => $hostAttr,
    'HrEpp' => $hostAttr, 'ItEpp' => $hostAttr, 'LvEpp' => $hostAttr,
    'NoEpp' => ['no_contype' => 'organization'],
    'RoEpp' => ['person_type' => 'p'],
    'RsEpp::domainUpdateStatus' => ['status' => 'clientUpdateProhibited'],
    'contactCheck' => ['contact' => ['C-1', 'C-2']],
];

// Extra runs that reach branches the default parameters skip.
$variants = [
    'domainTransfer'      => [['op' => 'query'], ['op' => 'approve'], ['op' => 'reject'], ['op' => 'cancel']],
    'contactTransfer'     => [['op' => 'query'], ['op' => 'approve'], ['op' => 'reject'], ['op' => 'cancel']],
    'domainUpdateStatus'  => [['command' => 'rem']],
    'contactUpdateStatus' => [['command' => 'rem']],
    'hostUpdateStatus'    => [['command' => 'rem']],
    'NoEpp::contactCreate' => [['no_contype' => 'role']],
];

// ---------------------------------------------------------------------------
// Transports.

$curlBackends = ['GrEpp', 'ItEpp', 'PlEpp'];
$http = null;

/** Starts the fake registry over HTTP; returns [url, log file]. */
function startHttp(): array
{
    global $http;
    if ($http !== null) {
        return $http;
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $log = tempnam(sys_get_temp_dir(), 'fake-registry');
    $process = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fake-registry.php'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes, null, ['FAKE_REGISTRY_LOG' => $log] + getenv()
    );
    register_shutdown_function(static function () use ($process, $log): void {
        proc_terminate($process);
        @unlink($log);
    });
    for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(50000);
    }

    return $http = ["http://127.0.0.1:{$port}/", $log];
}

function setProperty(object $object, string $name, mixed $value): void
{
    $property = new ReflectionProperty($object, $name);
    $property->setValue($object, $value);
}

function getProperty(object $object, string $name): mixed
{
    return (new ReflectionProperty($object, $name))->getValue($object);
}

/**
 * A connected backend whose registry answers with $code.
 * Returns [client, function that returns the requests sent so far].
 */
function connect(string $class, int $code, bool $loggedIn): array
{
    global $curlBackends;
    $short = substr(strrchr($class, '\\'), 1);
    $epp = new $class();
    if (in_array($short, $curlBackends, true)) {
        [$url, $log] = startHttp();
        file_put_contents($log, '');
        $epp->connect(['host' => $url, 'port' => parse_url($url, PHP_URL_PORT), 'timeout' => 5,
            'verify_peer' => false, 'verify_peer_name' => false, 'cafile' => '', 'local_cert' => '',
            'local_pk' => '', 'passphrase' => '']);
        curl_setopt(getProperty($epp, 'ch'), CURLOPT_HTTPHEADER,
            ['Content-Type: text/xml; charset=utf-8', "X-Fake-Code: {$code}"]);
        $requests = static fn (): array => array_map('base64_decode', array_filter(explode("\n", (string) file_get_contents($log))));
    } else {
        FakeRegistryStream::$code = $code;
        setProperty($epp, 'resource', FakeRegistryStream::open());
        $requests = static fn (): array => FakeRegistryStream::$requests;
    }
    setProperty($epp, 'isLoggedIn', $loggedIn);
    setProperty($epp, 'prefix', 'test');

    return [$epp, $requests];
}

function call(Epp $epp, string $method, array $params): mixed
{
    $reflection = new ReflectionMethod($epp, $method);

    return $reflection->getNumberOfParameters() === 0 ? $epp->$method() : $epp->$method($params);
}

/** Problems with a request the client sent, or ''. */
function requestProblem(string $xml): string
{
    $doc = new DOMDocument();
    if (trim($xml) === '') {
        return 'request is empty';
    }
    if (!@$doc->loadXML($xml)) {
        $error = libxml_get_last_error();
        libxml_clear_errors();
        return 'request is not well-formed XML: ' . trim($error ? $error->message : '?') . "\n" . $xml;
    }
    // .ee and .pl use their registry's own EPP namespace.
    $namespaces = [FAKE_EPP_NS, 'https://epp.tld.ee/schema/epp-ee-1.0.xsd', 'http://www.dns.pl/nask-epp-schema/epp-2.1'];
    if ($doc->documentElement->localName !== 'epp' || !in_array($doc->documentElement->namespaceURI, $namespaces, true)) {
        return 'request root is not an EPP <epp> element: {' . $doc->documentElement->namespaceURI . '}' . $doc->documentElement->localName;
    }

    return '';
}

// ---------------------------------------------------------------------------
// The matrix.

$commands = array_values(array_filter(
    array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(EppRegistryInterface::class))->getMethods()),
    static fn (string $name): bool => !in_array($name, ['connect', 'readResponse', 'writeRequest', 'disconnect'], true)
));

$factory = new ReflectionClass(EppRegistryFactory::class);
$codes = [];
preg_match_all("/case '([A-Z]+)'/", (string) file_get_contents($factory->getFileName()), $codes);
$registries = array_merge($codes[1], ['GENERIC']);
$only = array_slice($argv, 1);
$unsupported = [];

foreach ($registries as $registry) {
    $class = get_class(EppRegistryFactory::create($registry));
    $short = substr(strrchr($class, '\\'), 1);
    if ($only && !in_array($short, $only, true)) {
        continue;
    }

    foreach ($commands as $command) {
        $runs = array_merge([[]], $variants[$command] ?? [], $variants["{$short}::{$command}"] ?? []);
        $base = ($overrides["{$short}::{$command}"] ?? []) + ($overrides[$short] ?? []) + ($overrides[$command] ?? []) + $params;
        foreach ($runs as $variant) {
            $p = $variant + $base;
            $label = "{$short}::{$command}" . ($variant ? ' ' . json_encode($variant) : '');
            if ($command === 'rawXml') {
                $p['xml'] = '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="' . FAKE_EPP_NS . '"><command><info>'
                    . '<domain:info xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"><domain:name>example.test</domain:name></domain:info>'
                    . '</info><clTRID>raw-1</clTRID></command></epp>';
            }

            // 1. Before login: 2002, nothing sent. login itself is exempt.
            if ($command !== 'login' && !$variant) {
                [$epp, $requests] = connect($class, 1000, false);
                $diagnostics = [];
                $result = call($epp, $command, $p);
                check(is_array($result) && ($result['code'] ?? null) === 2002 && $requests() === [],
                    "{$label} before login returns 2002 without sending", var_export($result, true));
            }

            // 2. Success: well-formed request, parsed answer, no warnings.
            [$epp, $requests] = connect($class, 1000, true);
            $diagnostics = [];
            try {
                $result = call($epp, $command, $p);
            } catch (Throwable $e) {
                $result = $e;
            }
            $sent = $requests();
            if ($result instanceof EppException && preg_match('/not (supported|implemented)/i', $result->getMessage())) {
                // The registry has no such command: the backend refuses it locally.
                $unsupported[] = $label;
                check($sent === [], "{$label} (unsupported) sends nothing");
                continue;
            }
            if ($variant && is_array($result) && isset($result['error']) && !isset($result['code']) && $sent === []) {
                // This registry does not allow this variant (e.g. transfer op=query) and says so locally.
                $unsupported[] = $label;
                continue;
            }
            check(!($result instanceof Throwable), "{$label} does not throw",
                $result instanceof Throwable ? get_class($result) . ': ' . $result->getMessage() . ' at ' . basename($result->getFile()) . ':' . $result->getLine() : '');
            check($sent !== [], "{$label} sends a request");
            foreach ($sent as $xml) {
                $problem = requestProblem($xml);
                check($problem === '', "{$label} sends well-formed EPP", $problem);
            }
            if ($command === 'hello') {
                check(is_string($result) && str_contains($result, '<greeting>'), "{$label} returns the greeting", var_export($result, true));
            } elseif (!($result instanceof Throwable)) {
                $expected = ['logout' => 1500, 'pollReq' => 1301][$command] ?? 1000;
                check(is_array($result) && !isset($result['error']) && ($result['code'] ?? null) === $expected,
                    "{$label} returns code {$expected}", var_export($result, true));
            }
            // The info commands return what the registry answered.
            $fields = ['domainInfo' => ['name' => 'example.test', 'exDate' => '2027-01-01T00:00:00Z'],
                'hostInfo' => ['name' => 'ns1.example.test'], 'contactInfo' => ['id' => 'C-1']][$command] ?? [];
            foreach ($fields as $field => $value) {
                if (is_array($result) && !isset($result['error'])) {
                    check(($result[$field] ?? null) === $value, "{$label} returns {$field} {$value}", var_export($result[$field] ?? null, true));
                }
            }
            check($diagnostics === [], "{$label} raises no PHP warnings", implode("\n", array_unique($diagnostics)));

            // 3. Registry error: message and code come back.
            if (!$variant && $command !== 'hello') {
                [$epp, $requests] = connect($class, 2303, true);
                $diagnostics = [];
                try {
                    $result = call($epp, $command, $p);
                } catch (Throwable $e) {
                    $result = $e;
                }
                check(is_array($result) && isset($result['error']) && ($result['code'] ?? null) === 2303,
                    "{$label} returns the registry error code 2303",
                    $result instanceof Throwable ? get_class($result) . ': ' . $result->getMessage() : var_export($result, true));
            }
        }
    }
}

restore_error_handler();
echo "{$passes} passed, {$failures} failed (" . count($unsupported) . " commands a backend does not support were checked to send nothing)\n";
exit($failures === 0 ? 0 : 1);
