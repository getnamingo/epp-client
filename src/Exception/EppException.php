<?php

/*
 * Namingo EPP Client
 *
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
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
    /** The registry's explanation (<extValue><reason>), if it gave one. */
    protected string $reason = '';

    public function getReason(): string
    {
        return $this->reason;
    }

    public function withReason(string $reason): static
    {
        $this->reason = $reason;

        return $this;
    }

    /**
     * The <extValue><reason> texts of an EPP result, joined with "; ".
     */
    public static function reasonOf(?\SimpleXMLElement $result): string
    {
        $reasons = [];
        foreach ($result->extValue ?? [] as $extValue) {
            $reason = trim((string)$extValue->reason);
            if ($reason !== '') {
                $reasons[] = $reason;
            }
        }

        return implode('; ', $reasons);
    }
}