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

use Pinga\Tembo\Registries\BeEpp;
use Pinga\Tembo\Registries\EeEpp;
use Pinga\Tembo\Registries\EuEpp;
use Pinga\Tembo\Registries\FiEpp;
use Pinga\Tembo\Registries\FrEpp;
use Pinga\Tembo\Registries\FredEpp;
use Pinga\Tembo\Registries\GenericEpp;
use Pinga\Tembo\Registries\GeEpp;
use Pinga\Tembo\Registries\GrEpp;
use Pinga\Tembo\Registries\HkEpp;
use Pinga\Tembo\Registries\HrEpp;
use Pinga\Tembo\Registries\IsEpp;
use Pinga\Tembo\Registries\ItEpp;
use Pinga\Tembo\Registries\LtEpp;
use Pinga\Tembo\Registries\LvEpp;
use Pinga\Tembo\Registries\MxEpp;
use Pinga\Tembo\Registries\NoEpp;
use Pinga\Tembo\Registries\PlEpp;
use Pinga\Tembo\Registries\PtEpp;
use Pinga\Tembo\Registries\RoEpp;
use Pinga\Tembo\Registries\RsEpp;
use Pinga\Tembo\Registries\SeEpp;
use Pinga\Tembo\Registries\SiEpp;
use Pinga\Tembo\Registries\SkEpp;
use Pinga\Tembo\Registries\UaEpp;
use Pinga\Tembo\Registries\VrsnEpp;

class EppRegistryFactory
{
    public static function create($registry)
    {
        switch ($registry) {
            case 'BE':
                return new BeEpp();
                break;
            case 'EE':
                return new EeEpp();
                break;
            case 'EU':
                return new EuEpp();
                break;
            case 'FI':
                return new FiEpp();
                break;
            case 'FR':
                return new FrEpp();
                break;
            case 'FRED':
                return new FredEpp();
                break;
            case 'GE':
                return new GeEpp();
                break;
            case 'GR':
                return new GrEpp();
                break;
            case 'HK':
                return new HkEpp();
                break;
            case 'HR':
                return new HrEpp();
                break;
            case 'IS':
                return new IsEpp();
                break;
            case 'IT':
                return new ItEpp();
                break;
            case 'LT':
                return new LtEpp();
                break;
            case 'LV':
                return new LvEpp();
                break;
            case 'MX':
                return new MxEpp();
                break;
            case 'NO':
                return new NoEpp();
                break;
            case 'PL':
                return new PlEpp();
                break;
            case 'PT':
                return new PtEpp();
                break;
            case 'RO':
                return new RoEpp();
                break;
            case 'RS':
                return new RsEpp();
                break;
            case 'SE':
                return new SeEpp();
                break;
            case 'SI':
                return new SiEpp();
                break;
            case 'SK':
                return new SkEpp();
                break;
            case 'UA':
                return new UaEpp();
                break;
            case 'VRSN':
                return new VrsnEpp();
                break;
            default:
                return new GenericEpp();
        }
    }
}