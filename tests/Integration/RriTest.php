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

use Pinga\Tembo\Exception\EppException;
use Pinga\Tembo\RRIClient;

/**
 * RRIClient against the DENIC RRI mock. The mock speaks plain TCP, so the
 * session tests open the connection themselves and use RRI_SendAndRead();
 * RRIClient::connect() (TLS only) is tested for its error path.
 */
final class RriTest extends IntegrationTestCase
{
    private ?MockServer $server = null;

    protected function tearDown(): void
    {
        $this->server = null;
    }

    /** @return resource */
    private function connect(array $flags = [], int $timeout = 3)
    {
        $this->server = MockServer::rri($this, $flags);
        $conn = stream_socket_client("tcp://{$this->server->host}:{$this->server->port}", $errno, $errstr, 5);
        $this->assertNotFalse($conn, $errstr);
        stream_set_timeout($conn, $timeout);

        return $conn;
    }

    private function fields(string|false $answer): array
    {
        $this->assertIsString($answer, 'RRI_SendAndRead failed');
        $fields = [];
        foreach (explode("\n", $answer) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $fields[strtolower(trim($key))] = trim($value);
            }
        }

        return $fields;
    }

    private function login(RRIClient $rri, $conn): array
    {
        return $this->fields($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: LOGIN\nUser: registrar-a\nPassword: " . md5('password') . "\n"));
    }

    public function testSession(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect();
        $this->assertSame('success', $this->login($rri, $conn)['result'] ?? null);
        $check = $this->fields($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: CHECK\nDomain: rri-test.de\n"));
        $this->assertSame('success', $check['result'] ?? null, json_encode($check));
        $info = $this->fields($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: INFO\nDomain: example.de\n"));
        $this->assertArrayHasKey('result', $info);
        $this->assertSame('success', $this->fields($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: LOGOUT\n"))['result'] ?? null);
        $this->assertFalse($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: CHECK\nDomain: x.de\n"), 'after logout the server has closed');
    }

    public function testManyOrdersStayInSync(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect();
        $this->login($rri, $conn);
        for ($i = 0; $i < 50; $i++) {
            $this->assertSame('success', $this->fields($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: CHECK\nDomain: sync{$i}.de\n"))['result'] ?? null);
        }
    }

    public function testRejectedLogin(): void
    {
        $rri = new RRIClient();
        $this->assertSame('failed', $this->login($rri, $this->connect(['--login-mode=always']))['result'] ?? null);
    }

    public function testServerClosesOnLogin(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect(['--login-mode=disconnect']);
        $this->assertFalse($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: LOGIN\nUser: a\nPassword: b\n"));
    }

    public function testLoginThatNeverAnswersReturnsAtTheTimeout(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect(['--login-mode=hang'], timeout: 2);
        $start = microtime(true);
        $this->assertFalse($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: LOGIN\nUser: a\nPassword: b\n"));
        $this->assertLessThan(8, microtime(true) - $start);
    }

    public function testSlowAnswerPastTheTimeoutReturnsFalse(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect(['--response-delay=5s'], timeout: 1);
        $this->login($rri, $conn);
        $start = microtime(true);
        $this->assertFalse($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: CHECK\nDomain: slow.de\n"));
        $this->assertLessThan(4, microtime(true) - $start);
    }

    public function testDisconnectAfterOperations(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect(['--disconnect-after=2']);
        $this->login($rri, $conn);
        $results = [];
        for ($i = 0; $i < 4; $i++) {
            $results[] = $rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: CHECK\nDomain: d{$i}.de\n");
        }
        $this->assertContains(false, $results, 'orders after the disconnect return false');
        $this->assertSame(false, end($results));
    }

    public function testOrderOverTheServerLimit(): void
    {
        $rri = new RRIClient();
        $conn = $this->connect();
        $this->login($rri, $conn);
        $this->assertFalse($rri->RRI_SendAndRead($conn, "Version: 5.0\nAction: CHECK\nDomain: x.de\nFiller: " . str_repeat('x', 70000) . "\n"),
            'the mock drops orders over 64 KB; the client reports it');
    }

    public function testConnectReportsWhyItFailed(): void
    {
        // The mock is plain TCP; RRIClient::connect() always uses TLS.
        $this->server = MockServer::rri($this);
        $this->expectException(EppException::class);
        $this->expectExceptionMessageMatches("/^Cannot connect to server '127.0.0.1': .+/");
        (new RRIClient())->connect(['host' => $this->server->host, 'port' => $this->server->port, 'timeout' => 3]);
    }
}
