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
 * Transport and encoding scenarios: how the EPP and RRI clients behave when
 * the connection splits, stalls, truncates or corrupts frames, and when
 * values contain XML or regex metacharacters.
 *
 * Run: php tests/transport.php
 *
 * No registry or PHPUnit is needed. A check marked as a known bug (XFAIL)
 * documents a bug that is not fixed yet: it does not fail the run, and
 * reports XPASS once the bug is fixed.
 */

error_reporting(E_ALL);
libxml_use_internal_errors(true);
// A client stuck on a stalled connection must fail the run, not hang it.
// set_time_limit() counts CPU time only, so add a wall-clock alarm where
// pcntl is available (Linux, macOS).
set_time_limit(120);
if (function_exists('pcntl_alarm')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGALRM, static function (): void {
        echo "FAIL  timed out: a read or write never returned\n";
        exit(1);
    });
    pcntl_alarm(120);
}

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

use Pinga\Tembo\Exception\EppException;
use Pinga\Tembo\Registries\GenericEpp;
use Pinga\Tembo\Registries\NoEpp;
use Pinga\Tembo\RRIClient;

$failures = 0;
function check(bool $ok, string $name, bool $knownBug = false): void
{
    global $failures;
    if ($knownBug) {
        echo ($ok ? 'XPASS' : 'XFAIL') . " {$name}" . ($ok ? ' (fixed: drop the known-bug mark)' : '') . "\n";
        $failures += $ok ? 1 : 0;
        return;
    }
    echo ($ok ? 'PASS' : 'FAIL') . "  {$name}\n";
    $failures += $ok ? 0 : 1;
}

/**
 * A connection whose behaviour the test scripts: what the peer sends, how
 * much one read returns, how much may be written, and whether it closes.
 */
class ScriptedStream
{
    public $context;
    public static string $incoming = '';
    public static int $chunk = 8192;
    public static ?int $writable = null; // bytes accepted before writes stall
    public static bool $closed = false;  // EOF once $incoming is drained
    public static string $outgoing = '';

    public static function open(string $incoming, int $chunk = 8192, ?int $writable = null, bool $closed = true)
    {
        if (!in_array('scripted', stream_get_wrappers(), true)) {
            stream_wrapper_register('scripted', self::class);
        }
        [self::$incoming, self::$chunk, self::$writable, self::$closed, self::$outgoing] = [$incoming, $chunk, $writable, $closed, ''];

        return fopen('scripted://peer', 'r+');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $data = substr(self::$incoming, 0, min($count, self::$chunk));
        self::$incoming = (string) substr(self::$incoming, strlen($data));

        return $data;
    }

    public function stream_write(string $data): int
    {
        $n = self::$writable === null ? strlen($data) : min(strlen($data), self::$writable);
        if (self::$writable !== null) {
            self::$writable -= $n;
        }
        self::$outgoing .= substr($data, 0, $n);

        return $n;
    }

    public function stream_eof(): bool
    {
        return self::$closed && self::$incoming === '';
    }

    public function stream_stat(): array
    {
        return [];
    }
}

function eppFrame(string $xml): string
{
    return pack('N', strlen($xml) + 4) . $xml;
}

function client($resource): GenericEpp
{
    $epp = new GenericEpp();
    (new ReflectionProperty($epp, 'resource'))->setValue($epp, $resource);
    (new ReflectionProperty($epp, 'isLoggedIn'))->setValue($epp, true);
    (new ReflectionProperty($epp, 'prefix'))->setValue($epp, 'test');

    return $epp;
}

/** A domain:check answer of about $bytes bytes. */
function bigCheckAnswer(int $bytes): string
{
    $cds = '';
    for ($i = 0; strlen($cds) < $bytes; $i++) {
        $cds .= '<domain:cd><domain:name avail="1">' . str_pad("d{$i}-", 63, 'x') . '.example</domain:name></domain:cd>';
    }
    $data = '<resData><domain:chkData xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">' . $cds . '</domain:chkData></resData>';

    return fakeResult(1000, 'Command completed successfully', $data);
}

function throwsEpp(callable $fn, string $contains = ''): bool
{
    try {
        $fn();
    } catch (EppException $e) {
        return $contains === '' || str_contains($e->getMessage(), $contains);
    } catch (Throwable $e) {
        return false; // e.g. a ValueError, which the commands' catch (\Exception) would not stop
    }

    return false;
}

