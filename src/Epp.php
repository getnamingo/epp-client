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

use Pinga\Tembo\Exception\EppException;
use Pinga\Tembo\Exception\EppNotConnectedException;
use Pinga\Tembo\Internal\NullLogger;
use Psr\Log\LoggerInterface;

abstract class Epp implements EppRegistryInterface
{
    protected $resource;
    protected $isLoggedIn;
    protected $prefix;
    protected string $logPath = __DIR__ . '/../log';
    protected $commonLogger;
    protected $requestLogger;
    protected $responseLogger;
    protected bool $loggingEnabled = true;

    /**
     * Largest response frame accepted, in bytes. A larger length header
     * means a corrupt or out-of-sync stream.
     */
    protected int $maxResponseLength = 16 * 1024 * 1024;

    /**
     * Default login objects.
     * Can be overridden via setLoginObjects()
     */
    protected array $loginObjects = [
        'urn:ietf:params:xml:ns:domain-1.0',
        'urn:ietf:params:xml:ns:contact-1.0',
        'urn:ietf:params:xml:ns:host-1.0',
    ];

    /**
     * Default login extensions.
     * Can be overridden via setLoginExtensions()
     */
    protected $loginExtensions = [
        'urn:ietf:params:xml:ns:secDNS-1.1',
        'urn:ietf:params:xml:ns:rgp-1.0',
    ];

    public function __construct()
    {
        if (!extension_loaded('SimpleXML')) {
            throw new \Exception('PHP extension SimpleXML is not loaded.');
        }

        // Create the loggers
        $this->responseLogger = new NullLogger();
        $this->requestLogger  = new NullLogger();
        $this->commonLogger   = new NullLogger();

        $this->loggingEnabled = false;
    }

    /**
     * connect
     */
    public function connect($params = array())
    {
        $readTimeout = $this->validatedReadTimeout($params);
        $host = (string)$params['host'];
        $port = (int)$params['port'];
        $timeout = (int)$params['timeout'];
        $tls = (string)$params['tls'];
        $bind = (string)$params['bind'];
        $bindip = (string)$params['bindip'];
        if ($tls !== '1.3' && $tls !== '1.2' && $tls !== '1.1') {
            throw new EppException('Invalid TLS version specified.');
        }
        $opts = array(
            'ssl' => array(
            'verify_peer' => (bool)$params['verify_peer'],
            'verify_peer_name' => (bool)$params['verify_peer_name'],
            'allow_self_signed' => (bool)$params['allow_self_signed'],
            'min_tls_version' => $tls
            )
        );
        // An empty file name is an error to OpenSSL: only pass the files given,
        // so that servers that need no client certificate can be reached.
        foreach (['cafile', 'local_cert', 'local_pk', 'passphrase'] as $option) {
            if ((string)($params[$option] ?? '') !== '') {
                $opts['ssl'][$option] = (string)$params[$option];
            }
        }
        if ($bind) {
            $opts['socket'] = array('bindto' => $bindip);
        }
        $context = stream_context_create($opts);
        $this->disconnect();
        error_clear_last();
        $this->resource = @stream_socket_client("tls://{$host}:{$port}", $errno, $errmsg, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!$this->resource) {
            // TLS failures leave $errmsg empty; the reason is in the PHP warning.
            $reason = $errmsg !== '' ? $errmsg : (error_get_last()['message'] ?? 'unknown error');
            $this->resource = null;
            throw new EppException("Cannot connect to server '{$host}': {$reason}");
        }
        // Optional: seconds to wait for each response (default_socket_timeout otherwise).
        $this->applyReadTimeout($readTimeout);

        return $this->readResponse();
    }

    /** Validate before opening a socket; omitted or null keeps the PHP default. */
    protected function validatedReadTimeout(array $params): ?int
    {
        $value = $params['read_timeout'] ?? null;
        if ($value === null) {
            return null;
        }
        if ((!is_int($value) && !is_string($value))
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new EppException('read_timeout must be a positive integer in seconds.');
        }
        return (int)$value;
    }

    protected function applyReadTimeout(?int $timeout): void
    {
        if ($timeout !== null && !stream_set_timeout($this->resource, $timeout)) {
            $this->disconnect();
            throw new EppException('Unable to set read_timeout on the connection.');
        }
    }

    /** Discard a broken stream without retrying a potentially executed command. */
    protected function failTransport(string $message): never
    {
        $this->disconnect();
        throw new EppException($message);
    }

    /**
     * readResponse
     */
    public function readResponse()
    {
        if (!is_resource($this->resource)) {
            $this->failTransport('Not connected');
        }
        $hdr = @stream_get_contents($this->resource, 4);
        if ($hdr === false) {
            $timedOut = stream_get_meta_data($this->resource)['timed_out'] ?? false;
            $this->failTransport($timedOut ? 'Timed out waiting for a response.' : 'Connection appears to have closed.');
        }
        if (strlen($hdr) < 4) {
            if (stream_get_meta_data($this->resource)['timed_out'] ?? false) {
                $this->failTransport('Timed out waiting for a response.');
            }
            $this->failTransport('Failed to read header from the connection.');
        }
        $length = unpack('N', $hdr)[1];
        if ($length <= 4 || $length > $this->maxResponseLength) {
            $this->failTransport("Invalid response length {$length}.");
        }
        // One fread() returns at most one TLS record (about 8 KB): read until
        // the whole frame is in, or the next response would start mid-frame.
        $xml = @stream_get_contents($this->resource, $length - 4);
        if ($xml === false || strlen($xml) !== $length - 4) {
            $got = $xml === false ? 0 : strlen($xml);
            $this->failTransport('Connection closed or timed out after ' . $got . ' of ' . ($length - 4) . ' response bytes.');
        }
        $xml = preg_replace('/></', ">\n<", $xml);
        $this->_response_log($xml);
        return $xml;
    }

    /**
     * Fields describing a failed command: the message and, when the registry
     * answered with an EPP result code, that code (for example 2303) and its
     * explanation from <extValue><reason>, if any.
     */
    protected function errorFields(\Throwable $e): array
    {
        $fields = ['error' => $e->getMessage()];
        if ((int) $e->getCode() > 0) {
            $fields['code'] = (int) $e->getCode();
        }
        if ($e instanceof EppException && $e->reason !== null) {
            $fields['reason'] = $e->reason;
        }

        return $fields;
    }

    /**
     * writeRequest
     */
    public function writeRequest($xml)
    {
        if (!is_resource($this->resource)) {
            $this->failTransport('Not connected');
        }
        $this->_request_log($xml);
        $frame = pack('N', (strlen($xml) + 4)) . $xml;
        for ($written = 0; $written < strlen($frame); $written += $n) {
            error_clear_last();
            $n = @fwrite($this->resource, substr($frame, $written));
            if ($n === false || $n === 0) {
                $reason = error_get_last()['message'] ?? '';
                $this->failTransport('Error writing to the connection.' . ($n === false && $reason !== '' ? ' ' . $reason : ''));
            }
        }
        $responseXml = $this->readResponse();
        // Collect libxml errors instead of printing a warning per bad answer.
        $internalErrors = libxml_use_internal_errors(true);
        // Try to load the XML without namespace first
        $r = simplexml_load_string($responseXml);
        if ($r === false || (!isset($r->response) && !isset($r->greeting))) {
            // If loading without namespace fails, try loading with the epp namespace
            $r = simplexml_load_string($responseXml, null, 0, 'epp', true);
        }
        libxml_clear_errors();
        libxml_use_internal_errors($internalErrors);
        if ($r === false) {
            throw new EppException('Error parsing the XML response.');
        }
        if (!isset($r->response->result['code']) && !(isset($r->greeting) && preg_match('/<(?:[\w.-]+:)?hello(?:\s|\/|>)/', $xml))) {
            throw new EppException('Invalid EPP response: missing result code.');
        }
        if (isset($r->response->result) && (int)$r->response->result->attributes()->code >= 2000) {
            $code = (int)$r->response->result->attributes()->code;
            $exception = (new EppException((string)$r->response->result->msg, $code))
                ->withReason(EppException::reasonOf($r->response->result));
            if (in_array($code, [2500, 2501, 2502], true)) {
                $this->disconnect();
            }
            throw $exception;
        }
        return $r;
    }

