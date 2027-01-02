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

/** Connecting, TLS options, login, hello and logout. */
final class EppSessionTest extends IntegrationTestCase
{
    private static ?MockServer $server = null;

    public function setUp(): void
    {
        self::$server ??= MockServer::epp($this);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server = null;
    }

    public function testConnectsWithoutAClientCertificate(): void
    {
        $epp = new GenericEpp();
        $greeting = $epp->connect(self::$server->eppParams());
        $this->assertStringContainsString('<svID>', $greeting);
        $epp->disconnect();
    }

    public function testConnectsWithAClientCertificate(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $options = ['digest_alg' => 'sha256'];
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'registrar-a'], $key, $options), null, $key, 1, $options);
        $dir = sys_get_temp_dir() . '/tembo-it-' . bin2hex(random_bytes(4));
        mkdir($dir);
        openssl_x509_export_to_file($cert, "{$dir}/cert.pem");
        openssl_pkey_export_to_file($key, "{$dir}/key.pem", 'secret');
        try {
            $epp = $this->client(self::$server, params: ['local_cert' => "{$dir}/cert.pem", 'local_pk' => "{$dir}/key.pem", 'passphrase' => 'secret']);
            $this->assertCode(1500, $epp->logout());
        } finally {
            array_map('unlink', glob("{$dir}/*"));
            rmdir($dir);
        }
    }

    public function testConnectWithAMissingCertificateFileExplainsWhy(): void
    {
        $this->expectException(EppException::class);
        $this->expectExceptionMessageMatches("/^Cannot connect to server '127.0.0.1': .+/");
        (new GenericEpp())->connect(self::$server->eppParams(['local_cert' => '/nonexistent/cert.pem']));
    }

    public function testTls13(): void
    {
        $epp = new GenericEpp();
        $this->assertStringContainsString('<greeting>', $epp->connect(self::$server->eppParams(['tls' => '1.3'])));
        $this->assertTrue(stream_get_meta_data($this->resourceOf($epp))['crypto']['protocol'] === 'TLSv1.3');
    }

    public function testVerifyingTheSelfSignedCertificateFails(): void
    {
        $this->expectException(EppException::class);
        (new GenericEpp())->connect(self::$server->eppParams(['verify_peer' => true, 'allow_self_signed' => false]));
    }

    public function testLoginHelloLogout(): void
    {
        $epp = $this->client(self::$server);
        $this->assertStringContainsString('<greeting>', $epp->hello());
        $this->assertCode(1000, $epp->domainCheck(['domains' => ['free.example']]));
        $this->assertCode(1500, $epp->logout());
        $this->assertCode(2002, $epp->domainCheck(['domains' => ['free.example']]), 'after logout the client refuses');
    }

    public function testSecondLoginOnTheSameConnectionIsRefused(): void
    {
        $epp = $this->client(self::$server);
        $result = $epp->login(['clID' => 'registrar-a', 'pw' => 'password']);
        $this->assertSame(2002, $result['code'] ?? null, json_encode($result));
    }

    public function testCustomLoginServices(): void
    {
        $epp = new GenericEpp();
        $epp->connect(self::$server->eppParams());
        $epp->setLoginObjects(['urn:ietf:params:xml:ns:domain-1.0']);
        $epp->setLoginExtensions(['urn:ietf:params:xml:ns:secDNS-1.1', 'urn:ietf:params:xml:ns:rgp-1.0', 'urn:ietf:params:xml:ns:epp:fee-1.0']);
        $this->assertCode(1000, $epp->login(['clID' => 'registrar-a', 'pw' => 'password']));
        $this->assertCode(1000, $epp->domainCheck(['domains' => ['free.example']]));
    }

    public function testDisconnectAfterLogout(): void
    {
        $epp = $this->client(self::$server);
        $this->assertCode(1500, $epp->logout());
        $epp->disconnect();
        $this->assertNull($this->resourceOf($epp));
    }

    private function resourceOf(GenericEpp $epp): mixed
    {
        return (new \ReflectionProperty($epp, 'resource'))->getValue($epp);
    }
}