// --- EPP: responses split across reads ---------------------------------------

$big = bigCheckAnswer(100 * 1024);
$small = fakeResult(1000, 'second');
foreach ([8192 => 'in 8 KB reads (TLS records)', 1000 => 'in 1000-byte reads', 1 => 'one byte per read'] as $chunk => $how) {
    $epp = client(ScriptedStream::open(eppFrame($big) . eppFrame($small), $chunk));
    $first = $epp->readResponse();
    $second = $epp->readResponse();
    check(str_replace("\n", '', $first) === $big && str_contains($second, '<msg>second</msg>'),
        "a 100 KB response read {$how} arrives whole and the next stays in sync");
}

$epp = client(ScriptedStream::open(eppFrame($big) . eppFrame(fakeResult(1000, 'next')), 8192));
$names = [];
for ($i = 0; $i < 1300; $i++) {
    $names[] = "n{$i}.example";
}
$result = $epp->domainCheck(['domains' => $names]);
check(!isset($result['error']) && count($result['domains']) === substr_count($big, '<domain:cd>'), 'domainCheck parses an answer larger than one TLS record');
check(($epp->hello()) !== null && str_contains(ScriptedStream::$outgoing, '<hello'), 'the session goes on after a large answer');

// --- EPP: corrupt and truncated frames -----------------------------------------

foreach ([0 => 'zero', 3 => 'below 4', 4 => 'an empty body'] as $length => $what) {
    $epp = client(ScriptedStream::open(pack('N', $length) . 'xxxx'));
    check(throwsEpp(fn () => $epp->readResponse(), 'Invalid response length'), "a length header of {$what} is rejected");
}
$epp = client(ScriptedStream::open(pack('N', 0x7FFFFFF0) . 'xxxx'));
check(throwsEpp(fn () => $epp->readResponse(), 'Invalid response length'), 'a 2 GB length header is rejected without allocating it');

$epp = client(ScriptedStream::open(substr(eppFrame($big), 0, 5000)));
check(throwsEpp(fn () => $epp->readResponse(), 'Connection closed or timed out after 4996 of'), 'a response cut off by EOF throws instead of returning part of it');

$result = client(ScriptedStream::open(substr(eppFrame($big), 0, 5000)))->domainCheck(['domains' => ['a.example']]);
check(isset($result['error']) && !isset($result['code']), 'a command whose answer is cut off returns an error');

// A failed frame invalidates the session; no further command may be sent.
$epp = client(ScriptedStream::open(pack('N', 3) . 'xxxx'));
check(throwsEpp(fn () => $epp->readResponse(), 'Invalid response length'), 'invalid frame is refused');
$sent = ScriptedStream::$outgoing;
$result = $epp->domainCheck(['domains' => ['a.example']]);
check(($result['code'] ?? null) === 2002 && ScriptedStream::$outgoing === $sent
    && (new ReflectionProperty($epp, 'resource'))->getValue($epp) === null,
    'broken frame closes the connection and prevents further commands');
$epp->disconnect();
$epp->disconnect();
check(throwsEpp(fn () => $epp->writeRequest('<epp/>'), 'Not connected'), 'disconnect is idempotent and direct writes require a connection');

$epp = client(ScriptedStream::open(eppFrame(fakeResult(2500, 'Server closing'))));
$result = $epp->domainInfo(['domainname' => 'a.example']);
check(($result['code'] ?? null) === 2500 && ($epp->domainCheck(['domains' => ['a.example']])['code'] ?? null) === 2002,
    'server-closing error preserves the registry code and invalidates the session');

// --- Huge responses: must neither crash the client nor exhaust its memory -----

/** Bytes of memory a call adds at its peak. */
function peakGrowth(callable $fn): int
{
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $fn();

    return memory_get_peak_usage() - $before;
}

$huge = bigCheckAnswer(10 * 1024 * 1024);
$epp = client(ScriptedStream::open(eppFrame($huge) . eppFrame($small), 8192));
$got = null;
$growth = peakGrowth(function () use ($epp, &$got): void {
    $got = $epp->readResponse();
});
check(strlen(str_replace("\n", '', $got)) === strlen($huge) && str_contains($epp->readResponse(), '<msg>second</msg>'),
    'a 10 MB response arrives whole and the next stays in sync');
