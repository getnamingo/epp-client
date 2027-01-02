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
 * Based in part on phprri by Bigwern/phprri and DENIC
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

namespace Pinga\Tembo;

use Pinga\Tembo\Epp;
use Pinga\Tembo\Exception\EppException;
use Pinga\Tembo\Exception\EppNotConnectedException;

class RRIClient extends Epp
{
    /**
     * connect
     */
    public function connect($params = array())
    {
        $readTimeout = $this->validatedReadTimeout($params);
        $host = (string)$params['host'];
        $port = (int)$params['port'];
        $timeout = (int)$params['timeout'];

        $this->disconnect();
        error_clear_last();
        $this->resource = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);

        if (!$this->resource) {
            // TLS failures leave $errstr empty; the reason is in the PHP warning.
            $reason = $errstr !== '' ? $errstr : (error_get_last()['message'] ?? 'unknown error');
            $this->resource = null;
            throw new EppException("Cannot connect to server '{$host}': {$reason}");
        }
        // Optional: seconds to wait for each answer (default_socket_timeout otherwise).
        $this->applyReadTimeout($readTimeout);

        return $this->resource;
    }

    /**
     * Largest answer accepted, in bytes.
     */
    protected int $maxAnswerLength = 16 * 1024 * 1024;

    /**
     * RRI_SendAndRead
     *
     * Sends an order and returns the answer, or false when the connection
     * fails, closes or times out before the whole answer has arrived.
     * The client's own connection is closed on failure; callers supplying their
     * own stream must discard it after false.
     */
    public function RRI_SendAndRead($conn, $order)
    {
        if (!is_resource($conn)) {
            return false;
        }
        $fail = function () use ($conn): bool {
            if ($conn === $this->resource) {
                $this->disconnect();
            }
            return false;
        };
        $frame = pack("N", strlen($order)) . $order; // length of order (network byte order), then the order
        for ($written = 0; $written < strlen($frame); $written += $n) {
            $n = @fwrite($conn, substr($frame, $written));
            if ($n === false || $n === 0) {
                return $fail();
            }
        }
        $nlen = @stream_get_contents($conn, 4); // 4-byte length of answer
        if ($nlen === false || strlen($nlen) !== 4) {
            return $fail();
        }
        $length = unpack("N", $nlen)[1];
        if ($length > $this->maxAnswerLength) {
            return $fail();
        }
        // @stream_get_contents() reads until it has $length bytes, the
        // connection closes or the stream timeout expires.
        $answer = $length === 0 ? '' : @stream_get_contents($conn, $length);
        if ($answer === false || strlen($answer) !== $length) {
            return $fail();
        }
        return $answer;
    }
}
