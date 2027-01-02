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

use PHPUnit\Framework\TestCase;

/**
 * A riftcell/epp-mock container: the EPP server (TLS) or the DENIC RRI server
 * (plain TCP), started with the given flags and removed when dropped.
 *
 * EPP_MOCK_IMAGE selects the image (default riftcell/epp-mock:v1.4.0).
 * Tests are skipped when Docker is not available.
 */
final class MockServer
{
    public const ADMIN_TOKEN = 'integration-test-token';

    private string $id;
    public string $host = '127.0.0.1';
    public int $port;
    public ?int $adminPort = null;

    private function __construct()
    {
    }

    public static function image(): string
    {
        return getenv('EPP_MOCK_IMAGE') ?: 'riftcell/epp-mock:v1.4.0';
    }

    /** The EPP server, with mock-epp-server flags such as --login-mode=always. */
    public static function epp(TestCase $test, array $flags = [], bool $admin = false): self
    {
        return self::start($test, 7700, null, $flags, $admin);
    }

    /** The RRI server, with mock-rri-server flags. */
    public static function rri(TestCase $test, array $flags = []): self
    {
        return self::start($test, 7701, '/mock-rri-server', $flags, false);
    }

    private static function start(TestCase $test, int $port, ?string $entrypoint, array $flags, bool $admin): self
    {
        exec('docker version --format "{{.Server.Version}}" 2>/dev/null', $out, $code);
        if ($code !== 0) {
            $test->markTestSkipped('Docker is not available.');
        }

        $command = ['docker', 'run', '-d', '--rm', '-p', "127.0.0.1::{$port}"];
        if ($admin) {
            array_push($command, '-p', '127.0.0.1::8700', '-e', 'EPP_MOCK_ADMIN_ADDR=0.0.0.0:8700',
                '-e', 'EPP_MOCK_ADMIN_TOKEN=' . self::ADMIN_TOKEN);
        }
        if ($entrypoint !== null) {
            array_push($command, '--entrypoint', $entrypoint);
        }
        $command[] = self::image();
        $command = array_merge($command, $flags);

        $server = new self();
        $server->id = self::run($command);
        $server->port = self::mappedPort($server->id, $port);
        if ($admin) {
            $server->adminPort = self::mappedPort($server->id, 8700);
        }
        for ($i = 0; $i < 100; $i++) {
            $logs = shell_exec('docker logs ' . escapeshellarg($server->id) . ' 2>&1') ?? '';
            if (str_contains($logs, 'listening on')) {
                usleep(200000); // and the admin listener, which logs after
                return $server;
            }
            usleep(100000);
        }
        $server->stop();
        throw new \RuntimeException("Mock server did not start:\n{$logs}");
    }

    private static function run(array $command): string
    {
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new \RuntimeException('docker run failed: ' . implode("\n", $out));
        }

        return trim((string) end($out));
    }

    private static function mappedPort(string $id, int $port): int
    {
        $mapping = trim((string) shell_exec('docker port ' . escapeshellarg($id) . " {$port}/tcp"));

        return (int) substr(strrchr(strtok($mapping, "\n"), ':'), 1);
    }

    /** Connection parameters for Epp::connect(); no client certificate. */
    public function eppParams(array $overrides = []): array
    {
        return $overrides + [
            'host' => $this->host, 'port' => $this->port, 'timeout' => 10, 'tls' => '1.2',
            'bind' => false, 'bindip' => '', 'verify_peer' => false, 'verify_peer_name' => false,
            'cafile' => '', 'local_cert' => '', 'local_pk' => '', 'passphrase' => '', 'allow_self_signed' => true,
        ];
    }

    /** Calls the admin API; returns the decoded JSON answer. */
    public function admin(string $path, ?array $body = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Authorization: Bearer " . self::ADMIN_TOKEN . "\r\nContent-Type: application/json",
            'content' => $body === null ? '' : json_encode($body),
            'ignore_errors' => true,
        ]]);
        $answer = file_get_contents("http://{$this->host}:{$this->adminPort}{$path}", false, $context);

        return json_decode((string) $answer, true) ?? [];
    }

    public function logs(): string
    {
        return shell_exec('docker logs ' . escapeshellarg($this->id) . ' 2>&1') ?? '';
    }

    public function stop(): void
    {
        if (isset($this->id)) {
            exec('docker rm -f ' . escapeshellarg($this->id) . ' >/dev/null 2>&1');
            unset($this->id);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