check($growth < 64 * 1024 * 1024, 'a 10 MB response needs well under the default 128 MB memory_limit (' . intdiv($growth, 1024 * 1024) . ' MB)');
unset($got, $huge);

$epp = client(ScriptedStream::open(eppFrame(bigCheckAnswer(10 * 1024 * 1024)), 8192));
$result = null;
$growth = peakGrowth(function () use ($epp, &$result): void {
    $result = $epp->domainCheck(['domains' => ['a.example']]);
});
check(!isset($result['error']) && count($result['domains']) > 80000, 'domainCheck parses a 10 MB answer (' . count($result['domains'] ?? []) . ' names)');
check($growth < 120 * 1024 * 1024, 'parsing a 10 MB answer stays under the default memory_limit (' . intdiv($growth, 1024 * 1024) . ' MB)');
unset($result);

$limit = property_exists(GenericEpp::class, 'maxResponseLength')
    ? (new ReflectionProperty(GenericEpp::class, 'maxResponseLength'))->getDefaultValue() : 16 * 1024 * 1024;
$over = pack('N', $limit + 1) . str_repeat('x', 64 * 1024); // the peer would go on sending
$epp = client(ScriptedStream::open($over, 8192));
$growth = peakGrowth(function () use ($epp, $limit): void {
    check(throwsEpp(fn () => $epp->readResponse(), "Invalid response length " . ($limit + 1)), 'a response one byte over the limit is rejected');
});
check(strlen(ScriptedStream::$incoming) > 50 * 1024, 'an oversized response is rejected before its body is read');
foreach ([0xFFFFFFFF => '4 GB', 0x80000000 => '2 GB'] as $length => $what) {
    $epp = client(ScriptedStream::open(pack('N', $length) . 'xxxx'));
    $growth = peakGrowth(function () use ($epp, $length, $what): void {
        check(throwsEpp(fn () => $epp->readResponse(), "Invalid response length {$length}"), "a {$what} length header throws an EppException");
    });
    check($growth < 1024 * 1024, "a {$what} length header allocates nothing (" . $growth . ' bytes)');
}
$result = client(ScriptedStream::open(pack('N', 0xFFFFFFFF) . 'xxxx'))->domainInfo(['domainname' => 'a.example']);
check(isset($result['error']) && str_contains($result['error'], 'Invalid response length'), 'a command whose answer claims 4 GB returns an error instead of crashing');

$small_limit = new class extends GenericEpp {
    protected int $maxResponseLength = 1024;
};
(new ReflectionProperty($small_limit, 'resource'))->setValue($small_limit, ScriptedStream::open(eppFrame(bigCheckAnswer(2000))));
check(throwsEpp(fn () => $small_limit->readResponse(), 'Invalid response length'), 'a subclass can lower the response limit');

$rri = new RRIClient();
foreach ([0xFFFFFFFF => '4 GB', 16 * 1024 * 1024 + 1 => '16 MB + 1 byte'] as $length => $what) {
    $conn = ScriptedStream::open(pack('N', $length) . str_repeat('x', 64 * 1024));
    $growth = peakGrowth(function () use ($rri, $conn, $what): void {
        check($rri->RRI_SendAndRead($conn, "action: info\n") === false, "RRI: a {$what} answer returns false");
    });
    check($growth < 1024 * 1024 && strlen(ScriptedStream::$incoming) > 50 * 1024, "RRI: a {$what} answer is refused before reading or allocating it");
}
$answer10 = "RESULT: success\n" . str_repeat("info: " . str_repeat('z', 100) . "\n", 100000);
check($rri->RRI_SendAndRead(ScriptedStream::open(pack('N', strlen($answer10)) . $answer10, 8192), "action: info\n") === $answer10,
    'RRI: a 10 MB answer arrives whole');
unset($answer10);

// --- EPP: writes that stall ---------------------------------------------------

$epp = client(ScriptedStream::open(eppFrame(fakeResult(1000, 'OK')), 8192, 100));
check(throwsEpp(fn () => $epp->writeRequest(str_repeat('x', 5000)), 'Error writing to the connection.'),
    'a write that stalls part-way throws instead of waiting for an answer');
check((new ReflectionProperty($epp, 'resource'))->getValue($epp) === null && ($epp->hello()['code'] ?? null) === 2002,
    'stalled write invalidates the connection');