    /**
     * Fill a request template.
     *
     * $from holds '/{{ name }}/' placeholders and clean-up regexes, $to the
     * matching values. All placeholders are replaced in one pass, so values are
     * inserted literally: "$1", "\1" or "{{ clTRID }}" in a value stay as they
     * are (preg_replace() treated them as backreferences and placeholders).
     * The clean-up regexes then run in order, as before.
     */
    protected function fillTemplate(array $from, array $to, string $template): string
    {
        $values = [];
        $patterns = [];
        $to = array_values($to);
        foreach (array_values($from) as $i => $pattern) {
            $value = (string)($to[$i] ?? '');
            if (preg_match('/^\/\{\{ ([A-Za-z0-9_]+) \}\}\/$/D', $pattern, $m)) {
                $values['{{ ' . $m[1] . ' }}'] ??= $value;
            } else {
                $patterns[$pattern] = $value;
            }
        }
        $xml = strtr($template, $values);
        foreach ($patterns as $pattern => $value) {
            $xml = preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $value), $xml);
        }

        return $xml;
    }

    /**
     * The <rgp:report> of a restore report (RFC 3915), from $params:
     * preData, postData, delTime, resTime, resReason, statements (two) and
     * other. Values not given keep the old placeholder text, so existing
     * callers send the same report; pass real data for a real registry.
     */
    protected function rgpReport(array $params): string
    {
        $defaults = [
            'preData' => 'Pre-delete registration data goes here. Both XML and free text are allowed.',
            'postData' => 'Post-restore registration data goes here. Both XML and free text are allowed.',
            'delTime' => '2019-10-10T22:00:00.0Z',
            'resTime' => '2019-10-20T22:00:00.0Z',
            'resReason' => 'Registrant error.',
            'statements' => [
                'This registrar has not restored the Registered Name in order to assume the rights to use or sell the Registered Name for itself or for any third party.',
                'The information in this report is true to best of this registrars knowledge, and this registrar acknowledges that intentionally supplying false information in this report shall constitute an incurable material breach of the Registry-Registrar Agreement.',
            ],
            'other' => 'Supporting information goes here.',
        ];
        $value = static function (string $key) use ($params, $defaults) {
            $v = $params[$key] ?? null;
            if ($v === null || $v === '') {
                return $defaults[$key];
            }
            if ($key === 'delTime' || $key === 'resTime') {
                if ($v instanceof \DateTimeInterface) {
                    $date = \DateTimeImmutable::createFromInterface($v);
                } else {
                    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/iD', $v)) {
                        throw new EppException("Invalid restore report date: {$key} must be RFC 3339.");
                    }
                    try {
                        $date = new \DateTimeImmutable($v);
                    } catch (\Exception $e) {
                        throw new EppException("Invalid restore report date: {$key} must be RFC 3339.");
                    }
                    if (\DateTimeImmutable::getLastErrors() !== false) {
                        throw new EppException("Invalid restore report date: {$key} must be RFC 3339.");
                    }
                }
                $date = $date->setTimezone(new \DateTimeZone('UTC'));
                return $date->format($date->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
            }
            return $v;
        };
        $statements = array_values((array)$value('statements'));
        if (count($statements) !== 2 || count(array_filter($statements, static fn ($v) => is_string($v) && trim($v) !== '')) !== 2) {
            throw new EppException('A restore report needs exactly two statements.');
        }
        $report = '<rgp:report>';
        foreach (['preData', 'postData', 'delTime', 'resTime', 'resReason'] as $key) {
            $report .= "<rgp:{$key}>" . htmlspecialchars((string)$value($key)) . "</rgp:{$key}>";
        }
        foreach ($statements as $statement) {
            $report .= '<rgp:statement>' . htmlspecialchars((string)$statement) . '</rgp:statement>';
        }
        if (($params['other'] ?? null) !== false) { // false leaves <rgp:other> out
            $report .= '<rgp:other>' . htmlspecialchars((string)$value('other')) . '</rgp:other>';
        }

        return $report . '</rgp:report>';
    }

    /**
     * Insert optional raw EPP extension elements.
     */
    protected function insertExtensions(string $xml, array $extensions = []): string
    {
        if (empty($extensions)) {
            return $xml;
        }

        $content = implode("\n", $extensions);

        if (str_contains($xml, '</extension>')) {
            return str_replace('</extension>', $content . "\n</extension>", $xml);
        }

        return str_replace('<clTRID>', "<extension>\n{$content}\n</extension>\n<clTRID>", $xml);
    }

    private static function feeNamespace($version): string
    {
        return match ($version) {
            '1.0' => 'urn:ietf:params:xml:ns:epp:fee-1.0',
            '0.9' => 'urn:ietf:params:xml:ns:fee-0.9',
            default => throw new EppException('Unsupported fee version.'),
        };
    }

    private function acknowledgeFee(string $xml, array $params, string $command): string
    {
        if (!array_key_exists('feeAmount', $params)) {
            return $xml;
        }
        if ($command === 'transfer' && $params['op'] !== 'request') {
            throw new EppException('Only transfer requests can acknowledge fees.');
        }
        $ns = self::feeNamespace($params['feeVersion'] ?? '0.9');
        $currency = $params['currency'] ?? null;
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
            throw new EppException('A three-letter fee currency is required.');
        }
        $amounts = is_array($params['feeAmount']) ? $params['feeAmount'] : [$params['feeAmount']];
        if (!$amounts || !array_is_list($amounts)) {
            throw new EppException('Expected one or more fee amounts.');
        }
        $fee = "<fee:$command xmlns:fee=\"$ns\"><fee:currency>$currency</fee:currency>";
        foreach ($amounts as $amount) {
            if (!is_string($amount) || !preg_match('/^[0-9]+(?:[.][0-9]+)?$/D', $amount)) {
                throw new EppException('Fee amounts must be non-negative decimal strings.');
            }
            $fee .= "<fee:fee>$amount</fee:fee>";
        }
        return $this->insertExtensions($xml, [$fee . "</fee:$command>"]);
    }

    /**
     * disconnect
     */
    public function disconnect()
    {
        $resource = $this->resource;
        $this->resource = null;
        $this->isLoggedIn = false;
        if (is_resource($resource)) {
            fclose($resource);
        }
    }

    /**
    * wrapper for functions
    */
    public function __call($func, $args)
    {
        if (!function_exists($func)) {
            throw new \Exception("Call to undefined method Epp::$func().");
        }

        if ($func === 'connect') {
            try {
                $result = call_user_func_array($func, $args);
            } catch (\ErrorException $e) {
                throw new EppException($e->getMessage());
            }

            if (!is_resource($this->resource)) {
                throw new EppException('An error occured while trying to connect to EPP server.');
            }

            $result = null;
        } elseif (!is_resource($this->resource)) {
            throw new EppNotConnectedException();
        } else {
            array_unshift($args, $this->resource);
            try {
                $result = call_user_func_array($func, $args);
            } catch (\ErrorException $e) {
                throw new EppException($e->getMessage());
            }
        }

        return $result;
    }

    /**
     * login
     */
    public function login($params = array())
    {
        $return = [];

        try {
            $prefix = $params['prefix'] ?? 'tembo';
            $clID = $params['clID'] ?? '';
            $pw = $params['pw'] ?? '';
            $newpw = $params['newpw'] ?? null;
            $clTRID = htmlspecialchars($prefix . '-login-' . str_replace('.', '', round(microtime(true), 3)));

            $xml = new \XMLWriter();
            $xml->openMemory();
            $xml->startDocument('1.0', 'UTF-8');

            $xml->startElement('epp');
            $xml->writeAttribute('xmlns', 'urn:ietf:params:xml:ns:epp-1.0');
            $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
            $xml->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd');

            $xml->startElement('command');
            $xml->startElement('login');

            $xml->writeElement('clID', $clID);
            $xml->startElement('pw');
            $xml->writeCData($pw);
            $xml->endElement(); // pw

            if (!empty($newpw)) {
                $xml->startElement('newPW');
                $xml->writeCData($newpw);
                $xml->endElement(); // newPW
            }

            $xml->startElement('options');
            $xml->writeElement('version', '1.0');
            $xml->writeElement('lang', 'en');
            $xml->endElement(); // options

            $xml->startElement('svcs');

            $this->addLoginObjects($xml);
            $this->addLoginExtensions($xml);

            $xml->endElement(); // svcs
            $xml->endElement(); // login

            $xml->writeElement('clTRID', $clTRID);

            $xml->endElement(); // command
            $xml->endElement(); // epp

            $xmlString = $xml->outputMemory();

            $r = $this->writeRequest($xmlString);
            $code = (int)$r->response->result->attributes()->code;

            if ($code === 1000) {
                $this->isLoggedIn = true;
                $this->prefix = $prefix;
            }

            $return = [
                'code' => $code,
                'msg' => $r->response->result->msg
            ];
        } catch (\Exception $e) {
            $return = [
                ...$this->errorFields($e)
            ];
        }

        return $return;
    }

    protected function addLoginObjects(\XMLWriter $xml): void
    {
        if (empty($this->loginObjects)) {
            return;
        }

        foreach ($this->loginObjects as $uri) {
            $xml->writeElement('objURI', $uri);
        }
    }

    protected function addLoginExtensions(\XMLWriter $xml): void
    {
        if (empty($this->loginExtensions)) {
            return;
        }

        $xml->startElement('svcExtension');

        foreach ($this->loginExtensions as $uri) {
            $xml->writeElement('extURI', $uri);
        }

        $xml->endElement();
    }

    public function setLoginObjects(array $objURIs): void
    {
        $this->loginObjects = $objURIs;
    }

    public function setLoginExtensions(array $extURIs): void
    {
        $this->loginExtensions = $extURIs;
    }

    public function setLogPath(string $path): void
    {
        $this->logPath = rtrim($path, '/');
        $this->loggingEnabled = true;

        $this->initLoggers();
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->loggingEnabled = true;
        if (is_object($logger) && method_exists($logger, 'info')) {
            $this->commonLogger   = $logger;
            $this->requestLogger  = $logger;
            $this->responseLogger = $logger;
        }
    }

    public function setLoggers(
        LoggerInterface $common,
        ?LoggerInterface $request = null,
        ?LoggerInterface $response = null
    ): void {
        $this->loggingEnabled = true;
        $this->commonLogger   = $common;
        $this->requestLogger  = $request  ?? $common;
        $this->responseLogger = $response ?? $common;
    }

    public function disableLogging(): void
    {
        $this->loggingEnabled = false;
        $this->commonLogger   = new NullLogger();
        $this->requestLogger  = new NullLogger();
        $this->responseLogger = new NullLogger();
    }

    protected function initLoggers(): void
    {
        if (!$this->loggingEnabled) {
            return;
        }

        if (
            !class_exists(\Monolog\Logger::class) ||
            !class_exists(\Monolog\Handler\RotatingFileHandler::class) ||
            !class_exists(\Monolog\Formatter\LineFormatter::class)
        ) {
            return;
        }

        $lineFormat = "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n";
        $dateFormat = "Y-m-d H:i:s";
        $formatter  = new \Monolog\Formatter\LineFormatter($lineFormat, $dateFormat);

        $this->logPath = rtrim($this->logPath, '/') . '/' . (new \ReflectionClass($this))->getShortName();

        if (!is_dir($this->logPath)) {
            mkdir($this->logPath, 0750, true);
        }

        $this->responseLogger = new \Monolog\Logger('Response');
        $this->requestLogger  = new \Monolog\Logger('Request');
        $this->commonLogger   = new \Monolog\Logger('Tembo');

        $responseHandler = new \Monolog\Handler\RotatingFileHandler($this->logPath . '/response.log', 14);
        $requestHandler  = new \Monolog\Handler\RotatingFileHandler($this->logPath . '/request.log', 14);
        $commonHandler   = new \Monolog\Handler\RotatingFileHandler($this->logPath . '/common.log', 14);

        $responseHandler->setFormatter($formatter);
        $requestHandler->setFormatter($formatter);
        $commonHandler->setFormatter($formatter);

        $this->responseLogger->pushHandler($responseHandler);
        $this->requestLogger->pushHandler($requestHandler);
        $this->commonLogger->pushHandler($commonHandler);
    }

    /**
     * logout
     */
    public function logout(array $params = []): array
    {
        if (!$this->isLoggedIn) {
            return [
                'code' => 2002,
                'msg' => 'Command use error'
            ];
        }

        $return = [];

        try {
            $clTRID = htmlspecialchars(
                ($this->prefix ?? 'tembo') . '-logout-' . str_replace('.', '', round(microtime(true), 3))
            );

            $xml = new \XMLWriter();
            $xml->openMemory();
            $xml->startDocument('1.0', 'UTF-8');

            $xml->startElement('epp');
            $xml->writeAttribute('xmlns', 'urn:ietf:params:xml:ns:epp-1.0');
            $xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
            $xml->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd');

            $xml->startElement('command');
            $xml->writeElement('logout', null);
            $xml->writeElement('clTRID', $clTRID);
            $xml->endElement(); // command

            $xml->endElement(); // epp

            $xmlString = $xml->outputMemory();

            $r = $this->writeRequest($xmlString);
            $code = (int) $r->response->result->attributes()->code;

            if ($code === 1500) {
                $this->isLoggedIn = false;
            }

            $return = [
                'code' => $code,
                'msg' => $r->response->result->msg
            ];
        } catch (\Exception $e) {
            $return = [
                ...$this->errorFields($e)
            ];
        }

        return $return;
    }

    /**
     * hello
     */
    public function hello()
    {
        if (!$this->isLoggedIn) {
            return [
                'code' => 2002,
                'msg' => 'Command use error'
            ];
        }

        try {
            $xml = new \XMLWriter();
            $xml->openMemory();
            $xml->startDocument('1.0', 'UTF-8');

            $xml->startElement('epp');
            $xml->writeAttribute('xmlns', 'urn:ietf:params:xml:ns:epp-1.0');
            $xml->writeElement('hello', null);
            $xml->endElement(); // epp

            $xmlString = $xml->outputMemory();

            $r = $this->writeRequest($xmlString);

            return $r->asXML();
        } catch (\Exception $e) {
            return [
                ...$this->errorFields($e)
            ];
        }
    }

    /**
     * hostCheck
     */
    public function hostCheck($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['hostname']);
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-host-check-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <check>
      <host:check
        xmlns:host="urn:ietf:params:xml:ns:host-1.0"
        xsi:schemaLocation="urn:ietf:params:xml:ns:host-1.0 host-1.0.xsd">
        <host:name>{{ name }}</host:name>
      </host:check>
    </check>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:host-1.0')->chkData;

            $i = 0;
            foreach ($r->cd as $cd) {
                $i++;
                $hosts[$i]['name'] = (string)$cd->name;
                $hosts[$i]['reason'] = (string)$cd->reason;
                $hosts[$i]['avail'] = (int)$cd->name->attributes()->avail;
            }

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'hosts' => $hosts
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * hostInfo
     */
    public function hostInfo($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['hostname']);
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-host-info-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
   <info>
     <host:info
      xmlns:host="urn:ietf:params:xml:ns:host-1.0">
       <host:name>{{ name }}</host:name>
     </host:info>
   </info>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:host-1.0')->infData[0];
            $name = (string)$r->name;
            $addr = array();
            foreach ($r->addr as $ns) {
                $addr[] = (string)$ns;
            }
            $status = array();
            $i = 0;
            foreach ($r->status as $e) {
                $i++;
                $status[$i] = (string)$e->attributes()->s;
            }
            $clID = (string)$r->clID;
            $crID = (string)$r->crID;
            $crDate = (string)$r->crDate;
            $upID = (string)$r->upID;
            $upDate = (string)$r->upDate;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'status' => $status,
                'addr' => $addr,
                'clID' => $clID,
                'crID' => $crID,
                'crDate' => $crDate,
                'upID' => $upID,
                'upDate' => $upDate
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * hostCreate
     */
    public function hostCreate($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['hostname']);
            $from[] = '/{{ ip }}/';
            $to[] = htmlspecialchars($params['ipaddress'] ?? '');
            $from[] = '/{{ v }}/';
            $to[] = (preg_match('/:/', $params['ipaddress'] ?? '') ? 'v6' : 'v4');
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-host-create-' . $clTRID);
            $from[] = "/<\w+:\w+(?:\s+[^>]*)?>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <create>
      <host:create
       xmlns:host="urn:ietf:params:xml:ns:host-1.0">
        <host:name>{{ name }}</host:name>
        <host:addr ip="{{ v }}">{{ ip }}</host:addr>
      </host:create>
    </create>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:host-1.0')->creData;
            $name = (string)$r->name;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * hostUpdate
     */
    public function hostUpdate($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            if (empty($params['hostname'])) {
                return array(
                    'code' => 2003,
                    'msg' => 'Required parameter missing: hostname'
                );
            }

            if (empty($params['currentipaddress']) && empty($params['newipaddress'])) {
                return array(
                    'code' => 2003,
                    'msg' => 'Required parameter missing: currentipaddress or newipaddress'
                );
            }

            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['hostname']);

            $from[] = '/{{ addBlock }}/';
            if (!empty($params['newipaddress'])) {
                $to[] = '<host:add>
                      <host:addr ip="' . (preg_match('/:/', $params['newipaddress']) ? 'v6' : 'v4') . '">' . htmlspecialchars($params['newipaddress']) . '</host:addr>
                    </host:add>';
            } else {
                $to[] = '';
            }

            $from[] = '/{{ remBlock }}/';
            if (!empty($params['currentipaddress'])) {
                $to[] = '<host:rem>
                      <host:addr ip="' . (preg_match('/:/', $params['currentipaddress']) ? 'v6' : 'v4') . '">' . htmlspecialchars($params['currentipaddress']) . '</host:addr>
                    </host:rem>';
            } else {
                $to[] = '';
            }

            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-host-update-' . $clTRID);

            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <update>
                  <host:update
                   xmlns:host="urn:ietf:params:xml:ns:host-1.0">
                    <host:name>{{ name }}</host:name>
                    {{ addBlock }}
                    {{ remBlock }}
                  </host:update>
                </update>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * hostUpdateStatus
     */
    public function hostUpdateStatus($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();

            $from[] = '/{{ name }}/';
            $to[]   = htmlspecialchars($params['hostname']);

            if ($params['command'] === 'add') {
                $from[] = '/{{ add }}/';
                $to[]   = "<host:add><host:status s=\"" . htmlspecialchars($params['status']) . "\"/></host:add>\n";
                $from[] = '/{{ rem }}/';
                $to[]   = "";
            } else if ($params['command'] === 'rem') {
                $from[] = '/{{ add }}/';
                $to[]   = "";
                $from[] = '/{{ rem }}/';
                $to[]   = "<host:rem><host:status s=\"" . htmlspecialchars($params['status']) . "\"/></host:rem>\n";
            }

            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[]   = htmlspecialchars($this->prefix . '-host-updateStatus-' . $clTRID);

            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[]   = '';

            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
    <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
          xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
          xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
     <command>
       <update>
         <host:update
               xmlns:host="urn:ietf:params:xml:ns:host-1.0">
           <host:name>{{ name }}</host:name>
           {{ add }}
           {{ rem }}
         </host:update>
       </update>
       <clTRID>{{ clTRID }}</clTRID>
     </command>
    </epp>');

            $r    = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg  = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg'  => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * hostDelete
     */
    public function hostDelete($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['hostname']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-host-delete-' . $clTRID);
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
    <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
      <command>
        <delete>
          <host:delete
           xmlns:host="urn:ietf:params:xml:ns:host-1.0">
            <host:name>{{ name }}</host:name>
          </host:delete>
        </delete>
        <clTRID>{{ clTRID }}</clTRID>
      </command>
    </epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactCheck
     */
    public function contactCheck($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $text = '';
            foreach ($params['contact'] as $id) {
                $text .= '<contact:id>' . htmlspecialchars($id) . '</contact:id>' . "\n";
            }
            $from[] = '/{{ ids }}/';
            $to[] = $text;
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-check-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <check>
      <contact:check
        xmlns:contact="urn:ietf:params:xml:ns:contact-1.0"
        xsi:schemaLocation="urn:ietf:params:xml:ns:contact-1.0 contact-1.0.xsd">
        {{ ids }}
      </contact:check>
    </check>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:contact-1.0')->chkData;

            $i = 0;
            foreach ($r->cd as $cd) {
                $i++;
                $contacts[$i]['id'] = (string)$cd->id;
                $availStr = (string)$cd->id->attributes()->avail;
                $contacts[$i]['avail'] = ($availStr === 'true' || $availStr === '1') ? true : false;
                $contacts[$i]['reason'] = (string)$cd->reason;
            }

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'contacts' => $contacts
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactInfo
     */
    public function contactInfo($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ id }}/';
            $to[] = htmlspecialchars($params['contact']);
            $from[] = '/{{ authInfo }}/';
            $authInfo = (isset($params['authInfoPw']) ? "<contact:authInfo>\n<contact:pw><![CDATA[{$params['authInfoPw']}]]></contact:pw>\n</contact:authInfo>" : '');
            $to[] = $authInfo;
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-info-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <info>
      <contact:info
       xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
        <contact:id>{{ id }}</contact:id>
        {{ authInfo }}
      </contact:info>
    </info>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:contact-1.0')->infData[0];

            foreach ($r->postalInfo as $e) {
                $name = (string)$e->name;
                $org = (string)$e->org;
                $street1 = $street2 = $street3 = '';
                for ($i = 0; $i <= 2; $i++) {
                    ${'street' . ($i + 1)} = (string)$e->addr->street[$i];
                }
                $city = (string)$e->addr->city;
                $state = (string)$e->addr->sp;
                $postal = (string)$e->addr->pc;
                $country = (string)$e->addr->cc;
            }
            $id = (string)$r->id;
            $status = array();
            $i = 0;
            foreach ($r->status as $e) {
                $i++;
                $status[$i] = (string)$e->attributes()->s;
            }
            $roid = (string)$r->roid;
            $voice = (string)$r->voice;
            $fax = (string)$r->fax;
            $email = (string)$r->email;
            $clID = (string)$r->clID;
            $crID = (string)$r->crID;
            $crDate = (string)$r->crDate;
            $upID = (string)$r->upID;
            $upDate = (string)$r->upDate;
            $authInfo = (string)$r->authInfo->pw;

            $return = array(
                'id' => $id,
                'roid' => $roid,
                'code' => $code,
                'status' => $status,
                'msg' => $msg,
                'name' => $name,
                'org' => $org,
                'street1' => $street1,
                'street2' => $street2,
                'street3' => $street3,
                'city' => $city,
                'state' => $state,
                'postal' => $postal,
                'country' => $country,
                'voice' => $voice,
                'fax' => $fax,
                'email' => $email,
                'clID' => $clID,
                'crID' => $crID,
                'crDate' => $crDate,
                'upID' => $upID,
                'upDate' => $upDate,
                'authInfo' => $authInfo
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactCreate
     */
    public function contactCreate($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ type }}/';
            $to[] = htmlspecialchars($params['type']);
            $from[] = '/{{ id }}/';
            $to[] = htmlspecialchars($params['id']);
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['firstname'] . ' ' . $params['lastname']);
            $from[] = '/{{ org }}/';
            $to[] = htmlspecialchars($params['companyname']);
            $from[] = '/{{ street1 }}/';
            $to[] = htmlspecialchars($params['address1']);
            $from[] = '/{{ street2 }}/';
            $to[] = htmlspecialchars($params['address2']);
            $from[] = '/{{ street3 }}/';
            $street3 = (isset($params['address3']) ? $params['address3'] : '');
            $to[] = htmlspecialchars($street3);
            $from[] = '/{{ city }}/';
            $to[] = htmlspecialchars($params['city']);
            $from[] = '/{{ state }}/';
            $to[] = htmlspecialchars($params['state']);
            $from[] = '/{{ postcode }}/';
            $to[] = htmlspecialchars($params['postcode']);
            $from[] = '/{{ country }}/';
            $to[] = htmlspecialchars($params['country']);
            $from[] = '/{{ phonenumber }}/';
            $to[] = htmlspecialchars($params['fullphonenumber']);
            $from[] = '/{{ email }}/';
            $to[] = htmlspecialchars($params['email']);
            $from[] = '/{{ authInfo }}/';
            $to[] = htmlspecialchars($params['authInfoPw']);
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-create-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <create>
      <contact:create
       xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
        <contact:id>{{ id }}</contact:id>
        <contact:postalInfo type="{{ type }}">
          <contact:name>{{ name }}</contact:name>
          <contact:org>{{ org }}</contact:org>
          <contact:addr>
            <contact:street>{{ street1 }}</contact:street>
            <contact:street>{{ street2 }}</contact:street>
            <contact:street>{{ street3 }}</contact:street>
            <contact:city>{{ city }}</contact:city>
            <contact:sp>{{ state }}</contact:sp>
            <contact:pc>{{ postcode }}</contact:pc>
            <contact:cc>{{ country }}</contact:cc>
          </contact:addr>
        </contact:postalInfo>
        <contact:voice>{{ phonenumber }}</contact:voice>
        <contact:fax></contact:fax>
        <contact:email>{{ email }}</contact:email>
        <contact:authInfo>
          <contact:pw>{{ authInfo }}</contact:pw>
        </contact:authInfo>
      </contact:create>
    </create>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:contact-1.0')->creData;
            $id = (string)$r->id;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'id' => $id
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactUpdate
     */
    public function contactUpdate($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ type }}/';
            $to[] = htmlspecialchars($params['type']);
            $from[] = '/{{ id }}/';
            $to[] = htmlspecialchars($params['id']);
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['firstname'] . ' ' . $params['lastname']);
            $from[] = '/{{ org }}/';
            $to[] = htmlspecialchars($params['companyname']);
            $from[] = '/{{ street1 }}/';
            $to[] = htmlspecialchars($params['address1']);
            $from[] = '/{{ street2 }}/';
            $to[] = htmlspecialchars($params['address2']);
            $from[] = '/{{ street3 }}/';
            $street3 = (isset($params['address3']) ? $params['address3'] : '');
            $to[] = htmlspecialchars($street3);
            $from[] = '/{{ city }}/';
            $to[] = htmlspecialchars($params['city']);
            $from[] = '/{{ state }}/';
            $to[] = htmlspecialchars($params['state']);
            $from[] = '/{{ postcode }}/';
            $to[] = htmlspecialchars($params['postcode']);
            $from[] = '/{{ country }}/';
            $to[] = htmlspecialchars($params['country']);
            $from[] = '/{{ voice }}/';
            $to[] = htmlspecialchars($params['fullphonenumber']);
            $from[] = '/{{ email }}/';
            $to[] = htmlspecialchars($params['email']);
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-update-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <update>
      <contact:update xmlns:contact="urn:ietf:params:xml:ns:contact-1.0" xsi:schemaLocation="urn:ietf:params:xml:ns:contact-1.0 contact-1.0.xsd">
        <contact:id>{{ id }}</contact:id>
        <contact:chg>
          <contact:postalInfo type="{{ type }}">
            <contact:name>{{ name }}</contact:name>
            <contact:org>{{ org }}</contact:org>
            <contact:addr>
              <contact:street>{{ street1 }}</contact:street>
              <contact:street>{{ street2 }}</contact:street>
              <contact:street>{{ street3 }}</contact:street>
              <contact:city>{{ city }}</contact:city>
              <contact:sp>{{ state }}</contact:sp>
              <contact:pc>{{ postcode }}</contact:pc>
              <contact:cc>{{ country }}</contact:cc>
            </contact:addr>
          </contact:postalInfo>
          <contact:voice>{{ voice }}</contact:voice>
          <contact:fax></contact:fax>
          <contact:email>{{ email }}</contact:email>
        </contact:chg>
      </contact:update>
    </update>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactUpdateAuthinfo
     */
    public function contactUpdateAuthinfo($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ id }}/';
            $to[]   = htmlspecialchars($params['contactid']);
            $from[] = '/{{ authInfo }}/';
            $to[] = htmlspecialchars($params['authInfo']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-updateAuthinfo-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
 <command>
   <update>
     <contact:update
       xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
       <contact:id>{{ id }}</contact:id>
       <contact:chg>
         <contact:authInfo>
           <contact:pw>{{ authInfo }}</contact:pw>
         </contact:authInfo>
       </contact:chg>
     </contact:update>
   </update>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactUpdateStatus
     */
    public function contactUpdateStatus($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();

            $from[] = '/{{ id }}/';
            $to[]   = htmlspecialchars($params['contactid']);

            if ($params['command'] === 'add') {
                $from[] = '/{{ add }}/';
                $to[]   = "<contact:add><contact:status s=\"" . htmlspecialchars($params['status']) . "\"/></contact:add>\n";
                $from[] = '/{{ rem }}/';
                $to[]   = "";
            } else if ($params['command'] === 'rem') {
                $from[] = '/{{ add }}/';
                $to[]   = "";
                $from[] = '/{{ rem }}/';
                $to[]   = "<contact:rem><contact:status s=\"" . htmlspecialchars($params['status']) . "\"/></contact:rem>\n";
            }

            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[]   = htmlspecialchars($this->prefix . '-contact-updateStatus-' . $clTRID);

            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[]   = '';

            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
    <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
          xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
          xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
     <command>
       <update>
         <contact:update
               xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
           <contact:id>{{ id }}</contact:id>
           {{ add }}
           {{ rem }}
         </contact:update>
       </update>
       <clTRID>{{ clTRID }}</clTRID>
     </command>
    </epp>');

            $r    = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg  = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg'  => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactDelete
     */
    public function contactDelete($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ id }}/';
            $to[] = htmlspecialchars($params['contact']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-delete-' . $clTRID);
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0
    epp-1.0.xsd">
 <command>
   <delete>
     <contact:delete
      xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
       <contact:id>{{ id }}</contact:id>
     </contact:delete>
   </delete>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * contactTransfer
     */
    public function contactTransfer($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ id }}/';
            $to[] = htmlspecialchars($params['contactid']);
            switch (htmlspecialchars($params['op'])) {
                case 'request':
                    $from[] = '/{{ authInfoPw }}/';
                    $to[] = htmlspecialchars($params['authInfoPw']);
                    $xmltype = 'req';
                    break;
                case 'query':
                    $from[] = '/{{ type }}/';
                    $to[] = 'query';
                    $xmltype = 'oth';
                    break;
                case 'cancel':
                    $from[] = '/{{ type }}/';
                    $to[] = 'cancel';
                    $xmltype = 'oth';
                    break;
                case 'reject':
                    $from[] = '/{{ type }}/';
                    $to[] = 'reject';
                    $xmltype = 'oth';
                    break;
                case 'approve':
                    $xmltype = 'apr';
                    break;
                default:
                    throw new EppException('Invalid value for transfer:op specified.');
                    break;
            }
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-contact-transfer-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            if ($xmltype === 'req') {
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <transfer op="request">
                  <contact:transfer
                   xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
                    <contact:id>{{ id }}</contact:id>
                    <contact:authInfo>
                      <contact:pw>{{ authInfoPw }}</contact:pw>
                    </contact:authInfo>
                  </contact:transfer>
                </transfer>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            } else if ($xmltype === 'apr') {
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <transfer op="approve">
                  <contact:transfer
                   xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
                    <contact:id>{{ id }}</contact:id>
                  </contact:transfer>
                </transfer>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            } else if ($xmltype === 'oth') {
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <transfer op="{{ type }}">
                  <contact:transfer
                   xmlns:contact="urn:ietf:params:xml:ns:contact-1.0">
                    <contact:id>{{ id }}</contact:id>
                  </contact:transfer>
                </transfer>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            }
            
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:contact-1.0')->trnData;
            $id = (string)($r->id ?? 'N/A');
            $trStatus = (string)($r->trStatus ?? 'N/A');
            $reID = (string)($r->reID ?? 'N/A');
            $reDate = (string)($r->reDate ?? 'N/A');
            $acID = (string)($r->acID ?? 'N/A');
            $acDate = (string)($r->acDate ?? 'N/A');
            $exDate = (string)($r->exDate ?? 'N/A');

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'id' => $id,
                'trStatus' => $trStatus,
                'reID' => $reID,
                'reDate' => $reDate,
                'acID' => $acID,
                'acDate' => $acDate,
                'exDate' => $exDate
            );

        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainCheck
     */
    public function domainCheck($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $text = '';
            foreach ($params['domains'] as $name) {
                $text .= '<domain:name>' . htmlspecialchars($name) . '</domain:name>' . "\n";
            }
            $from[] = '/{{ names }}/';
            $to[] = $text;
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-check-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <check>
      <domain:check
        xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
        xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
        {{ names }}
      </domain:check>
    </check>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->chkData;

            $i = 0;
            foreach ($r->cd as $cd) {
                $domains[$i]['name'] = (string)$cd->name;
                $availStr = (string)$cd->name->attributes()->avail;
                $domains[$i]['avail'] = ($availStr === 'true' || $availStr === '1') ? true : false;
                $domains[$i]['reason'] = (string)$cd->reason;
                $i++;
            }

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'domains' => $domains
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainCheckClaims
     */
    public function domainCheckClaims($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-checkClaims-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <check>
      <domain:check
        xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
        xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
        <domain:name>{{ name }}</domain:name>
      </domain:check>
    </check>
    <extension>
      <launch:check xmlns:launch="urn:ietf:params:xml:ns:launch-1.0" 
       type="claims">
          <launch:phase>claims</launch:phase>
      </launch:check>
    </extension>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $phase = $r->response->extension->children('urn:ietf:params:xml:ns:launch-1.0')->chkData->phase;
            $status = $r->response->extension->children('urn:ietf:params:xml:ns:launch-1.0')->chkData->cd->name->attributes()->exists;
            $name = $r->response->extension->children('urn:ietf:params:xml:ns:launch-1.0')->chkData->cd->name;
            $claimKey = $r->response->extension->children('urn:ietf:params:xml:ns:launch-1.0')->chkData->cd->claimKey;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'domain' => $name,
                'status' => $status,
                'phase' => $phase,
                'claimKey' => $claimKey
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainCheckFee
     */
    public function domainCheckFee($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ currency }}/';
            $to[] = htmlspecialchars($params['currency']);
            $from[] = '/{{ command }}/';
            $to[] = htmlspecialchars($params['command']);
            $from[] = '/{{ years }}/';
            $to[] = htmlspecialchars($params['years']);

            $feeNs = self::feeNamespace($params['feeVersion'] ?? '0.9');

            if ($feeNs === 'urn:ietf:params:xml:ns:epp:fee-1.0') {
                // RFC 8748 / fee-1.0
                $feeExtXml = '
                  <fee:check xmlns:fee="urn:ietf:params:xml:ns:epp:fee-1.0">
                    <fee:currency>'. htmlspecialchars($params['currency']) .'</fee:currency>
                    <fee:command name="'. htmlspecialchars($params['command']) .'">
                      <fee:period unit="y">'. htmlspecialchars($params['years']) .'</fee:period>
                    </fee:command>
                  </fee:check>';
            } else {
                // fee-0.9
                $feeExtXml = '
                  <fee:check xmlns:fee="urn:ietf:params:xml:ns:fee-0.9">
                    <fee:object objURI="urn:ietf:params:xml:ns:domain-1.0">
                      <fee:objID element="name">'. htmlspecialchars($params['domainname']) .'</fee:objID>
                      <fee:currency>'. htmlspecialchars($params['currency']) .'</fee:currency>
                      <fee:command>'. htmlspecialchars($params['command']) .'</fee:command>
                      <fee:period unit="y">'. htmlspecialchars($params['years']) .'</fee:period>
                    </fee:object>
                  </fee:check>';
            }

            $from[] = '/{{ feeExt }}/';
            $to[]   = $feeExtXml;
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-checkFee-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <check>
      <domain:check
        xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
        xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
        <domain:name>{{ name }}</domain:name>
      </domain:check>
    </check>
    <extension>
      {{ feeExt }}
    </extension>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $f = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->chkData;
            $i = 0;
            foreach ($f->cd as $cd) {
                $domains[$i]['name'] = (string)$cd->name;
                $availStr = (string)$cd->name->attributes()->avail;
                $domains[$i]['avail'] = ($availStr === 'true' || $availStr === '1') ? true : false;
                $domains[$i]['reason'] = (string)$cd->reason;
                $i++;
            }

            $feeAmounts = [];
            $currency  = null;
            $feeClass  = null;

            if ($feeNs === 'urn:ietf:params:xml:ns:epp:fee-1.0') {
                $feeExt = $r->response->extension->children('urn:ietf:params:xml:ns:epp:fee-1.0');
                $currency = (string)($feeExt->chkData->currency ?? '');

                foreach ($feeExt->chkData->cd as $cd) {
                    if ((string)$cd->objID !== $params['domainname']) continue;

                    $feeClass = (string)($cd->class ?? '');

                    foreach ($cd->command as $cmd) {
                        $attr = $cmd->attributes();
                        if (!isset($attr['name']) || (string)$attr['name'] !== $params['command']) continue;

                        $feeAmounts = array_map('strval', iterator_to_array($cmd->fee, false));
                        break 2;
                    }
                }
            } else {
                $feeExt = $r->response->extension->children('urn:ietf:params:xml:ns:fee-0.9');

                foreach ($feeExt->chkData->cd as $cd) {
                    if ((string)$cd->objID !== $params['domainname']) continue;

                    $feeAmounts = array_map('strval', iterator_to_array($cd->fee, false));
                    $currency  = (string)($cd->currency ?? '');
                    $feeClass  = (string)($cd->class ?? '');
                    break;
                }
            }

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'domains' => $domains,
                'feeAmount' => $feeAmounts[0] ?? null,
                'feeAmounts' => $feeAmounts,
                'currency' => $currency,
                'feeClass' => $feeClass
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainInfo
     */
    public function domainInfo($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ domainname }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ authInfo }}/';
            $authInfo = (isset($params['authInfoPw']) ? "<domain:authInfo>\n<domain:pw><![CDATA[{$params['authInfoPw']}]]></domain:pw>\n</domain:authInfo>" : '');
            $to[] = $authInfo;
            $from[] = '/{{ clTRID }}/';
            $microtime = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-info-' . $microtime);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <info>
      <domain:info
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
       xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
        <domain:name hosts="all">{{ domainname }}</domain:name>
        {{ authInfo }}
      </domain:info>
    </info>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $resp = $this->writeRequest($xml);
            $code = (int)$resp->response->result->attributes()->code;
            $msg  = (string)$resp->response->result->msg;

            $r = $resp->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->infData;
            $name = (string)$r->name;
            $roid = (string)$r->roid;
            $status = array();
            $i = 0;
            foreach ($r->status as $e) {
                $i++;
                $status[$i] = (string)$e->attributes()->s;
            }
            $registrant = (string)$r->registrant;
            $contact = array();
            $i = 0;
            foreach ($r->contact as $e) {
                $i++;
                $contact[$i]['type'] = (string)$e->attributes()->type;
                $contact[$i]['id'] = (string)$e;
            }
            $ns = array();
            $i = 0;
            foreach (($r->ns->hostObj ?? []) as $hostObj) {
                $i++;
                $ns[$i] = (string)$hostObj;
            }
            $host = array();
            $i = 0;
            foreach ($r->host as $hostname) {
                $i++;
                $host[$i] = (string)$hostname;
            }
            $clID = (string)$r->clID;
            $crID = (string)$r->crID;
            $crDate = (string)$r->crDate;
            $upID = (string)$r->upID;
            $upDate = (string)$r->upDate;
            $exDate = (string)$r->exDate;
            $trDate = (string)$r->trDate;
            $authInfo = (string)$r->authInfo->pw;
            
            $dsData = [];
            $keyData = [];

            $ext = $resp->response->extension ?? null;

            if ($ext) {
                $sec = $ext->children('urn:ietf:params:xml:ns:secDNS-1.1')->infData ?? null;

                if ($sec) {
                    foreach ($sec->dsData ?? [] as $ds) {
                        $dsData[] = [
                            'keyTag'     => (int)$ds->keyTag,
                            'alg'        => (int)$ds->alg,
                            'digestType' => (int)$ds->digestType,
                            'digest'     => (string)$ds->digest,
                        ];
                    }

                    foreach ($sec->keyData ?? [] as $kd) {
                        $keyData[] = [
                            'flags'     => (int)$kd->flags,
                            'protocol'  => (int)$kd->protocol,
                            'alg'       => (int)$kd->alg,
                            'pubKey'    => (string)$kd->pubKey,
                        ];
                    }
                }
            }

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'roid' => $roid,
                'status' => $status,
                'registrant' => $registrant,
                'contact' => $contact,
                'ns' => $ns,
                'host' => $host,
                'clID' => $clID,
                'crID' => $crID,
                'crDate' => $crDate,
                'upID' => $upID,
                'upDate' => $upDate,
                'exDate' => $exDate,
                'trDate' => $trDate,
                'authInfo' => $authInfo
            );
            
            if (!empty($dsData)) {
                $return['dsData'] = $dsData;
            }

            if (!empty($keyData)) {
                $return['keyData'] = $keyData;
            }
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * Read the desired host-object delegation once, using the same keys for
     * validation and serialization. Empty delegation requires an explicit opt-in.
     */
    protected function requestedHostNameservers(array $params): array
    {
        $nameservers = [];
        $hasNumberedKeys = false;
        foreach ($params as $key => $value) {
            if (!preg_match('/^ns\d+$/iD', (string)$key)) {
                continue;
            }
            $hasNumberedKeys = true;
            if ($value === null || $value === false || $value === '') {
                continue;
            }
            if (!is_string($value) || trim($value) === '') {
                throw new EppException('Nameservers must be nonempty strings.');
            }
            $nameservers[] = $value;
        }

        if (($params['removeAllNameservers'] ?? false) === true) {
            if ($nameservers !== [] || !empty($params['nss'])) {
                throw new EppException('removeAllNameservers cannot be combined with a nonempty nameserver list.');
            }
            return [];
        }
        // Some clients use the same flat host-object list as domainCreate.
        // Never reinterpret hostAttr records or fall back from blank nsN fields.
        if (!$hasNumberedKeys && isset($params['nss'])) {
            $hosts = $params['nss'];
            if (!is_array($hosts) || !array_is_list($hosts)) {
                throw new EppException('Expected a list of host-object names in nss.');
            }
            foreach ($hosts as $host) {
                if (!is_string($host) || trim($host) === '' || $host !== trim($host)) {
                    throw new EppException('Expected a list of nonempty host-object names in nss.');
                }
                $nameservers[] = $host;
            }
        }
        if ($nameservers === []) {
            throw new EppException('No nameservers given: pass ns1, ns2, ... or a flat nss list, or explicitly set removeAllNameservers to true.');
        }

        return array_values(array_unique($nameservers));
    }

    /**
     * domainUpdateNS
     */
    public function domainUpdateNS($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $nameservers = $this->requestedHostNameservers($params);
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-info-' . $clTRID);
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
    <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
      <command>
        <info>
          <domain:info
           xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
           xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
            <domain:name hosts="all">{{ name }}</domain:name>
          </domain:info>
        </info>
        <clTRID>{{ clTRID }}</clTRID>
      </command>
    </epp>');
            $r = $this->writeRequest($xml);
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->infData;
            if (!isset($r->name) || isset($r->ns->hostAttr)) {
                throw new EppException('Cannot determine the current host-object delegation.');
            }

            $add = $rem = array();
            $i = 0;

            if (isset($r->ns->hostObj)) {
                foreach ($r->ns->hostObj ?? [] as $ns) {
                    $i++;
                    $ns = (string)$ns;
                    if (!$ns) {
                        continue;
                    }

                    $rem["ns{$i}"] = $ns;
                }
            }

            foreach ($nameservers as $v) {
                if (($k0 = array_search($v, $rem, true)) !== false) {
                    unset($rem[$k0]);
                } else {
                    $add[] = $v;
                }
            }

            // Nothing to change: the domain already has these nameservers.
            $return = array('code' => 1000, 'msg' => 'Nameservers unchanged; nothing sent.');
            if (!empty($add) || !empty($rem)) {
                $from = $to = array();
                $text = '';
                foreach ($add as $k => $v) {
                    $text.= '<domain:hostObj>' . htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</domain:hostObj>' . "\n";
                }

                $from[] = '/{{ add }}/';
                $to[] = (empty($text) ? '' : "<domain:add><domain:ns>\n{$text}</domain:ns></domain:add>\n");
                $text = '';
                foreach ($rem as $k => $v) {
                    $text.= '<domain:hostObj>' . htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</domain:hostObj>' . "\n";
                }

                $from[] = '/{{ rem }}/';
                $to[] = (empty($text) ? '' : "<domain:rem><domain:ns>\n{$text}</domain:ns></domain:rem>\n");
                $from[] = '/{{ name }}/';
                $to[] = htmlspecialchars($params['domainname']);
                $from[] = '/{{ clTRID }}/';
                $clTRID = str_replace('.', '', round(microtime(1), 3));
                $to[] = htmlspecialchars($this->prefix . '-domain-updateNS-' . $clTRID);
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
    <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
      <command>
        <update>
          <domain:update
           xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
           xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
            <domain:name>{{ name }}</domain:name>
        {{ add }}
        {{ rem }}
          </domain:update>
        </update>
        <clTRID>{{ clTRID }}</clTRID>
      </command>
    </epp>');
                $r = $this->writeRequest($xml);
                $code = (int)$r->response->result->attributes()->code;
                $msg = (string)$r->response->result->msg;

                $return = array(
                    'code' => $code,
                    'msg' => $msg
                );
            }
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainUpdateContact
     */
    public function domainUpdateContact($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            if ($params['contacttype'] === 'registrant') {
            $from[] = '/{{ add }}/';
            $to[] = "";
            $from[] = '/{{ rem }}/';
            $to[] = "";
            $from[] = '/{{ chg }}/';
            $to[] = "<domain:chg><domain:registrant>".htmlspecialchars($params['new_contactid'])."</domain:registrant></domain:chg>\n";
            } else {
            $from[] = '/{{ add }}/';
            $to[] = "<domain:add><domain:contact type=\"".htmlspecialchars($params['contacttype'])."\">".htmlspecialchars($params['new_contactid'])."</domain:contact></domain:add>\n";
            $from[] = '/{{ rem }}/';
            $to[] = "<domain:rem><domain:contact type=\"".htmlspecialchars($params['contacttype'])."\">".htmlspecialchars($params['old_contactid'])."</domain:contact></domain:rem>\n";
            $from[] = '/{{ chg }}/';
            $to[] = "";    
            }
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-updateContact-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
 <command>
   <update>
     <domain:update
           xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
           xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
       <domain:name>{{ name }}</domain:name>
       {{ add }}
       {{ rem }}
       {{ chg }}
     </domain:update>
   </update>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainUpdateStatus
     */
    public function domainUpdateStatus($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            if ($params['command'] === 'add') {
            $from[] = '/{{ add }}/';
            $to[] = "<domain:add><domain:status s=\"".htmlspecialchars($params['status'])."\"/></domain:add>\n";
            $from[] = '/{{ rem }}/';
            $to[] = "";    
            } else if ($params['command'] === 'rem') {
            $from[] = '/{{ add }}/';
            $to[] = "";    
            $from[] = '/{{ rem }}/';
            $to[] = "<domain:rem><domain:status s=\"".htmlspecialchars($params['status'])."\"/></domain:rem>\n";
            }
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-updateStatus-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
 <command>
   <update>
     <domain:update
           xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
           xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
       <domain:name>{{ name }}</domain:name>
       {{ add }}
       {{ rem }}
     </domain:update>
   </update>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainUpdateAuthinfo
     */
    public function domainUpdateAuthinfo($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ authInfo }}/';
            $to[] = htmlspecialchars($params['authInfo']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-updateAuthinfo-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
 <command>
   <update>
     <domain:update
           xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
           xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
       <domain:name>{{ name }}</domain:name>
       <domain:chg>
         <domain:authInfo>
           <domain:pw>{{ authInfo }}</domain:pw>
         </domain:authInfo>
       </domain:chg>
     </domain:update>
   </update>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainUpdateDNSSEC
     */
    public function domainUpdateDNSSEC($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            if ($params['command'] == 'add') {
                $from[] = '/{{ add }}/';
                $to[] = "<secDNS:add>
                <secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_1'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_1'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_1'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_1'])."</secDNS:digest>
          </secDNS:dsData>
          </secDNS:add>";
                $from[] = '/{{ rem }}/';
                $to[] = "";
                $from[] = '/{{ addrem }}/';
                $to[] = "";
            } else if ($params['command'] == 'rem') {
                $from[] = '/{{ add }}/';
                $to[] = "";
                $from[] = '/{{ rem }}/';
                $to[] = "<secDNS:rem>
                <secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_1'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_1'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_1'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_1'])."</secDNS:digest>
          </secDNS:dsData>
          </secDNS:rem>";
                $from[] = '/{{ addrem }}/';
                $to[] = "";
            } else if ($params['command'] == 'addrem') {
                $from[] = '/{{ add }}/';
                $to[] = "";
                $from[] = '/{{ rem }}/';
                $to[] = "";
                $from[] = '/{{ addrem }}/';
                $to[] = "<secDNS:rem>
                <secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_1'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_1'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_1'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_1'])."</secDNS:digest>
          </secDNS:dsData>
          </secDNS:rem>
          <secDNS:add>
          <secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_2'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_2'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_2'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_2'])."</secDNS:digest>
          </secDNS:dsData>
          </secDNS:add>";
            }
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-updateDNSSEC-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
 <command>
   <update>
     <domain:update
           xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
           xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
       <domain:name>{{ name }}</domain:name>
     </domain:update>
   </update>
