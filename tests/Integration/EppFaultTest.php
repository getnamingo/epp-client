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
use Pinga\Tembo\Registries\GenericEpp;

/**
 * Registry faults injected by the mock: the client must report each one as an
 * error, never hang past its timeout, crash or return a wrong answer.
 */
final class EppFaultTest extends IntegrationTestCase
{
    private string $socketTimeout;
    /** The mock of the running test; dropping it removes the container. */
    private ?MockServer $server = null;

    private function mock(array $flags): MockServer
    {
        return $this->server = MockServer::epp($this, $flags);
    }

    protected function setUp(): void
    {
        // The client reads with PHP's default_socket_timeout (no own setting).
        $this->socketTimeout = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', '3');
    }

    protected function tearDown(): void
    {
        ini_set('default_socket_timeout', $this->socketTimeout);
        $this->server = null;
    }

    private function seconds(callable $fn): float
    {
        $start = microtime(true);
        $fn();

        return microtime(true) - $start;
    }

    public function testRejectedLogin(): void
    {
        $epp = $this->client($this->mock(['--login-mode=always']), login: false);
        $result = $epp->login(['clID' => 'registrar-a', 'pw' => 'wrong']);
        $this->assertSame(2200, $result['code'] ?? null, json_encode($result));
        $this->assertCode(2002, $epp->domainCheck(['domains' => ['a.example']]), 'still logged out');
    }

    public function testLoginSucceedsAfterFlapping(): void
    {
        $epp = $this->client($this->mock(['--login-mode=flap', '--login-fail-count=2']), login: false);
        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            $codes[] = $epp->login(['clID' => 'registrar-a', 'pw' => 'password'])['code'] ?? null;
        }
        $this->assertSame([2200, 2200, 1000], $codes);
    }

    public function testServerClosesTheConnectionOnLogin(): void
    {
        $epp = $this->client($this->mock(['--login-mode=disconnect']), login: false);
        $result = $epp->login(['clID' => 'registrar-a', 'pw' => 'password']);
        $this->assertArrayHasKey('error', $result);
        $this->assertArrayNotHasKey('code', $result);
    }

    public function testLoginThatNeverAnswersTimesOut(): void
    {
        $epp = $this->client($this->mock(['--login-mode=hang']), login: false);
        $result = null;
        $elapsed = $this->seconds(function () use ($epp, &$result): void {
            $result = $epp->login(['clID' => 'registrar-a', 'pw' => 'password']);
        });
        $this->assertArrayHasKey('error', $result);
        $this->assertLessThan(10, $elapsed, 'gives up at default_socket_timeout');
    }

    public function testReadTimeoutOption(): void
    {
        ini_set('default_socket_timeout', '60');
        $server = $this->mock(['--login-mode=hang']);
        $epp = new GenericEpp();
        $epp->connect($server->eppParams(['read_timeout' => 2]));
        $result = null;
        $elapsed = $this->seconds(function () use ($epp, &$result): void {
            $result = $epp->login(['clID' => 'registrar-a', 'pw' => 'password']);
        });
        $this->assertSame('Timed out waiting for a response.', $result['error'] ?? null);
        $this->assertLessThan(6, $elapsed, 'read_timeout applies, not the 60 s default_socket_timeout');
    }

    public function testSlowGreetingTimesOut(): void
    {
        $server = $this->mock(['--connect-delay=8s']);
        $elapsed = $this->seconds(function () use ($server): void {
            try {
                (new GenericEpp())->connect($server->eppParams(['timeout' => 3]));
                $this->fail('connect should fail while the greeting is delayed');
            } catch (EppException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        });
        $this->assertLessThan(8, $elapsed);
    }

    public function testSlowResponsesWithinTheTimeout(): void
    {
        $epp = $this->client($this->mock(['--response-delay=1s']));
        $this->assertCode(1000, $epp->domainCheck(['domains' => ['slow.example']]));
    }

    public function testSlowResponsesPastTheTimeout(): void
    {
        $epp = $this->client($this->mock(['--response-delay=6s']));
        $result = $epp->domainCheck(['domains' => ['slow.example']]);
        $this->assertArrayHasKey('error', $result);
        $this->assertArrayNotHasKey('code', $result);
    }

    public function testDisconnectAfterOperations(): void
    {
        $epp = $this->client($this->mock(['--disconnect-after=2']));
        $this->assertCode(1000, $epp->domainCheck(['domains' => ['one.example']]));
        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            $codes[] = $epp->domainCheck(['domains' => ['more.example']]);
        }
        $failed = array_filter($codes, static fn (array $r): bool => isset($r['error']));
        $this->assertNotEmpty($failed, 'operations after the disconnect fail: ' . json_encode($codes));
        foreach ($failed as $r) {
            $this->assertArrayNotHasKey('code', $r);
        }
        $this->assertCode(2002, $epp->domainCheck(['domains' => ['more.example']]), 'further commands are refused locally after a broken stream');
    }

    public function testLengthHeaderLongerThanTheFrame(): void
    {
        $epp = $this->client($this->mock(['--malformed-frame=length_overflow']));
        $result = null;
        $elapsed = $this->seconds(function () use ($epp, &$result): void {
            $result = $epp->domainCheck(['domains' => ['overflow.example']]);
        });
        $this->assertArrayHasKey('error', $result, 'a frame shorter than its header is an error, not a parsed answer');
        $this->assertStringContainsString('Connection closed or timed out', $result['error']);
        $this->assertLessThan(10, $elapsed);
    }

    public function testInvalidXmlFrame(): void
    {
        $epp = $this->client($this->mock(['--malformed-frame=invalid_xml']));
        $result = $epp->domainCheck(['domains' => ['bad.example']]);
        $this->assertSame('Error parsing the XML response.', $result['error'] ?? null);
        $this->assertCode(1000, $epp->domainCheck(['domains' => ['good.example']]), 'the next answer is fine');
    }

    public function testGarbageFrame(): void
    {
        $epp = $this->client($this->mock(['--malformed-frame=garbage']));
        $result = $epp->domainCheck(['domains' => ['bad.example']]);
        $this->assertSame('Error parsing the XML response.', $result['error'] ?? null);
        $this->assertCode(1000, $epp->domainCheck(['domains' => ['good.example']]), 'the next answer is fine');
    }

    public function testConnectionRefused(): void
    {
        $server = $this->mock([]);
        $params = $server->eppParams();
        $server->stop();
        $this->expectException(EppException::class);
        $this->expectExceptionMessageMatches("/^Cannot connect to server '127.0.0.1': .+/");
        (new GenericEpp())->connect($params);
    }
}