$epp = client(ScriptedStream::open(eppFrame(fakeResult(1000, 'OK'))));
$request = '<epp>' . str_repeat('y', 300000) . '</epp>';
$epp->writeRequest($request);
check(ScriptedStream::$outgoing === eppFrame($request), 'a 300 KB request is written whole');

// --- RRI ------------------------------------------------------------------------

$rri = new RRIClient();
$answer = "RESULT: success\n" . str_repeat("info: " . str_repeat('z', 60) . "\n", 2000);
foreach ([8192 => '8 KB reads', 1 => 'one byte per read'] as $chunk => $how) {
    $conn = ScriptedStream::open(pack('N', strlen($answer)) . $answer, $chunk);
    check($rri->RRI_SendAndRead($conn, "action: info\n") === $answer, "RRI: a 134 KB answer read in {$how} arrives whole");
}
// A real socket (not seekable, so PHP keeps read-ahead across writes).
[$conn, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$part = substr($answer, 0, 40000);
fwrite($server, pack('N', strlen($part)) . $part . pack('N', 3) . 'end');
check($rri->RRI_SendAndRead($conn, "action: info\n") === $part && $rri->RRI_SendAndRead($conn, "action: x\n") === 'end',
    'RRI: the answer after a 40 KB answer stays in sync');
check($rri->RRI_SendAndRead(ScriptedStream::open(pack('N', 1000) . 'RESULT: succ'), "action: info\n") === false,
    'RRI: an answer cut off by EOF returns false, not the fragment');
check($rri->RRI_SendAndRead(ScriptedStream::open("\0\0"), "action: info\n") === false, 'RRI: a short length header returns false');
check($rri->RRI_SendAndRead(ScriptedStream::open(''), "action: info\n") === false, 'RRI: a closed connection returns false');
check($rri->RRI_SendAndRead(ScriptedStream::open(pack('N', 0x7FFFFFF0) . 'x'), "action: info\n") === false,
    'RRI: a 2 GB length header returns false');
check($rri->RRI_SendAndRead(ScriptedStream::open(pack('N', 2) . 'ok', 8192, 10), str_repeat('o', 100)) === false,
    'RRI: a write that stalls part-way returns false');
check($rri->RRI_SendAndRead(ScriptedStream::open(pack('N', 0)), "action: x\n") === '', 'RRI: an empty answer is returned as empty');

// A registry that stops sending mid-answer but keeps the connection open.
[$conn, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_timeout($conn, 1);
fwrite($server, pack('N', 100) . 'RESULT: success');
$start = microtime(true);
$result = $rri->RRI_SendAndRead($conn, "action: info\n");
check($result === false && microtime(true) - $start < 10, 'RRI: an answer that stalls returns false at the stream timeout instead of spinning');

$closed = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($closed, false), ':'), 1);
fclose($closed);
try {
    @$rri->connect(['host' => '127.0.0.1', 'port' => $port, 'timeout' => 2]);
    check(false, 'RRI: connect to a closed port throws with the reason');
} catch (EppException $e) {
    check(preg_match("/^Cannot connect to server '127.0.0.1': .+/", $e->getMessage()) === 1, 'RRI: connect to a closed port throws with the reason');
}

$rri = new RRIClient();
$owned = ScriptedStream::open(pack('N', 100) . 'short');
(new ReflectionProperty($rri, 'resource'))->setValue($rri, $owned);
check($rri->RRI_SendAndRead($owned, 'info') === false && !is_resource($owned)
    && (new ReflectionProperty($rri, 'resource'))->getValue($rri) === null, 'RRI closes its own broken stream');
$external = ScriptedStream::open(pack('N', 100) . 'short');
check($rri->RRI_SendAndRead($external, 'info') === false && is_resource($external), 'RRI leaves caller-owned stream cleanup to the caller');
fclose($external);

// --- Values with XML and regex metacharacters ------------------------------------

$epp = client(FakeRegistryStream::open());
$result = $epp->domainCheck(['domains' => ['a&b.example', 'x</domain:name><domain:name>injected.example']]);
$sent = simplexml_load_string(FakeRegistryStream::$requests[0]);
check($sent !== false && count($sent->command->check->children('urn:ietf:params:xml:ns:domain-1.0')->check->name) === 2,
    'domainCheck escapes names: "&" and markup stay text');

