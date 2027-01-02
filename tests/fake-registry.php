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
 * An offline stand-in for a registry, shared by the scripts in tests/.
 *
 * fakeReply() answers any EPP command. It echoes the namespace of the request
 * object, so registries with their own schemas (FRED, .pl, .ua, ...) get an
 * answer they can parse. Two transports carry it:
 *
 *  - FakeRegistryStream, a "fake-registry://" PHP stream: the 4-byte framed
 *    TCP transport used by Epp, read back in chunks like a TLS socket.
 *  - this file run by PHP's built-in web server (php -S): the HTTP transport
 *    used by the cURL registries (.gr, .it, .pl).
 *
 * No registry, extension or Composer package is needed.
 */

const FAKE_EPP_NS = 'urn:ietf:params:xml:ns:epp-1.0';

/**
 * The registry answer to $request. $code >= 2000 gives an error answer.
 */
function fakeReply(string $request, int $code = 1000): string
{
    $doc = new DOMDocument();
    if (trim($request) === '' || !@$doc->loadXML($request)) {
        return fakeResult(2001, 'Command syntax error');
    }
    $root = $doc->documentElement;
    // Answer in the request's EPP namespace (.ee and .pl have their own).
    $GLOBALS['fakeEppNs'] = $root->namespaceURI ?: FAKE_EPP_NS;
    if (fakeChild($root, 'hello')) {
        return '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="' . $GLOBALS['fakeEppNs'] . '"><greeting>'
            . '<svID>Fake Registry</svID><svDate>2026-01-01T00:00:00Z</svDate>'
            . '<svcMenu><version>1.0</version><lang>en</lang></svcMenu></greeting></epp>';
    }
    $command = fakeChild($root, 'command');
    $verb = null;
    foreach ($command?->childNodes ?? [] as $node) {
        if ($node instanceof DOMElement && !in_array($node->localName, ['extension', 'clTRID'], true)) {
            $verb = $node;
            break;
        }
    }
    if ($verb === null) {
        return fakeResult(2001, 'Command syntax error');
    }
    if ($code >= 2000) {
        return fakeResult($code, 'Object does not exist');
    }

    switch ($verb->localName) {
        case 'login':
            return fakeResult(1000, 'Command completed successfully');
        case 'logout':
            return fakeResult(1500, 'Command completed successfully; ending session');
        case 'poll':
            if ($verb->getAttribute('op') === 'ack') {
                return fakeResult(1000, 'Command completed successfully', '<msgQ count="0" id="42"/>');
            }
            return fakeResult(1301, 'Command completed successfully; ack to dequeue',
                '<msgQ count="1" id="42"><qDate>2026-01-01T00:00:00Z</qDate><msg>Transfer requested.</msg></msgQ>'
                . '<resData>' . fakeData('urn:ietf:params:xml:ns:domain-1.0', 'trnData', 'example.test') . '</resData>');
    }

    $object = null;
    foreach ($verb->childNodes as $node) {
        if ($node instanceof DOMElement) {
            $object = $node;
            break;
        }
    }
    $resData = '';
    $kind = ['check' => 'chkData', 'info' => 'infData', 'create' => 'creData',
        'transfer' => 'trnData', 'renew' => 'renData'][$verb->localName] ?? null;
    if ($object !== null && $kind !== null && $object->namespaceURI) {
        $name = '';
        foreach ($object->childNodes as $node) {
            if ($node instanceof DOMElement && in_array($node->localName, ['name', 'id'], true)) {
                $name = trim($node->textContent);
                break;
            }
        }
        $resData = '<resData>' . fakeData($object->namespaceURI, $kind, $name, $object->prefix ?: 'o') . '</resData>';
    }

    return fakeResult(1000, 'Command completed successfully', $resData . fakeExtension());
}

function fakeChild(DOMElement $parent, string $name): ?DOMElement
{
    foreach ($parent->childNodes as $node) {
        if ($node instanceof DOMElement && $node->localName === $name) {
            return $node;
        }
    }

    return null;
}

function fakeResult(int $code, string $msg, string $body = ''): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="' . ($GLOBALS['fakeEppNs'] ?? FAKE_EPP_NS) . '"><response>'
        . '<result code="' . $code . '"><msg>' . $msg . '</msg></result>' . $body
        . '<trID><clTRID>fake-cl</clTRID><svTRID>fake-sv</svTRID></trID></response></epp>';
}

/**
 * Every child element any parser in src/ reads, in the request's namespace.
 */
