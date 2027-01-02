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

namespace Pinga\Tembo;

interface EppRegistryInterface
{
    public function connect(array $params);
    public function readResponse();
    public function writeRequest(string $xml);
    public function disconnect();

    public function login(array $params);
    public function logout(array $params);
    public function hello();

    public function hostCheck(array $params);
    public function hostInfo(array $params);
    public function hostCreate(array $params);
    public function hostUpdate(array $params);
    public function hostUpdateStatus(array $params);
    public function hostDelete(array $params);

    public function contactCheck(array $params);
    public function contactInfo(array $params);
    public function contactCreate(array $params);
    public function contactUpdate(array $params);
    public function contactUpdateAuthinfo(array $params);
    public function contactUpdateStatus(array $params);
    public function contactDelete(array $params);
    public function contactTransfer(array $params);

    public function domainCheck(array $params);
    public function domainCheckClaims(array $params);
    public function domainCheckFee(array $params);
    public function domainInfo(array $params);
    public function domainCreate(array $params);
    public function domainCreateDNSSEC(array $params);
    public function domainCreateClaims(array $params);
    public function domainCreateSunrise(array $params);
    public function domainUpdateNS(array $params);
    public function domainUpdateContact(array $params);   
    public function domainUpdateStatus(array $params);
    public function domainUpdateAuthinfo(array $params);
    public function domainUpdateDNSSEC(array $params);
    public function domainTransfer(array $params);
    public function domainRenew(array $params);
    public function domainDelete(array $params);
    public function domainRestore(array $params);
    public function domainReport(array $params);

    public function pollReq();
    public function pollAck(array $params);

    public function rawXml(array $params);
}