$epp = client(FakeRegistryStream::open());
$epp->domainCreate(['domainname' => 'e.example', 'period' => 1, 'registrant' => 'C-1', 'contacts' => [], 'authInfoPw' => 'Pa$1w\\0rd']);
check(str_contains(FakeRegistryStream::$requests[0], 'Pa$1w\\0rd'),
    'domainCreate sends an authInfo containing "$1" and "\\0" unchanged');

$epp = client(FakeRegistryStream::open());
$epp->contactCreate(['id' => 'C-1', 'type' => 'int', 'firstname' => 'Jo$1', 'lastname' => 'Doe', 'companyname' => '',
    'address1' => '1 St', 'address2' => '', 'city' => 'Town', 'state' => '', 'postcode' => '1', 'country' => 'FI',
    'fullphonenumber' => '+1.1', 'email' => 'jo@example.test', 'authInfoPw' => 'pw']);
check(str_contains(FakeRegistryStream::$requests[0], 'Jo$1 Doe'), 'contactCreate sends a name containing "$1" unchanged');

// Namingo One can supply a flat list, or both formats on a panel update.
$epp = client(FakeRegistryStream::open());
$result = $epp->domainUpdateNS(['domainname' => 'example.test', 'nss' => ['ns1.example.test', 'ns9.example.test']]);
$update = FakeRegistryStream::$requests[1] ?? '';
check(($result['code'] ?? null) === 1000 && count(FakeRegistryStream::$requests) === 2
    && str_contains($update, '<domain:add>') && str_contains($update, '<domain:hostObj>ns9.example.test</domain:hostObj>')
    && str_contains($update, '<domain:rem>') && str_contains($update, '<domain:hostObj>ns2.example.test</domain:hostObj>')
    && !str_contains($update, '<domain:hostObj>ns1.example.test</domain:hostObj>'),
    'a flat nss list updates only changed host objects');
foreach ([
    [], ['nss' => []], ['nss' => ['']], ['nss' => ['ns1.example.test', null]],
    ['nss' => [['hostName' => 'ns1.example.test']]], ['nss' => ['hostName' => 'ns1.example.test']],
    ['ns1' => '', 'nss' => ['ns9.example.test']], ['removeAllNameservers' => true, 'nss' => ['ns9.example.test']],
] as $input) {
    $epp = client(FakeRegistryStream::open());
    $result = $epp->domainUpdateNS(['domainname' => 'example.test'] + $input);
    check(isset($result['error']) && FakeRegistryStream::$requests === [],
        'invalid or empty delegation makes no request: ' . json_encode($input));
}
$epp = client(FakeRegistryStream::open());
$result = $epp->domainUpdateNS(['domainname' => 'example.test', 'ns1' => 'ns1.example.test', 'ns2' => 'ns2.example.test']);
check(($result['code'] ?? null) === 1000 && $result['msg'] === 'Nameservers unchanged; nothing sent.' && count(FakeRegistryStream::$requests) === 1,
    'domainUpdateNS with the current nameservers returns 1000 and sends no update');

// The same parser handles ns10 and explicit removal in all host-object profiles.
foreach (['GenericEpp', 'FredEpp', 'IsEpp', 'PlEpp', 'SiEpp', 'UaEpp', 'VrsnEpp'] as $short) {
    $class = "Pinga\\Tembo\\Registries\\{$short}";
    $epp = new $class();
    $method = new ReflectionMethod($epp, 'requestedHostNameservers');
    check($method->invoke($epp, ['ns1' => 'ns1.example.test', 'ns10' => 'ns10.example.test']) === ['ns1.example.test', 'ns10.example.test'],
        "{$short} accepts multi-digit nameserver keys");
    check($method->invoke($epp, ['nss' => ['ns1.example.test', 'ns1.example.test']]) === ['ns1.example.test'],
        "{$short} accepts and deduplicates flat nss lists");
    check($method->invoke($epp, ['ns1' => 'ns1.example.test', 'nss' => ['ns2.example.test']]) === ['ns1.example.test'],
        "{$short} keeps numbered nameservers authoritative when both formats are present");
    check($method->invoke($epp, ['removeAllNameservers' => true]) === [], "{$short} allows explicit empty delegation");
    check(throwsEpp(fn () => $method->invoke($epp, ['ns1' => 'ns1.example.test', 'removeAllNameservers' => true]), 'cannot be combined'),
        "{$short} refuses contradictory removal and add parameters");
}

