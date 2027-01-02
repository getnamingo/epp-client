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
 * Checks the public client API that is not an EPP command: the factory,
 * connect(), framing, disconnect(), login options, logging and RRIClient.
 *
 * Run: php tests/client.php
 *
 * No registry or PHPUnit is needed; socket pairs and an in-memory stream
 * play the registry.
 */

namespace Psr\Log {
    // psr/log is optional (see composer.json "suggest"); declare it when absent.
    if (!interface_exists(LoggerInterface::class)) {
        interface LoggerInterface
        {
            public function info(string|\Stringable $message, array $context = []): void;
        }
    }
}

namespace {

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
use Pinga\Tembo\Registries\GenericEpp;
use Pinga\Tembo\RRIClient;

$failures = 0;
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . "  {$name}\n";
    $failures += $ok ? 0 : 1;
}

function setProperty(object $object, string $name, mixed $value): void
{
    (new ReflectionProperty($object, $name))->setValue($object, $value);
}

function getProperty(object $object, string $name): mixed
{
    return (new ReflectionProperty($object, $name))->getValue($object);
}

/** A client wired to the in-memory fake registry. */
function fakeClient(bool $loggedIn = true): GenericEpp
{
    $epp = new GenericEpp();
    setProperty($epp, 'resource', FakeRegistryStream::open());
    setProperty($epp, 'isLoggedIn', $loggedIn);
    FakeRegistryStream::$code = 1000;

    return $epp;
}

class MemoryLogger implements Psr\Log\LoggerInterface
{
    public array $lines = [];

    public function info(string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = (string) $message;
    }
}

// --- EppRegistryFactory ----------------------------------------------------

preg_match_all("/case '([A-Z]+)'/", (string) file_get_contents(__DIR__ . '/../src/EppRegistryFactory.php'), $codes);
$classes = [];
foreach ($codes[1] as $code) {
    $epp = EppRegistryFactory::create($code);
    $classes[] = get_class($epp);
    if (!($epp instanceof EppRegistryInterface)) {
        check(false, "factory backend {$code} implements EppRegistryInterface");
    }
}
check(count($codes[1]) === 23 && count(array_unique($classes)) === 23, 'factory creates 23 distinct backends');
check(EppRegistryFactory::create('NOPE') instanceof GenericEpp, 'factory falls back to GenericEpp');
check(EppRegistryFactory::create('EU') instanceof Pinga\Tembo\Registries\EuEpp, 'factory maps EU to EuEpp');

// --- connect() ---------------------------------------------------------------

$connect = ['host' => '127.0.0.1', 'port' => 1, 'timeout' => 2, 'tls' => '1.2', 'bind' => false, 'bindip' => '',
    'verify_peer' => false, 'verify_peer_name' => false, 'cafile' => '', 'local_cert' => '', 'local_pk' => '',
    'passphrase' => '', 'allow_self_signed' => true];
try {
    (new GenericEpp())->connect(['tls' => '1.0'] + $connect);
    check(false, 'connect rejects TLS 1.0');
} catch (EppException $e) {
    check($e->getMessage() === 'Invalid TLS version specified.', 'connect rejects TLS 1.0');
}
$closed = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($closed, false), ':'), 1);
fclose($closed); // nothing listens on $port now
try {
    @(new GenericEpp())->connect(['port' => $port] + $connect);
    check(false, 'connect to a closed port throws');
} catch (EppException $e) {
    check(str_starts_with($e->getMessage(), "Cannot connect to server '127.0.0.1': ") && strlen($e->getMessage()) > 37,
        'connect to a closed port throws with the reason');
}

// --- framing: writeRequest() / readResponse() -------------------------------

