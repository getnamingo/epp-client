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
 * Checks that a failed EPP command reports the registry's result code.
 *
 * Run: php tests/error-code.php
 *
 * No registry or PHPUnit is needed; a socket pair plays the registry.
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

use Pinga\Tembo\Epp;
use Pinga\Tembo\Exception\EppException;
use Pinga\Tembo\Registries\GenericEpp;

$failures = 0;
function check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . "  {$name}\n";
    $failures += $ok ? 0 : 1;
}

function reply(int $code, string $msg): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response>'
        . '<result code="' . $code . '"><msg>' . $msg . '</msg></result>'
        . '<trID><clTRID>c</clTRID><svTRID>s</svTRID></trID></response></epp>';
}

function client(string $xml): GenericEpp
{
    static $servers = []; // keep the registry end of each socket open
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $servers[] = $server;
    fwrite($server, pack('N', strlen($xml) + 4) . $xml);
    $epp = new GenericEpp();
    foreach (['resource' => $client, 'isLoggedIn' => true] as $name => $value) {
        $property = new ReflectionProperty(Epp::class, $name);
        $property->setValue($epp, $value);
    }

    return $epp;
}

// The exception thrown for a registry error carries the result code.
try {
    client(reply(2303, 'Object does not exist'))->writeRequest('<epp/>');
    check(false, 'writeRequest throws for a result code >= 2000');
} catch (EppException $e) {
    check($e->getCode() === 2303, 'EppException carries the registry result code');
    check($e->getMessage() === 'Object does not exist', 'EppException keeps the registry message');
}

// The array returned by a command carries it too.
$result = client(reply(2303, 'Object does not exist'))->hostCreate(['hostname' => 'ns1.example.net', 'ipaddress' => '']);
check(($result['error'] ?? null) === 'Object does not exist', 'error message is still returned');
check(($result['code'] ?? null) === 2303, 'error array contains code 2303');

$result = client(reply(2301, 'Domain is not pending transfer'))->domainTransfer(['domainname' => 'example.com', 'op' => 'query']);
check(($result['code'] ?? null) === 2301, 'domainTransfer error array contains code 2301');

// A caller using a flat nameserver list must receive the registry's rejection.
$result = client(reply(2303, 'Object does not exist'))->domainUpdateNS([
    'domainname' => 'example.com', 'nss' => ['ns1.example.net'],
]);
check(($result['code'] ?? null) === 2303 && ($result['error'] ?? null) === 'Object does not exist',
    'domainUpdateNS preserves the registry rejection for flat nss input');

// Failures that are not registry answers have no code.
$result = client('not xml')->hostCreate(['hostname' => 'ns1.example.net', 'ipaddress' => '']);
check(isset($result['error']) && !array_key_exists('code', $result), 'a local failure has an error but no code');

// Identity Digital can echo the password in an XML schema error.
$detail = '<extValue><value><undef/></value><reason>The pw element value '
    . 'SECRET&amp;123 is invalid for pwType. The actual length is greater than the MaxLength value.'
    . '</reason></extValue>';
$xml = str_replace('</result>', $detail . '</result>', reply(2001, 'Command syntax error'));
$summary = 'Credential exceeds the maximum permitted length.';
$login = client($xml)->login(['clID' => 'example', 'pw' => 'dummy123']);
check(($login['code'] ?? null) === 2001 && ($login['error'] ?? null) === 'Command syntax error',
    'login keeps its original error and code');
check(($login['reason'] ?? null) === $summary, 'login exposes only the safe summary');

$extra = '<extValue><value><undef/></value><reason>Unlabelled SECRET</reason></extValue>';
$multiple = str_replace('</result>', $detail . $extra . '</result>', $xml);
try {
    client($multiple)->writeRequest('<epp/>');
    check(false, 'extended error throws');
} catch (EppException $e) {
    check($e->reason === $summary . ' Registry supplied additional validation details.',
        'multiple reasons are summarised and deduplicated');
}
$plain = client(reply(2200, 'Authentication error'))->login(['clID' => 'example', 'pw' => 'dummy123']);
check(!array_key_exists('reason', $plain), 'plain errors keep the old shape');

$logger = new class {
    public array $messages = [];
    public function info(string $message): void { $this->messages[] = $message; }
};
$epp = client($xml);
foreach (['loggingEnabled' => true, 'responseLogger' => $logger, 'commonLogger' => $logger] as $key => $value) {
    (new ReflectionProperty(Epp::class, $key))->setValue($epp, $value);
}
$epp->_response_log($xml);
check(count($logger->messages) === 2 && !str_contains(implode('', $logger->messages), 'SECRET'),
    'both loggers withhold extended error XML');

// The HTTP profiles share the sanitiser and never include malformed raw XML
// in the exception. Stub the HTTP read to test without a live registry.
if (extension_loaded('curl')) {
    $clients = [
        new class extends \Pinga\Tembo\Registries\GrEpp {
            public string $answer;
            public function readResponse() { return $this->answer; }
        },
        new class extends \Pinga\Tembo\Registries\ItEpp {
            public string $answer;
            public function readResponse() { return $this->answer; }
        },
        new class extends \Pinga\Tembo\Registries\PlEpp {
            public string $answer;
            public function readResponse() { return $this->answer; }
        },
    ];
    foreach ($clients as $http) {
        $profile = get_parent_class($http);
        (new ReflectionProperty($profile, 'ch'))->setValue($http, curl_init());
        $http->answer = $multiple;
        try {
            $http->writeRequest('<epp/>');
            check(false, "{$profile} extended error throws");
        } catch (EppException $e) {
            check($e->getCode() === 2001 && $e->reason === $summary . ' Registry supplied additional validation details.'
                && !str_contains($e->getReason(), 'SECRET'), "{$profile} returns only safe extended error summaries");
        }
        $http->answer = '<broken>SECRET';
        try {
            $http->writeRequest('<epp/>');
            check(false, "{$profile} malformed XML throws");
        } catch (EppException $e) {
            check($e->getMessage() === 'Invalid XML response', "{$profile} malformed XML is not exposed");
        }
        (new ReflectionProperty($http, 'isLoggedIn'))->setValue($http, true);
        $http->disconnect();
        check(($http->domainCheck(['domains' => ['a.example']])['code'] ?? null) === 2002, "{$profile} disconnect resets the login state");
    }
}

exit($failures === 0 ? 0 : 1);