function fakeData(string $ns, string $kind, string $name, string $prefix = 'o'): string
{
    $n = htmlspecialchars($name !== '' ? $name : 'example.test');
    $date = '2026-01-01T00:00:00Z';

    $xml = '<o:' . $kind . ' xmlns:o="' . htmlspecialchars($ns) . '">'
        . '<o:cd><o:name avail="1">' . $n . '</o:name><o:id avail="1">' . $n . '</o:id><o:reason>available</o:reason></o:cd>'
        . '<o:name>' . $n . '</o:name><o:id>' . $n . '</o:id><o:roid>R-1</o:roid>'
        . '<o:status s="ok"/><o:registrant>C-1</o:registrant>'
        . '<o:contact type="admin">C-2</o:contact><o:contact type="tech">C-3</o:contact>'
        . '<o:ns><o:hostObj>ns1.example.test</o:hostObj><o:hostObj>ns2.example.test</o:hostObj></o:ns>'
        . '<o:host>ns1.' . $n . '</o:host><o:addr ip="v4">192.0.2.1</o:addr>'
        . '<o:postalInfo type="int"><o:name>Jane Doe</o:name><o:org>Example</o:org>'
        . '<o:addr><o:street>1 Main St</o:street><o:city>Town</o:city><o:sp>ST</o:sp><o:pc>12345</o:pc><o:cc>FI</o:cc></o:addr></o:postalInfo>'
        . '<o:voice>+1.5555555555</o:voice><o:fax>+1.5555555556</o:fax><o:email>jane@example.test</o:email>'
        . '<o:clID>registrar</o:clID><o:crID>registrar</o:crID><o:crDate>' . $date . '</o:crDate>'
        . '<o:upID>registrar</o:upID><o:upDate>' . $date . '</o:upDate>'
        . '<o:exDate>2027-01-01T00:00:00Z</o:exDate><o:trDate>' . $date . '</o:trDate>'
        . '<o:authInfo><o:pw>secret</o:pw></o:authInfo>'
        . '<o:trStatus>pending</o:trStatus><o:reID>registrar</o:reID><o:reDate>' . $date . '</o:reDate>'
        . '<o:acID>other</o:acID><o:acDate>' . $date . '</o:acDate>'
        . '</o:' . $kind . '>';

    // Use the request's prefix, as registries do (some parsers look it up).
    return str_replace(['<o:', '</o:', 'xmlns:o='], ["<{$prefix}:", "</{$prefix}:", "xmlns:{$prefix}="], $xml);
}

function fakeExtension(): string
{
    $fee = '<fee>10.00</fee>';

    return '<extension>'
        . '<secDNS:infData xmlns:secDNS="urn:ietf:params:xml:ns:secDNS-1.1"><secDNS:dsData><secDNS:keyTag>12345</secDNS:keyTag>'
        . '<secDNS:alg>13</secDNS:alg><secDNS:digestType>2</secDNS:digestType><secDNS:digest>ABCD</secDNS:digest></secDNS:dsData></secDNS:infData>'
        . '<launch:chkData xmlns:launch="urn:ietf:params:xml:ns:launch-1.0"><launch:phase>claims</launch:phase>'
        . '<launch:cd><launch:name exists="1">example.test</launch:name><launch:claimKey>key</launch:claimKey></launch:cd></launch:chkData>'
        . '<chkData xmlns="urn:ietf:params:xml:ns:fee-0.9"><cd><objID>example.test</objID><currency>USD</currency><command>create</command>' . $fee . '</cd></chkData>'
        . '<chkData xmlns="urn:ietf:params:xml:ns:epp:fee-1.0"><currency>USD</currency><cd><objID>example.test</objID><command name="create">' . $fee . '</command></cd></chkData>'
        . '</extension>';
}

/**
 * The framed TCP transport, in memory. Open "fake-registry://" and assign the
 * handle to Epp::$resource. Each frame written is answered with fakeReply().
 * Reads return at most $chunk bytes, like a TLS socket.
 */
class FakeRegistryStream
{
    /** @var resource|null */
    public $context;

    /** Frames the client wrote, without their length header. */
    public static array $requests = [];
    /** Result code for the next answers (>= 2000 for errors). */
    public static int $code = 1000;
    /** Most bytes returned by one read. */
    public static int $chunk = 8192;
    /** Bytes the client will read next. */
    public static string $pending = '';
    private static string $written = '';

    public static function open(string $greeting = '')
    {
        if (!in_array('fake-registry', stream_get_wrappers(), true)) {
            stream_wrapper_register('fake-registry', self::class);
        }
        self::$requests = [];
        self::$written = '';
        self::$pending = $greeting === '' ? '' : pack('N', strlen($greeting) + 4) . $greeting;

        return fopen('fake-registry://registry', 'r+');
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        self::$written .= $data;
        while (strlen(self::$written) >= 4) {
            $length = unpack('N', substr(self::$written, 0, 4))[1];
            if (strlen(self::$written) < $length) {
                break;
            }
            $frame = substr(self::$written, 4, $length - 4);
            self::$written = (string) substr(self::$written, $length);
            self::$requests[] = $frame;
            $reply = fakeReply($frame, self::$code);
            self::$pending .= pack('N', strlen($reply) + 4) . $reply;
        }

        return strlen($data);
    }

    public function stream_read(int $count): string
    {
        $data = substr(self::$pending, 0, min($count, self::$chunk));
        self::$pending = (string) substr(self::$pending, strlen($data));

        return $data;
    }

    public function stream_eof(): bool
    {
        // A connection stays open between answers; a read with nothing
        // pending returns '' (a socket would block).
        return false;
    }

    public function stream_close(): void
    {
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_stat(): array
    {
        return [];
    }
}

// Run by "php -S": the HTTP transport of the cURL registries. The test sets
// the result code with an X-Fake-Code header and reads requests back from the
// file named by FAKE_REGISTRY_LOG.
if (PHP_SAPI === 'cli-server') {
    $request = (string) file_get_contents('php://input');
    $log = getenv('FAKE_REGISTRY_LOG');
    if ($log) {
        file_put_contents($log, base64_encode($request) . "\n", FILE_APPEND | LOCK_EX);
    }
    header('Content-Type: text/xml; charset=utf-8');
    echo fakeReply($request, (int) ($_SERVER['HTTP_X_FAKE_CODE'] ?? 1000));
}
