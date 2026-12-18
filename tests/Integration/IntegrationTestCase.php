<?php

namespace Pinga\Tembo\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Pinga\Tembo\Registries\GenericEpp;

abstract class IntegrationTestCase extends TestCase
{
    /** A client connected to $server and, unless $login is false, logged in as $clID. */
    protected function client(MockServer $server, string $clID = 'registrar-a', bool $login = true, array $params = []): GenericEpp
    {
        $epp = new GenericEpp();
        $greeting = $epp->connect($server->eppParams($params));
        $this->assertStringContainsString('<greeting>', $greeting);
        if ($login) {
            $result = $epp->login(['clID' => $clID, 'pw' => 'password', 'prefix' => 'it']);
            $this->assertSame(1000, $result['code'] ?? null, 'login: ' . json_encode($result));
        }

        return $epp;
    }

    /** Asserts a command result has the expected EPP code and no error. */
    protected function assertCode(int $code, mixed $result, string $what = ''): void
    {
        $this->assertIsArray($result, $what);
        $this->assertSame($code, $result['code'] ?? null, trim("{$what} " . json_encode($result, JSON_PARTIAL_OUTPUT_ON_ERROR)));
    }
}
