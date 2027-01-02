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

namespace Pinga\Tembo\Exception;

class EppException extends \Exception
{
    /** Safe summary of EPP extValue reasons. */
    public ?string $reason = null;

    public function getReason(): string
    {
        return $this->reason ?? '';
    }

    public function withReason(string $reason): static
    {
        $this->reason = $reason !== '' ? $reason : null;

        return $this;
    }

    private static function reasonSummary(string $reason): string
    {
        $credential = preg_match('/\b(?:pw|pwType|newPW|password|authInfo|authCode)\b/i', $reason);
        $field = $credential ? 'Credential' : 'Parameter';

        return match (true) {
            stripos($reason, 'MaxLength') !== false => "$field exceeds the maximum permitted length.",
            stripos($reason, 'MinLength') !== false => "$field is shorter than the minimum permitted length.",
            $credential === 1 => 'Invalid credential or authorization information.',
            stripos($reason, 'pattern') !== false => 'Parameter does not match the required format.',
            default => 'Registry supplied additional validation details.',
        };
    }

    public static function reasonOf(?\SimpleXMLElement $result): string
    {
        $reasons = [];

        foreach ($result->extValue ?? [] as $extValue) {
            $reason = trim((string)$extValue->reason);
            if ($reason !== '') {
                $reasons[] = self::reasonSummary($reason);
            }
        }

        return implode(' ', array_unique($reasons));
    }
}