[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$epp = new GenericEpp();
setProperty($epp, 'resource', $client);
$reply = fakeResult(1000, 'OK');
fwrite($server, pack('N', strlen($reply) + 4) . $reply);
$r = $epp->writeRequest('<epp/>');
check(fread($server, 10) === pack('N', 10) . '<epp/>', 'writeRequest sends a length header that counts itself');
check($r instanceof SimpleXMLElement && (int) $r->response->result['code'] === 1000, 'writeRequest returns the parsed answer');

fwrite($server, pack('N', strlen($reply) + 4) . $reply);
check(str_contains($epp->readResponse(), '<result code="1000">'), 'readResponse returns one frame');

fwrite($server, "\0\0");
fclose($server);
try {
    $epp->readResponse();
    check(false, 'readResponse throws on a short header');
} catch (EppException $e) {
    check($e->getMessage() === 'Failed to read header from the connection.', 'readResponse throws on a short header');
}

[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
setProperty($epp, 'resource', $client);
fwrite($server, pack('N', 13) . 'not xml!!');
try {
    $epp->writeRequest('<epp/>');
    check(false, 'writeRequest throws on an answer that is not XML');
} catch (EppException $e) {
    check($e->getMessage() === 'Error parsing the XML response.', 'writeRequest throws on an answer that is not XML');
}

// --- disconnect() and __call() ----------------------------------------------

$epp->disconnect();
check(getProperty($epp, 'resource') === null && !is_resource($client), 'disconnect closes the connection');
try {
    $epp->noSuchCommand();
    check(false, 'an unknown method throws');
} catch (\Exception $e) {
    check($e->getMessage() === 'Call to undefined method Epp::noSuchCommand().', 'an unknown method throws');
}
foreach (['GrEpp', 'ItEpp', 'PlEpp'] as $short) {
    $class = "Pinga\\Tembo\\Registries\\{$short}";
    check((new $class())->disconnect() === true, "{$short}::disconnect without a connection returns true");
}

// --- login / logout / hello ---------------------------------------------------

$epp = fakeClient(false);
$result = $epp->login(['clID' => 'registrar', 'pw' => 'p<w&d', 'newpw' => 'n3w', 'prefix' => 'abc']);
$login = simplexml_load_string(FakeRegistryStream::$requests[0]);
check($result['code'] === 1000 && getProperty($epp, 'isLoggedIn') === true, 'login with 1000 logs in');
check(getProperty($epp, 'prefix') === 'abc', 'login keeps the clTRID prefix');
check((string) $login->command->login->clID === 'registrar' && (string) $login->command->login->pw === 'p<w&d'
    && (string) $login->command->login->newPW === 'n3w', 'login sends clID, pw and newPW');
check(str_contains(FakeRegistryStream::$requests[0], '<pw><![CDATA[p<w&d]]></pw>'), 'login sends pw as CDATA');
check(str_starts_with((string) $login->command->clTRID, 'abc-login-'), 'login clTRID uses the prefix');
$svcs = $login->command->login->svcs;
check(count($svcs->objURI) === 3 && (string) $svcs->svcExtension->extURI[0] === 'urn:ietf:params:xml:ns:secDNS-1.1',
    'login announces the default objects and extensions');

$epp = fakeClient(false);
$epp->setLoginObjects(['urn:ietf:params:xml:ns:domain-1.0']);
$epp->setLoginExtensions([]);
$epp->login(['clID' => 'registrar', 'pw' => 'pw']);
$svcs = simplexml_load_string(FakeRegistryStream::$requests[0])->command->login->svcs;
check(count($svcs->objURI) === 1 && !isset($svcs->svcExtension), 'setLoginObjects and setLoginExtensions change login');
check(!str_contains(FakeRegistryStream::$requests[0], '<newPW>'), 'login without newpw sends no newPW');

$epp = fakeClient(false);
FakeRegistryStream::$code = 2200;
$result = $epp->login(['clID' => 'registrar', 'pw' => 'bad']);
check(($result['code'] ?? null) === 2200 && isset($result['error']) && !getProperty($epp, 'isLoggedIn'),
    'login failure returns 2200 and stays logged out');

$epp = fakeClient();
$result = $epp->logout();
check($result['code'] === 1500 && getProperty($epp, 'isLoggedIn') === false, 'logout with 1500 logs out');
check($epp->logout()['code'] === 2002, 'logout when logged out returns 2002');
check(str_contains((string) fakeClient()->hello(), '<svID>Fake Registry</svID>'), 'hello returns the greeting');

// --- extensions -----------------------------------------------------------------

$epp = fakeClient();
$epp->domainCreate(['domainname' => 'example.test', 'period' => 1, 'registrant' => 'C-1', 'authInfoPw' => 'pw',
    'contacts' => [], 'extensions' => ['<x:ext xmlns:x="urn:example:ext"/>']]);
$create = simplexml_load_string(FakeRegistryStream::$requests[0]);
check(isset($create->command->extension) && count($create->command->extension->children('urn:example:ext')) === 1,
    'extensions are added to the command');

// --- logging --------------------------------------------------------------------

$epp = fakeClient(false);
$logger = new MemoryLogger();
try {
    $epp->setLogger($logger);
    $epp->login(['clID' => 'registrar', 'pw' => 'Very-Secret']);
    $log = implode("\n", $logger->lines);
    check(count($logger->lines) === 4, 'setLogger logs the request and the answer to the logger');
    check(str_contains($log, '**********') && !str_contains($log, 'Very-Secret'), 'the logged login hides the password');
} catch (\TypeError $e) {
    check(false, 'setLogger accepts a PSR-3 logger: ' . $e->getMessage());
}

$common = new MemoryLogger();
$request = new MemoryLogger();
$response = new MemoryLogger();
try {
    $epp = fakeClient();
    $epp->setLoggers($common, $request, $response);
    $epp->hello();
    check(count($common->lines) === 2 && count($request->lines) === 1 && count($response->lines) === 1
        && str_contains($request->lines[0], '<hello') && str_contains($response->lines[0], '<greeting>'),
        'setLoggers splits requests and answers');
    $epp->disableLogging();
    $epp->hello();
    check(count($common->lines) === 2, 'disableLogging stops logging');
} catch (\TypeError $e) {
    check(false, 'setLoggers accepts PSR-3 loggers: ' . $e->getMessage());
}

$epp = new GenericEpp();
$dir = sys_get_temp_dir() . '/tembo-log-' . bin2hex(random_bytes(4));
$epp->setLogPath($dir . '/');
check(getProperty($epp, 'logPath') === $dir && getProperty($epp, 'loggingEnabled') === true, 'setLogPath sets the path and enables logging');
$epp->_request_log('<x/>'); // without Monolog nothing is written and nothing fails
check(!is_dir($dir) || class_exists(\Monolog\Logger::class), 'setLogPath without Monolog writes no files');

// --- RRIClient ------------------------------------------------------------------

[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$answer = "RESULT: success\nSTID: 123\n";
fwrite($server, pack('N', strlen($answer)) . $answer);
$rri = new RRIClient();
check($rri->RRI_SendAndRead($client, "version: 5.0\naction: LOGIN\n") === $answer, 'RRI_SendAndRead returns the answer');
$order = "version: 5.0\naction: LOGIN\n";
check(fread($server, 4 + strlen($order)) === pack('N', strlen($order)) . $order, 'RRI_SendAndRead frames the order (length excludes the header)');

// --- RNIDS / RSreg --------------------------------------------------------
$rs = EppRegistryFactory::create('RS');
check($rs instanceof Pinga\Tembo\Registries\RsEpp, 'factory maps RS to RsEpp');
FakeRegistryStream::$code = 1000;
setProperty($rs, 'resource', FakeRegistryStream::open());
setProperty($rs, 'helloOnConnect', true);
check(str_contains($rs->readResponse(), '<greeting>') && count(FakeRegistryStream::$requests) === 1,
    'RS test greeting sends hello once');
$rs->login(['clID' => 'example', 'pw' => 'test-only']);
$svcs = simplexml_load_string(FakeRegistryStream::$requests[1])->command->login->svcs;
check(count($svcs->objURI) === 3 && count($svcs->svcExtension->extURI) === 1
    && (string)$svcs->svcExtension->extURI === 'http://www.rnids.rs/epp/xml/rnids-1.0', 'RS login advertises RNIDS');
$lastRs = static function (): SimpleXMLElement {
    $requests = FakeRegistryStream::$requests;
    return simplexml_load_string(end($requests))->command;
};
$contactUri = 'http://www.rnids.rs/epp/xml/contact-rnids-ext-1.0';
$domainUri = 'http://www.rnids.rs/epp/xml/domain-rnids-ext-1.0';
$domainNs = 'urn:ietf:params:xml:ns:domain-1.0';
$secNs = 'urn:ietf:params:xml:ns:secDNS-1.1';
$contact = ['id' => 'RS-1', 'type' => 'loc', 'firstname' => 'Jana', 'lastname' => 'Ivić', 'address1' => 'A & B',
    'city' => 'Beograd', 'country' => 'RS', 'email' => 'jana@example.test', 'ident' => 'x<&1', 'identKind' => 'passport',
    'identDescription' => 'Test & test', 'isLegalEntity' => false];
$before = count(FakeRegistryStream::$requests);
check(isset($rs->contactCreate($contact)['error']) && count(FakeRegistryStream::$requests) === $before,
    'RS contact creation requires a voice number');
$created = $rs->contactCreate($contact + ['fullphonenumber' => '+381.11111111', 'companyname' => '']);
$cmd = $lastRs();
$ext = $cmd->extension->children($contactUri)->{'contact-ext'};
check(($created['id'] ?? '') === 'RS-1' && (string)$ext->ident === 'x<&1'
    && (string)$ext->identDescription === 'Test & test' && (string)$ext->isLegalEntity === 'false'
    && (string)$ext->identKind === 'passport', 'RS contact identifiers and false survive serialization');
$contactNs = 'urn:ietf:params:xml:ns:contact-1.0';
check(!isset($cmd->create->children($contactNs)->create->postalInfo->org), 'RS skips empty organization on create');
foreach ([
    'clear only' => [['companyname' => ''], ''],
    'clear with email' => [['companyname' => '', 'email' => 'new@example.test'], ''],
    'omitted' => [['email' => 'new@example.test'], null],
    'null' => [['companyname' => null, 'email' => 'new@example.test'], null],
    'replacement' => [['companyname' => 'A & B'], 'A & B'],
] as $case => [$fields, $expectedOrg]) {
    $before = count(FakeRegistryStream::$requests);
    $updated = $rs->contactUpdate(['id' => 'RS-1', 'type' => 'loc'] + $fields);
    $chg = $lastRs()->update->children($contactNs)->update->chg;
    $org = $chg->postalInfo->org ?? null;
    check(($updated['code'] ?? null) === 1000 && count(FakeRegistryStream::$requests) === $before + 1
        && ($expectedOrg === null ? $org === null : ($org !== null && (string)$org === $expectedOrg
            && (string)$chg->postalInfo->attributes()->type === 'loc'))
        && (!isset($fields['email']) || (string)$chg->email === $fields['email']),
        "RS contact update organization: $case");
}
$rs->contactUpdate(['id' => 'RS-1', 'vatNo' => '', 'isLegalEntity' => true]);
$cmd = $lastRs();
$ext = $cmd->extension->children($contactUri)->{'contact-ext'};
check(isset($ext->vatNo) && (string)$ext->vatNo === '' && !isset($ext->ident)
    && !isset($cmd->update->children('urn:ietf:params:xml:ns:contact-1.0')->update->chg),
    'RS extension-only contact update preserves omissions and sends explicit clears');

$registration = ['domainname' => 'example.rs', 'period' => 1, 'registrant' => 'RS-1',
    'contacts' => ['admin' => 'RS-2', 'tech' => 'RS-3'], 'operationMode' => 'normal', 'notifyAdmin' => false,
    'nss' => ['ns1.example.test', ['hostName' => 'ns2.example.rs', 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1']]];
$before = count(FakeRegistryStream::$requests);
check(isset($rs->domainCreate(['contacts' => ['admin' => 'RS-1']] + $registration)['error'])
    && count(FakeRegistryStream::$requests) === $before, 'RS requires a tech contact');
$created = $rs->domainCreateDNSSEC($registration + ['dnssec_records' => 1, 'keyTag_1' => 123,
    'alg_1' => 13, 'digestType_1' => 2, 'digest_1' => str_repeat('AB', 32)]);
$cmd = $lastRs();
$ns = $cmd->create->children($domainNs)->create->ns;
$ext = $cmd->extension->children($domainUri)->{'domain-ext'};
check(($created['name'] ?? '') === 'example.rs' && count($ns->hostAttr) === 2 && !isset($ns->hostObj)
    && (string)$ns->hostAttr[1]->hostAddr[1]->attributes()->ip === 'v6', 'RS registration uses consistent hostAttr for glue');
check(count($cmd->extension) === 1 && (string)$ext->operationMode === 'normal' && (string)$ext->notifyAdmin === 'false'
    && (int)$cmd->extension->children($secNs)->create->dsData->keyTag === 123, 'RS policy and secDNS share one extension');
$rs->domainUpdateExtension(['domainname' => 'example.rs', 'operationMode' => 'secure', 'isWhoisPrivacy' => false]);
$ext = $lastRs()->extension->children($domainUri)->{'domain-ext'};
check((string)$ext->operationMode === 'secure' && (string)$ext->isWhoisPrivacy === 'false', 'RS secure mode and privacy update');
$rs->domainUpdateDNSSEC(['domainname' => 'example.rs', 'command' => 'removeAll']);
check((string)$lastRs()->extension->children($secNs)->update->rem->all === 'true', 'RS removes all DS records explicitly');
$before = count(FakeRegistryStream::$requests);
check(isset($rs->domainUpdateNS(['domainname' => 'example.rs', 'nss' => []])['error'])
    && count(FakeRegistryStream::$requests) === $before, 'RS rejects implicit delegation removal');
$rs->domainUpdateNS(['domainname' => 'example.rs', 'nss' => ['ns1.example.test', ['hostName' => 'ns3.example.rs', 'ipv4' => '192.0.2.3']]]);
$update = $lastRs()->update->children($domainNs)->update;
check((string)$update->add->ns->hostAttr->hostName === 'ns3.example.rs'
    && (string)$update->rem->ns->hostObj === 'ns2.example.test', 'RS updates just the changed nameservers');
$rs->domainTransfer(['domainname' => 'example.rs', 'op' => 'approve', 'authInfoPw' => 'code&$1']);
$cmd = $lastRs();
check((string)$cmd->transfer['op'] === 'approve' && (string)$cmd->transfer->children($domainNs)->transfer->authInfo->pw === 'code&$1',
    'RS approval carries the transfer code');

$rsReply = new class extends Pinga\Tembo\Registries\RsEpp {
    public string $body = '';
    public function writeRequest($xml) { return simplexml_load_string(fakeResult(1000, 'OK', $this->body)); }
};
setProperty($rsReply, 'isLoggedIn', true);
$rsReply->body = '<resData><d:infData xmlns:d="' . $domainNs . '"><d:name>example.rs</d:name><d:ns>'
    . '<d:hostAttr><d:hostName>ns1.example.rs</d:hostName><d:hostAddr ip="v4">192.0.2.1</d:hostAddr></d:hostAttr>'
    . '</d:ns></d:infData></resData><extension><r:domain-ext xmlns:r="' . $domainUri . '">'
    . '<r:isDomainVerified>1</r:isDomainVerified><r:isWhoisPrivacy>0</r:isWhoisPrivacy></r:domain-ext></extension>';
$info = $rsReply->domainInfo(['domainname' => 'example.rs']);
check(($info['isDomainVerified'] ?? null) === true && ($info['isWhoisPrivacy'] ?? null) === false
    && ($info['ns'][1] ?? '') === 'ns1.example.rs' && ($info['nss'][0]['ipv4'][0] ?? '') === '192.0.2.1',
    'RS parses domain verification, privacy and glue independent of namespace prefix');
$rsReply->body = '<resData><c:infData xmlns:c="urn:ietf:params:xml:ns:contact-1.0"><c:id>RS-1</c:id></c:infData></resData>'
    . '<extension><x:contact-ext xmlns:x="' . $contactUri . '"><x:vatNo>123</x:vatNo><x:isLegalEntity>true</x:isLegalEntity>'
    . '</x:contact-ext></extension>';
$info = $rsReply->contactInfo(['contact' => 'RS-1']);
check(($info['isLegalEntity'] ?? false) && ($info['vatNo'] ?? '') === '123', 'RS parses legal entity and VAT fields');
$rsReply->body = '';
check(($rsReply->domainTransfer(['domainname' => 'example.rs', 'op' => 'cancel'])['code'] ?? null) === 1000,
    'RS cancellation accepts a result without trnData');

exit($failures === 0 ? 0 : 1);
}