<extension>
      <secDNS:update
        xmlns:secDNS="urn:ietf:params:xml:ns:secDNS-1.1"
        xsi:schemaLocation="urn:ietf:params:xml:ns:secDNS-1.1 secDNS-1.1.xsd">
        {{ add }}
        {{ rem }}
        {{ addrem }}
      </secDNS:update>
    </extension>
   <clTRID>{{ clTRID }}</clTRID>
 </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainTransfer
     */
    public function domainTransfer($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            switch (htmlspecialchars($params['op'])) {
                case 'request':
                    $from[] = '/{{ years }}/';
                    $to[] = (int)($params['years']);
                    $from[] = '/{{ authInfoPw }}/';
                    $to[] = htmlspecialchars($params['authInfoPw']);
                    $xmltype = 'req';
                    break;
                case 'query':
                    $from[] = '/{{ type }}/';
                    $to[] = 'query';
                    $xmltype = 'oth';
                    break;
                case 'cancel':
                    $from[] = '/{{ type }}/';
                    $to[] = 'cancel';
                    $xmltype = 'oth';
                    break;
                case 'reject':
                    $from[] = '/{{ type }}/';
                    $to[] = 'reject';
                    $xmltype = 'oth';
                    break;
                case 'approve':
                    $xmltype = 'apr';
                    break;
                default:
                    throw new EppException('Invalid value for transfer:op specified.');
                    break;
            }
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-transfer-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            if ($xmltype === 'req') {
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <transfer op="request">
                  <domain:transfer
                   xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
                    <domain:name>{{ name }}</domain:name>
                    <domain:period unit="y">{{ years }}</domain:period>
                    <domain:authInfo>
                      <domain:pw>{{ authInfoPw }}</domain:pw>
                    </domain:authInfo>
                  </domain:transfer>
                </transfer>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            } else if ($xmltype === 'apr') {
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <transfer op="approve">
                  <domain:transfer
                   xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
                    <domain:name>{{ name }}</domain:name>
                  </domain:transfer>
                </transfer>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            } else if ($xmltype === 'oth') {
                $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
            <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
              xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
              xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
              <command>
                <transfer op="{{ type }}">
                  <domain:transfer
                   xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
                    <domain:name>{{ name }}</domain:name>
                  </domain:transfer>
                </transfer>
                <clTRID>{{ clTRID }}</clTRID>
              </command>
            </epp>');
            }
            
            $xml = $this->acknowledgeFee($xml, $params, 'transfer');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->trnData;
            $name = (string)($r->name ?? 'N/A');
            $trStatus = (string)($r->trStatus ?? 'N/A');
            $reID = (string)($r->reID ?? 'N/A');
            $reDate = (string)($r->reDate ?? 'N/A');
            $acID = (string)($r->acID ?? 'N/A');
            $acDate = (string)($r->acDate ?? 'N/A');
            $exDate = (string)($r->exDate ?? 'N/A');

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'trStatus' => $trStatus,
                'reID' => $reID,
                'reDate' => $reDate,
                'acID' => $acID,
                'acDate' => $acDate,
                'exDate' => $exDate
            );

        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainCreate
     */
    public function domainCreate($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ period }}/';
            $to[] = (int)($params['period']);

            $text = '';
            if (!empty($params['nss']) && is_array($params['nss'])) {
                foreach ($params['nss'] as $hostObj) {
                    if (!is_array($hostObj)) {
                        $text .= '<domain:hostObj>' . $hostObj . '</domain:hostObj>' . "\n";
                        continue;
                    }

                    $text .= "<domain:hostAttr>\n";
                    if (!empty($hostObj['hostName'])) {
                        $text .= '  <domain:hostName>' . htmlspecialchars($hostObj['hostName']) . "</domain:hostName>\n";
                    }
                    if (!empty($hostObj['ipv4'])) {
                        $text .= '  <domain:hostAddr ip="v4">' . htmlspecialchars($hostObj['ipv4']) . "</domain:hostAddr>\n";
                    }
                    if (!empty($hostObj['ipv6'])) {
                        $text .= '  <domain:hostAddr ip="v6">' . htmlspecialchars($hostObj['ipv6']) . "</domain:hostAddr>\n";
                    }
                    $text .= "</domain:hostAttr>\n";
                }
            }
            $from[] = '/{{ hostObjs }}/';
            $to[]   = $text;

            $from[] = '/{{ registrant }}/';
            $to[]   = isset($params['registrant']) ? htmlspecialchars($params['registrant']): '';
            $text = '';
            if (!empty($params['contacts']) && is_array($params['contacts'])) {
                foreach ($params['contacts'] as $contactType => $contactID) {
                    $text .= '<domain:contact type="' . $contactType . '">' . $contactID . '</domain:contact>' . "\n";
                }
            }
            $from[] = '/{{ contacts }}/';
            $to[] = $text;

            $from[] = '/{{ authInfoPw }}/';
            $to[] = htmlspecialchars($params['authInfoPw']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-create-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <create>
      <domain:create
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
        <domain:name>{{ name }}</domain:name>
        <domain:period unit="y">{{ period }}</domain:period>
        <domain:ns>
          {{ hostObjs }}
        </domain:ns>
        <domain:registrant>{{ registrant }}</domain:registrant>
        {{ contacts }}
        <domain:authInfo>
          <domain:pw>{{ authInfoPw }}</domain:pw>
        </domain:authInfo>
      </domain:create>
    </create>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $xml = $this->acknowledgeFee($xml, $params, 'create');
            $r = $this->writeRequest($this->insertExtensions($xml, $params['extensions'] ?? []));
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->creData;
            $name = (string)$r->name;
            $crDate = (string)$r->crDate;
            $exDate = (string)$r->exDate;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'crDate' => $crDate,
                'exDate' => $exDate
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainCreateDNSSEC
     */
    public function domainCreateDNSSEC($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ period }}/';
            $to[] = (int)($params['period']);

            $text = '';
            if (!empty($params['nss']) && is_array($params['nss'])) {
                foreach ($params['nss'] as $hostObj) {
                    if (!is_array($hostObj)) {
                        $text .= '<domain:hostObj>' . $hostObj . '</domain:hostObj>' . "\n";
                        continue;
                    }

                    $text .= "<domain:hostAttr>\n";
                    if (!empty($hostObj['hostName'])) {
                        $text .= '  <domain:hostName>' . htmlspecialchars($hostObj['hostName']) . "</domain:hostName>\n";
                    }
                    if (!empty($hostObj['ipv4'])) {
                        $text .= '  <domain:hostAddr ip="v4">' . htmlspecialchars($hostObj['ipv4']) . "</domain:hostAddr>\n";
                    }
                    if (!empty($hostObj['ipv6'])) {
                        $text .= '  <domain:hostAddr ip="v6">' . htmlspecialchars($hostObj['ipv6']) . "</domain:hostAddr>\n";
                    }
                    $text .= "</domain:hostAttr>\n";
                }
            }
            $from[] = '/{{ hostObjs }}/';
            $to[]   = $text;

            $from[] = '/{{ registrant }}/';
            $to[]   = isset($params['registrant']) ? htmlspecialchars($params['registrant']): '';
            $text = '';
            if (!empty($params['contacts']) && is_array($params['contacts'])) {
                foreach ($params['contacts'] as $contactType => $contactID) {
                    $text .= '<domain:contact type="' . $contactType . '">' . $contactID . '</domain:contact>' . "\n";
                }
            }
            $from[] = '/{{ contacts }}/';
            $to[] = $text;

            $from[] = '/{{ authInfoPw }}/';
            $to[] = htmlspecialchars($params['authInfoPw']);
            if ($params['dnssec_records'] == 1) {
                $from[] = '/{{ dnssec_data }}/';
                $to[] = "<secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_1'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_1'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_1'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_1'])."</secDNS:digest>
          </secDNS:dsData>";
            } else if ($params['dnssec_records'] == 2) {
                $from[] = '/{{ dnssec_data }}/';
                $to[] = "<secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_1'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_1'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_1'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_1'])."</secDNS:digest>
          </secDNS:dsData>
          <secDNS:dsData>
            <secDNS:keyTag>".htmlspecialchars($params['keyTag_2'])."</secDNS:keyTag>
            <secDNS:alg>".htmlspecialchars($params['alg_2'])."</secDNS:alg>
            <secDNS:digestType>".htmlspecialchars($params['digestType_2'])."</secDNS:digestType>
            <secDNS:digest>".htmlspecialchars($params['digest_2'])."</secDNS:digest>
          </secDNS:dsData>";
            }
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-createDNSSEC-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <create>
      <domain:create
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
        <domain:name>{{ name }}</domain:name>
        <domain:period unit="y">{{ period }}</domain:period>
        <domain:ns>
          {{ hostObjs }}
        </domain:ns>
        <domain:registrant>{{ registrant }}</domain:registrant>
        {{ contacts }}
        <domain:authInfo>
          <domain:pw>{{ authInfoPw }}</domain:pw>
        </domain:authInfo>
      </domain:create>
    </create>
    <extension>
      <secDNS:create xmlns:secDNS="urn:ietf:params:xml:ns:secDNS-1.1">
        {{ dnssec_data }}
      </secDNS:create>
    </extension>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $xml = $this->acknowledgeFee($xml, $params, 'create');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->creData;
            $name = (string)$r->name;
            $crDate = (string)$r->crDate;
            $exDate = (string)$r->exDate;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'crDate' => $crDate,
                'exDate' => $exDate
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainCreateClaims
     */
    public function domainCreateClaims($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ period }}/';
            $to[] = (int)($params['period']);

            $text = '';
            if (!empty($params['nss']) && is_array($params['nss'])) {
                foreach ($params['nss'] as $hostObj) {
                    if (!is_array($hostObj)) {
                        $text .= '<domain:hostObj>' . $hostObj . '</domain:hostObj>' . "\n";
                        continue;
                    }

                    $text .= "<domain:hostAttr>\n";
                    if (!empty($hostObj['hostName'])) {
                        $text .= '  <domain:hostName>' . htmlspecialchars($hostObj['hostName']) . "</domain:hostName>\n";
                    }
                    if (!empty($hostObj['ipv4'])) {
                        $text .= '  <domain:hostAddr ip="v4">' . htmlspecialchars($hostObj['ipv4']) . "</domain:hostAddr>\n";
                    }
                    if (!empty($hostObj['ipv6'])) {
                        $text .= '  <domain:hostAddr ip="v6">' . htmlspecialchars($hostObj['ipv6']) . "</domain:hostAddr>\n";
                    }
                    $text .= "</domain:hostAttr>\n";
                }
            }
            $from[] = '/{{ hostObjs }}/';
            $to[]   = $text;

            $from[] = '/{{ registrant }}/';
            $to[]   = isset($params['registrant']) ? htmlspecialchars($params['registrant']): '';
            $text = '';
            if (!empty($params['contacts']) && is_array($params['contacts'])) {
                foreach ($params['contacts'] as $contactType => $contactID) {
                    $text .= '<domain:contact type="' . $contactType . '">' . $contactID . '</domain:contact>' . "\n";
                }
            }
            $from[] = '/{{ contacts }}/';
            $to[] = $text;

            $from[] = '/{{ authInfoPw }}/';
            $to[] = htmlspecialchars($params['authInfoPw']);
            $from[] = '/{{ noticeID }}/';
            $to[] = htmlspecialchars($params['noticeID']);
            $from[] = '/{{ notAfter }}/';
            $to[] = htmlspecialchars($params['notAfter']);
            $from[] = '/{{ acceptedDate }}/';
            $to[] = htmlspecialchars($params['acceptedDate']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-createClaims-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <create>
      <domain:create
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
        <domain:name>{{ name }}</domain:name>
        <domain:period unit="y">{{ period }}</domain:period>
        <domain:ns>
          {{ hostObjs }}
        </domain:ns>
        <domain:registrant>{{ registrant }}</domain:registrant>
        {{ contacts }}
        <domain:authInfo>
          <domain:pw>{{ authInfoPw }}</domain:pw>
        </domain:authInfo>
      </domain:create>
    </create>
      <extension>
         <launch:create xmlns:launch="urn:ietf:params:xml:ns:launch-1.0">
            <launch:phase>claims</launch:phase>
            <launch:notice>
               <launch:noticeID>{{ noticeID }}</launch:noticeID>
               <launch:notAfter>{{ notAfter }}</launch:notAfter>
               <launch:acceptedDate>{{ acceptedDate }}</launch:acceptedDate>
            </launch:notice>
         </launch:create>
      </extension>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $xml = $this->acknowledgeFee($xml, $params, 'create');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->creData;
            $name = (string)$r->name;
            $crDate = (string)$r->crDate;
            $exDate = (string)$r->exDate;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'crDate' => $crDate,
                'exDate' => $exDate
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * domainCreateSunrise
     */
    public function domainCreateSunrise($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ period }}/';
            $to[] = (int)($params['period']);

            $from[] = '/{{ registrant }}/';
            $to[]   = isset($params['registrant']) ? htmlspecialchars($params['registrant']): '';
            $text = '';
            if (!empty($params['contacts']) && is_array($params['contacts'])) {
                foreach ($params['contacts'] as $contactType => $contactID) {
                    $text .= '<domain:contact type="' . $contactType . '">' . $contactID . '</domain:contact>' . "\n";
                }
            }
            $from[] = '/{{ contacts }}/';
            $to[] = $text;

            $from[] = '/{{ authInfoPw }}/';
            $to[] = htmlspecialchars($params['authInfoPw']);
            $from[] = '/{{ encodedSignedMark }}/';
            $to[] = htmlspecialchars($params['encodedSignedMark']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-createSunrise-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <create>
     <domain:create xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
       <domain:name>{{ name }}</domain:name>
       <domain:period unit="y">{{ period }}</domain:period>
       <domain:registrant>{{ registrant }}</domain:registrant>
       {{ contacts }}
       <domain:authInfo>
       <domain:pw>{{ authInfoPw }}</domain:pw>
       </domain:authInfo>
     </domain:create>
    </create>
     <extension>
       <launch:create xmlns:launch="urn:ietf:params:xml:ns:launch-1.0" type="application">
         <launch:phase>sunrise</launch:phase>
          <smd:encodedSignedMark xmlns:smd="urn:ietf:params:xml:ns:signedMark-1.0">{{ encodedSignedMark }}</smd:encodedSignedMark>
       </launch:create>
     </extension>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $xml = $this->acknowledgeFee($xml, $params, 'create');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->creData;
            $name = (string)$r->name;
            $crDate = (string)$r->crDate;
            $exDate = (string)$r->exDate;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'crDate' => $crDate,
                'exDate' => $exDate
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainRenew
     */
    public function domainRenew($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-renew-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <info>
      <domain:info
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
       xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd">
        <domain:name hosts="all">{{ name }}</domain:name>
      </domain:info>
    </info>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->infData;

            $expDate = (string)$r->exDate;
            $expDate = preg_replace("/^(\d+\-\d+\-\d+)\D.*$/", "$1", $expDate);
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ regperiod }}/';
            $to[] = htmlspecialchars($params['regperiod']);
            $from[] = '/{{ expDate }}/';
            $to[] = htmlspecialchars($expDate);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-renew-' . $clTRID);
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <renew>
      <domain:renew
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
        <domain:name>{{ name }}</domain:name>
        <domain:curExpDate>{{ expDate }}</domain:curExpDate>
        <domain:period unit="y">{{ regperiod }}</domain:period>
      </domain:renew>
    </renew>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $xml = $this->acknowledgeFee($xml, $params, 'renew');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
            $r = $r->response->resData->children('urn:ietf:params:xml:ns:domain-1.0')->renData;
            $name = (string)$r->name;
            $exDate = (string)$r->exDate;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'name' => $name,
                'exDate' => $exDate
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainDelete
     */
    public function domainDelete($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-delete-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
    <delete>
      <domain:delete
       xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
        <domain:name>{{ name }}</domain:name>
      </domain:delete>
    </delete>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainRestore
     */
    public function domainRestore($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-restore-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd">
  <command>
   <update>
     <domain:update xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">
       <domain:name>{{ name }}</domain:name>
       <domain:chg/>
     </domain:update>
   </update>
   <extension>
     <rgp:update xmlns:rgp="urn:ietf:params:xml:ns:rgp-1.0">
       <rgp:restore op="request"/>
     </rgp:update>
   </extension>
    <clTRID>{{ clTRID }}</clTRID>
  </command>
</epp>');
            $xml = $this->acknowledgeFee($xml, $params, 'update');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * domainReport
     */
    public function domainReport($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ name }}/';
            $to[] = htmlspecialchars($params['domainname']);
            $from[] = '/{{ report }}/';
            $to[] = $this->rgpReport($params);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-domain-report-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
   <epp xmlns="urn:ietf:params:xml:ns:epp-1.0"
        xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        xsi:schemaLocation="urn:ietf:params:xml:ns:epp-1.0
        epp-1.0.xsd">
     <command>
       <update>
         <domain:update
          xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"
          xsi:schemaLocation="urn:ietf:params:xml:ns:domain-1.0
          domain-1.0.xsd">
           <domain:name>{{ name }}</domain:name>
           <domain:chg/>
         </domain:update>
       </update>
       <extension>
         <rgp:update xmlns:rgp="urn:ietf:params:xml:ns:rgp-1.0"
          xsi:schemaLocation="urn:ietf:params:xml:ns:rgp-1.0
          rgp-1.0.xsd">
           <rgp:restore op="report">
             {{ report }}
           </rgp:restore>
         </rgp:update>
       </extension>
    <clTRID>{{ clTRID }}</clTRID>
     </command>
   </epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /** EPP Balance 0.4. Keep amounts as decimal strings. */
    public function balanceInfo()
    {
        if (!$this->isLoggedIn) {
            return ['code' => 2002, 'msg' => 'Command use error'];
        }

        $ns = 'urn:ietf:params:xml:ns:epp:balance-0.4';
        $clTRID = htmlspecialchars($this->prefix . '-balance-info-' . str_replace('.', '', (string)microtime(true)), ENT_XML1, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><command><info>'
            . '<balance:info xmlns:balance="' . $ns . '"/>'
            . '</info><clTRID>' . $clTRID . '</clTRID></command></epp>';

        try {
            $r = $this->writeRequest($xml)->response;
            $data = $r->resData->children($ns)->infData ?? null;
            if (!isset($data->balance)) {
                throw new EppException('Missing balance information.');
            }

            $balances = [];
            foreach ($data->balance as $account) {
                $row = [];
                if (isset($account->attributes()->name)) {
                    $row['name'] = (string)$account->attributes()->name;
                }
                foreach (['currency', 'balanceAvailable', 'creditLine', 'cashBalance'] as $field) {
                    $row[$field] = trim((string)$account->$field);
                    if ($row[$field] === '') {
                        throw new EppException("Missing balance field: $field.");
                    }
                }
                $row['balance'] = $row['cashBalance'];
                $row['executionLimit'] = isset($account->executionLimit) ? trim((string)$account->executionLimit) : null;
                $row['notificationThreshold'] = isset($account->notificationThreshold) ? trim((string)$account->notificationThreshold) : null;
                $balances[] = $row;
            }

            $result = ['code' => (int)$r->result['code'], 'msg' => (string)$r->result->msg];
            return $result + (count($balances) === 1 ? $balances[0] : ['balances' => $balances]);
        } catch (\Exception $e) {
            return $this->errorFields($e);
        }
    }

    /**
     * pollReq
     */
    public function pollReq()
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-poll-req-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
   <epp xmlns="urn:ietf:params:xml:ns:epp-1.0">
     <command>
       <poll op="req"/>
       <clTRID>{{ clTRID }}</clTRID>
     </command>
   </epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;
        $messages = (int)($r->response->msgQ->attributes()->count ?? 0);
        $last_id = (int)($r->response->msgQ->attributes()->id ?? 0);
        $qDate = (string)($r->response->msgQ->qDate ?? '');
        $last_msg = (string)($r->response->msgQ->msg ?? '');

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'messages' => $messages,
                'last_id' => $last_id,
                'qDate' => $qDate,
                'last_msg' => $last_msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    /**
     * pollAck
     */
    public function pollAck($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $from = $to = array();
            $from[] = '/{{ message }}/';
            $to[] = htmlspecialchars($params['msgID']);
            $from[] = '/{{ clTRID }}/';
            $clTRID = str_replace('.', '', round(microtime(1), 3));
            $to[] = htmlspecialchars($this->prefix . '-poll-ack-' . $clTRID);
            $from[] = "/<\w+:\w+>\s*<\/\w+:\w+>\s+/ims";
            $to[] = '';
            $xml = $this->fillTemplate($from, $to, '<?xml version="1.0" encoding="UTF-8" standalone="no"?>
   <epp xmlns="urn:ietf:params:xml:ns:epp-1.0">
     <command>
       <poll op="ack" msgID="{{ message }}"/>
       <clTRID>{{ clTRID }}</clTRID>
     </command>
   </epp>');
            $r = $this->writeRequest($xml);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }
    
    /**
     * rawXml
     */
    public function rawXml($params = array())
    {
        if (!$this->isLoggedIn) {
            return array(
                'code' => 2002,
                'msg' => 'Command use error'
            );
        }

        $return = array();
        try {
            $r = $this->writeRequest($params['xml']);
            $code = (int)$r->response->result->attributes()->code;
            $msg = (string)$r->response->result->msg;

            $return = array(
                'code' => $code,
                'msg' => $msg,
                'xml' => $r->asXML()
            );
        } catch (\Exception $e) {
            $return = array(
                ...$this->errorFields($e)
            );
        }

        return $return;
    }

    protected function maskSensitiveXml(string $xml): string
    {
        $xml = preg_replace_callback(
            '~(<(?:[A-Za-z0-9_-]+:)?(?:pw|newPW|newPw)>\s*)(.*?)(\s*</(?:[A-Za-z0-9_-]+:)?(?:pw|newPW|newPw)>)~si',
            static fn($m) => $m[1] . '**********' . $m[3],
            $xml
        );

        return $xml;
    }

    public function _response_log($content)
    {
        if (!$this->loggingEnabled) {
            return;
        }

        // This runs before writeRequest() parses or sanitises extended errors.
        $content = str_contains((string)$content, 'extValue')
            ? '[EPP response with extended details withheld]'
            : $this->maskSensitiveXml((string)$content);

        $this->responseLogger->info($content);
        $this->commonLogger->info($content);
    }

    public function _request_log($content)
    {
        if (!$this->loggingEnabled) {
            return;
        }

        $content = $this->maskSensitiveXml((string) $content);

        $this->requestLogger->info($content);
        $this->commonLogger->info($content);
    }

}