$epp = client(FakeRegistryStream::open());
$result = $epp->domainUpdateNS(['domainname' => 'example.test', 'ns1' => 'ns1.example.test', 'ns10' => 'ns10.example.test']);
$update = FakeRegistryStream::$requests[1] ?? '';
check(($result['code'] ?? null) === 1000 && str_contains($update, '<domain:hostObj>ns10.example.test</domain:hostObj>')
    && str_contains($update, '<domain:hostObj>ns2.example.test</domain:hostObj>') && !str_contains($update, '<domain:hostObj>ns1.example.test</domain:hostObj>'),
    'multi-digit nameservers are added rather than silently ignored');
$epp = client(FakeRegistryStream::open());
$result = $epp->domainUpdateNS(['domainname' => 'example.test', 'removeAllNameservers' => true]);
$update = FakeRegistryStream::$requests[1] ?? '';
check(($result['code'] ?? null) === 1000 && str_contains($update, '<domain:rem>') && !str_contains($update, '<domain:add>')
    && str_contains($update, '<domain:hostObj>ns1.example.test</domain:hostObj>')
    && str_contains($update, '<domain:hostObj>ns2.example.test</domain:hostObj>'), 'explicit removal serializes the full removal set');

// Values are inserted literally in every backend: no backreferences, and a
// value that looks like a placeholder is not filled in.
$tricky = 'Pa$1w\\0r${0}d{{ clTRID }}';
foreach (['GenericEpp', 'EuEpp', 'FiEpp', 'FredEpp', 'IsEpp', 'NoEpp', 'RoEpp', 'SiEpp', 'UaEpp', 'VrsnEpp'] as $short) {
    $class = "Pinga\\Tembo\\Registries\\{$short}";
    $epp = new $class();
    foreach (['resource' => FakeRegistryStream::open(), 'isLoggedIn' => true, 'prefix' => 'test'] as $name => $value) {
        (new ReflectionProperty($epp, $name))->setValue($epp, $value);
    }
    $epp->domainInfo(['domainname' => 'example.test', 'authInfoPw' => $tricky]);
    $sent = FakeRegistryStream::$requests[0] ?? '';
    check(str_contains($sent, $tricky) && substr_count($sent, 'test-domain-info-') === 1, "{$short}::domainInfo sends an authInfo with \$1, \\0, \${0} and {{ clTRID }} as given");
}

// Empty nss must never implicitly remove the whole delegation.
foreach (['FredEpp', 'IsEpp', 'PlEpp', 'SiEpp', 'UaEpp', 'VrsnEpp'] as $short) {
    $class = "Pinga\\Tembo\\Registries\\{$short}";
    $epp = new $class();
    foreach (['resource' => FakeRegistryStream::open(), 'isLoggedIn' => true, 'prefix' => 'test'] as $name => $value) {
        (new ReflectionProperty($epp, $name))->setValue($epp, $value);
    }
    if ($short === 'PlEpp') { // cURL transport: refuse before any request is attempted
        (new ReflectionProperty($epp, 'ch'))->setValue($epp, null);
    }
    $result = $epp->domainUpdateNS(['domainname' => 'example.test', 'nss' => []]);
    check(str_starts_with($result['error'] ?? '', 'No nameservers given') && FakeRegistryStream::$requests === [],
        "{$short}::domainUpdateNS refuses an empty nss list");
}

// --- Restore report ------------------------------------------------------------

$report = static function (array $params): string {
    $epp = client(FakeRegistryStream::open());
    $result = $epp->domainReport(['domainname' => 'example.test'] + $params);
    if (isset($result['error'])) {
        return 'error: ' . $result['error'];
    }
    return FakeRegistryStream::$requests[0];
};
$sent = $report([]);
check(str_contains($sent, '<rgp:delTime>2019-10-10T22:00:00.0Z</rgp:delTime>') && substr_count($sent, '<rgp:statement>') === 2,
    'domainReport without data sends the same placeholder report as before');
$sent = $report(['preData' => 'ns1 & ns2 <old>', 'postData' => 'restored', 'delTime' => new DateTimeImmutable('2026-03-01 12:00', new DateTimeZone('Europe/Vienna')),
    'resTime' => '2026-03-05T09:00:00Z', 'resReason' => 'Registrant asked', 'statements' => ['S one.', 'S two.'], 'other' => false]);
$doc = simplexml_load_string($sent);
$r = $doc ? $doc->command->extension->children('urn:ietf:params:xml:ns:rgp-1.0')->update->restore->report : null;
check($r !== null && (string) $r->preData === 'ns1 & ns2 <old>' && (string) $r->postData === 'restored'
    && (string) $r->delTime === '2026-03-01T11:00:00Z' && (string) $r->resTime === '2026-03-05T09:00:00Z'
    && (string) $r->resReason === 'Registrant asked' && (string) $r->statement[0] === 'S one.' && (string) $r->statement[1] === 'S two.'
    && !isset($r->other), 'domainReport sends the data given (escaped, dates in UTC, <rgp:other> left out on false)');
check($report(['statements' => ['only one']]) === 'error: A restore report needs exactly two statements.', 'domainReport refuses a report without two statements');

$sent = $report(['delTime' => '2026-03-01T12:00:00+01:00', 'resTime' => '2026-03-05T11:00:00+02:00']);
check(str_contains($sent, '<rgp:delTime>2026-03-01T11:00:00Z</rgp:delTime>') && str_contains($sent, '<rgp:resTime>2026-03-05T09:00:00Z</rgp:resTime>'),
    'restore report RFC 3339 strings are converted to UTC');
foreach (['2026-02-30T10:00:00Z', 'tomorrow', '2026-03-01T12:00:00'] as $date) {
    check(str_starts_with($report(['delTime' => $date]), 'error: Invalid restore report date'), 'invalid restore date is refused: ' . $date);
}
check($report(['statements' => []]) === 'error: A restore report needs exactly two statements.', 'empty supplied statements are rejected');

// --- The registry's explanation --------------------------------------------------

$answer = '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response><result code="2306">'
    . '<msg>Parameter value policy error</msg>'
    . '<extValue><value><domain:ns xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"/></value><reason>a domain needs 0 or 2 to 13 nameservers</reason></extValue>'
    . '<extValue><value>x</value><reason>second reason</reason></extValue>'
    . '</result><trID><svTRID>s</svTRID></trID></response></epp>';
$result = client(ScriptedStream::open(eppFrame($answer)))->domainInfo(['domainname' => 'a.example']);
check(($result['code'] ?? null) === 2306 && ($result['reason'] ?? null) === 'Registry supplied additional validation details.',
    'an error result carries a safe summary of the registry reasons');
$result = client(ScriptedStream::open(eppFrame(fakeResult(2303, 'Object does not exist'))))->domainInfo(['domainname' => 'a.example']);
check(($result['code'] ?? null) === 2303 && !array_key_exists('reason', $result), 'an error without <extValue> has no reason field');

// --- Read timeout -----------------------------------------------------------------
foreach ([new GenericEpp(), new RRIClient()] as $connection) {
    foreach ([0, -1, 1.5, 'abc', true] as $timeout) {
        check(throwsEpp(fn () => $connection->connect(['read_timeout' => $timeout]), 'read_timeout must be a positive integer'),
            get_class($connection) . ' rejects invalid read_timeout before connecting');
    }
}

[$conn, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
stream_set_timeout($conn, 1);
$start = microtime(true);
$result = client($conn)->domainInfo(['domainname' => 'a.example']);
check(($result['error'] ?? '') === 'Timed out waiting for a response.' && microtime(true) - $start < 5, 'a registry that never answers times out with a clear message');

$epp = new NoEpp();
foreach (['resource' => FakeRegistryStream::open(), 'isLoggedIn' => true, 'prefix' => 'test'] as $name => $value) {
    (new ReflectionProperty($epp, $name))->setValue($epp, $value);
}
$result = @$epp->contactCreate(['id' => 'C-1', 'type' => 'int', 'firstname' => 'J', 'lastname' => 'D', 'companyname' => '',
    'address1' => 'a', 'address2' => '', 'city' => 'c', 'state' => '', 'postcode' => '1', 'country' => 'NO',
    'fullphonenumber' => '+1.1', 'email' => 'e@example.test', 'authInfoPw' => 'pw']);
check(isset($result['error']) && FakeRegistryStream::$requests === [], 'NoEpp contactCreate without no_contype sends nothing and returns an error');

exit($failures === 0 ? 0 : 1);
