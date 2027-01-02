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

namespace Pinga\Tembo\Registries;

use Pinga\Tembo\Epp;
use Pinga\Tembo\Exception\EppException;

/** Serbian National Internet Domain Registry (RNIDS, RSreg). */
class RsEpp extends Epp
{
    private const RNIDS = 'http://www.rnids.rs/epp/xml/rnids-1.0';
    private const CONTACT = 'http://www.rnids.rs/epp/xml/contact-rnids-ext-1.0';
    private const DOMAIN = 'http://www.rnids.rs/epp/xml/domain-rnids-ext-1.0';
    private const SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
    private const CONTACT_FIELDS = ['ident', 'identDescription', 'identExpiry', 'isLegalEntity', 'identKind', 'vatNo'];
    private const DOMAIN_FIELDS = ['remark', 'isWhoisPrivacy', 'operationMode', 'notifyAdmin', 'dnsSec'];
    private const BOOLEAN_FIELDS = ['isLegalEntity', 'isWhoisPrivacy', 'notifyAdmin', 'dnsSec', 'isDomainVerified', 'isWhoisPrivacyPaid'];

    private bool $helloOnConnect = false;

    public function connect($params = array())
    {
        $test = strtolower((string)($params['host'] ?? '')) === 'epp-test.rnids.rs';
        $mode = $params['greetingMode'] ?? ($test ? 'hello' : 'unsolicited');
        if (!in_array($mode, ['hello', 'unsolicited'], true)) {
            throw new EppException('greetingMode must be hello or unsolicited.');
        }
        $this->helloOnConnect = $mode === 'hello';
        try {
            return parent::connect($params);
        } finally {
            $this->helloOnConnect = false;
        }
    }

    public function readResponse()
    {
        // The test endpoint waits for hello. Clear the flag before writeRequest
        // reads the reply, so the regular framed reader handles it exactly once.
        if ($this->helloOnConnect) {
            $this->helloOnConnect = false;
            $reply = parent::writeRequest('<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><hello/></epp>');
            if (!isset($reply->greeting)) {
                $this->disconnect();
                throw new EppException('Expected an RNIDS greeting.');
            }
            return $reply->asXML();
        }
        return parent::readResponse();
    }

    protected function addLoginExtensions(\XMLWriter $xml): void
    {
        $xml->startElement('svcExtension');
        $xml->writeElement('extURI', self::RNIDS);
        $xml->endElement();
    }

    protected function maskSensitiveXml(string $xml): string
    {
        if (str_contains($xml, self::CONTACT)) {
            return '[RNIDS contact XML withheld]';
        }
        return parent::maskSensitiveXml($xml);
    }

    private static function escape($value): string
    {
        if (!is_scalar($value)) {
            throw new EppException('Expected a scalar XML field.');
        }
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function required(array $params, string $key): string
    {
        $value = $params[$key] ?? null;
        if (!is_scalar($value) || trim((string)$value) === '') {
            throw new EppException("Missing required RNIDS field: $key.");
        }
        return self::escape($value);
    }

    private function runCommand(callable $command): array
    {
        if (!$this->isLoggedIn) {
            return ['code' => 2002, 'msg' => 'Command use error'];
        }
        try {
            return $command();
        } catch (\Exception $e) {
            return $this->errorFields($e);
        }
    }

    private function request(string $verb, string $object, string $body, string $extension = '', string $op = ''): \SimpleXMLElement
    {
        $attr = $op === '' ? '' : ' op="' . self::escape($op) . '"';
        $id = self::escape($this->prefix . '-' . $object . '-' . $verb . '-' . bin2hex(random_bytes(6)));
        $xml = '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><command>'
            . "<$verb$attr><$object:$verb xmlns:$object=\"urn:ietf:params:xml:ns:$object-1.0\">"
            . $body . "</$object:$verb></$verb>"
            . ($extension === '' ? '' : "<extension>$extension</extension>")
            . "<clTRID>$id</clTRID></command></epp>";
        $response = $this->writeRequest($xml)->response;
        if (in_array($verb, ['info', 'check'], true) && !isset($response->resData)) {
            throw new EppException("Missing RNIDS $object $verb result data.");
        }
        return $response;
    }

    private static function result(\SimpleXMLElement $response): array
    {
        return ['code' => (int)$response->result['code'], 'msg' => (string)$response->result->msg];
    }

    private static function extension(string $object, array $params): string
    {
        $contact = $object === 'contact';
        $uri = $contact ? self::CONTACT : self::DOMAIN;
        $prefix = $object . 'Ext';
        $body = '';
        foreach (($contact ? self::CONTACT_FIELDS : self::DOMAIN_FIELDS) as $key) {
            if (!isset($params[$key])) {
                continue;
            }
            $value = $params[$key];
            if (in_array($key, self::BOOLEAN_FIELDS, true)) {
                $value = match ($value) {
                    true, 1, '1', 'true' => 'true',
                    false, 0, '0', 'false' => 'false',
                    default => throw new EppException("Invalid RNIDS boolean: $key."),
                };
            } elseif ($key === 'operationMode' && !in_array($value, ['normal', 'secure'], true)) {
                throw new EppException('Invalid RNIDS operationMode.');
            } elseif ($key === 'identKind' && !in_array($value, ['personal_ID', 'personal_IDDocument', 'passport', 'other'], true)) {
                throw new EppException('Invalid RNIDS identKind.');
            }
            $body .= "<$prefix:$key>" . self::escape($value) . "</$prefix:$key>";
        }
        return $body === '' ? '' : "<$prefix:$object-ext xmlns:$prefix=\"$uri\">$body</$prefix:$object-ext>";
    }

    private static function readExtension(\SimpleXMLElement $response, string $object): array
    {
        if (!isset($response->extension)) {
            return [];
        }
        $contact = $object === 'contact';
        $ext = $response->extension->children($contact ? self::CONTACT : self::DOMAIN);
        $node = $ext->{$object . '-ext'} ?? null;
        $fields = $contact ? self::CONTACT_FIELDS : array_merge(self::DOMAIN_FIELDS, [
            'isDomainVerified', 'isWhoisPrivacyPaid', 'domainVerifiedOn',
            'domainVerificationRequestExpiresOn', 'whoisPrivacyPaidUntil',
        ]);
        $out = [];
        foreach ($fields as $key) {
            if (isset($node->$key)) {
                $value = (string)$node->$key;
                $out[$key] = in_array($key, self::BOOLEAN_FIELDS, true)
                    ? in_array($value, ['1', 'true'], true) : $value;
            }
        }
        return $out;
    }

    private static function auth(string $object, array $params): string
    {
        return isset($params['authInfoPw']) ? "<$object:authInfo><$object:pw>"
            . self::escape($params['authInfoPw']) . "</$object:pw></$object:authInfo>" : '';
    }

    private static function contactFields(array $p, bool $create): string
    {
        $body = '';
        $type = $p['type'] ?? 'int';
        if (!in_array($type, ['int', 'loc'], true)) {
            throw new EppException('Contact postal type must be int or loc.');
        }
        $postal = '';
        if ($create || isset($p['firstname']) || isset($p['lastname'])) {
            $name = trim(($p['firstname'] ?? '') . ' ' . ($p['lastname'] ?? ''));
            if ($name === '') {
                throw new EppException('Contact name is required.');
            }
            $postal .= '<contact:name>' . self::escape($name) . '</contact:name>';
        }
        if (isset($p['companyname']) && (!$create || $p['companyname'] !== '')) {
            $postal .= '<contact:org>' . self::escape($p['companyname']) . '</contact:org>';
        }
        $address = ['address1', 'address2', 'address3', 'city', 'state', 'postcode', 'country'];
        if ($create || array_filter($address, static fn ($key) => isset($p[$key]))) {
            $postal .= '<contact:addr><contact:street>' . self::required($p, 'address1') . '</contact:street>';
            foreach (['address2', 'address3'] as $key) {
                if (isset($p[$key]) && $p[$key] !== '') {
                    $postal .= '<contact:street>' . self::escape($p[$key]) . '</contact:street>';
                }
            }
            $postal .= '<contact:city>' . self::required($p, 'city') . '</contact:city>';
            foreach (['state' => 'sp', 'postcode' => 'pc'] as $key => $tag) {
                if (isset($p[$key]) && $p[$key] !== '') {
                    $postal .= "<contact:$tag>" . self::escape($p[$key]) . "</contact:$tag>";
                }
            }
            $postal .= '<contact:cc>' . self::required($p, 'country') . '</contact:cc></contact:addr>';
        }
        if ($postal !== '') {
            $body .= '<contact:postalInfo type="' . $type . '">' . $postal . '</contact:postalInfo>';
        }
        if ($create || isset($p['fullphonenumber'])) {
            $body .= '<contact:voice>' . self::required($p, 'fullphonenumber') . '</contact:voice>';
        }
        if (isset($p['fax'])) {
            $body .= '<contact:fax>' . self::escape($p['fax']) . '</contact:fax>';
        }
        if ($create || isset($p['email'])) {
            $body .= '<contact:email>' . self::required($p, 'email') . '</contact:email>';
        }
        $body .= self::auth('contact', $p);
        if (isset($p['disclose'])) {
            $flag = match ($p['disclose']) {
                true, '1', 1 => '1',
                false, '0', 0 => '0',
                default => throw new EppException('Contact disclose must be 0 or 1.'),
            };
            $body .= '<contact:disclose flag="' . $flag . '">'
                . '<contact:name type="' . $type . '"/><contact:org type="' . $type . '"/>'
                . '<contact:addr type="' . $type . '"/><contact:voice/><contact:email/></contact:disclose>';
        }
        return $body;
    }

    public function contactCreate($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<contact:id>' . self::required($params, 'id') . '</contact:id>' . self::contactFields($params, true);
            $r = $this->request('create', 'contact', $body, self::extension('contact', $params));
            if (!isset($r->resData)) {
                return self::result($r);
            }
            $data = $r->resData->children('urn:ietf:params:xml:ns:contact-1.0')->creData;
            return self::result($r) + ['id' => (string)$data->id, 'crDate' => (string)$data->crDate];
        });
    }

    public function contactUpdate($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<contact:id>' . self::required($params, 'id') . '</contact:id>';
            $changes = self::contactFields($params, false);
            $ext = self::extension('contact', $params);
            if ($changes === '' && $ext === '') {
                throw new EppException('No contact changes supplied.');
            }
            if ($changes !== '') {
                $body .= "<contact:chg>$changes</contact:chg>";
            }
            return self::result($this->request('update', 'contact', $body, $ext));
        });
    }

    public function contactInfo($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<contact:id>' . self::required($params, 'contact') . '</contact:id>' . self::auth('contact', $params);
            $r = $this->request('info', 'contact', $body);
            $data = $r->resData->children('urn:ietf:params:xml:ns:contact-1.0')->infData;
            if (!isset($data->id)) {
                throw new EppException('Missing RNIDS contact information.');
            }
            $out = self::result($r) + self::readExtension($r, 'contact') + ['status' => []];
            foreach (['id', 'roid', 'voice', 'fax', 'email', 'clID', 'crID', 'crDate', 'upID', 'upDate', 'trDate'] as $field) {
                $out[$field] = (string)$data->$field;
            }
            foreach ($data->status as $status) {
                $out['status'][count($out['status']) + 1] = (string)$status->attributes()->s;
            }
            $postal = $data->postalInfo[0] ?? null;
            $out['name'] = (string)($postal->name ?? '');
            $out['org'] = (string)($postal->org ?? '');
            for ($i = 0; $i < 3; $i++) {
                $out['street' . ($i + 1)] = (string)($postal->addr->street[$i] ?? '');
            }
            foreach (['city' => 'city', 'state' => 'sp', 'postal' => 'pc', 'country' => 'cc'] as $key => $field) {
                $out[$key] = (string)($postal->addr->$field ?? '');
            }
            $out['authInfo'] = (string)($data->authInfo->pw ?? '');
            return $out;
        });
    }

    private static function domainName(array $params): string
    {
        return '<domain:name>' . self::required($params, 'domainname') . '</domain:name>';
    }

    /** Normalize Tembo nameservers, preserving multiple addresses per host. */
    private static function hosts(array $input): array
    {
        $hosts = [];
        foreach ($input as $entry) {
            $name = is_array($entry) ? ($entry['hostName'] ?? null) : $entry;
            if (!is_string($name) || trim($name) === '' || $name !== trim($name)) {
                throw new EppException('Each nameserver requires a hostname.');
            }
            $key = strtolower(rtrim($name, '.'));
            if ($key === '' || isset($hosts[$key])) {
                throw new EppException('Empty or duplicate nameserver.');
            }
            $addresses = [];
            if (is_array($entry)) {
                foreach (['ipv4' => FILTER_FLAG_IPV4, 'ipv6' => FILTER_FLAG_IPV6] as $family => $flag) {
                    foreach ((array)($entry[$family] ?? []) as $ip) {
                        if ($ip === '') {
                            continue;
                        }
                        if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, $flag)) {
                            throw new EppException("Invalid $family nameserver address.");
                        }
                        $addresses[$ip] = substr($family, 2);
                    }
                }
            }
            ksort($addresses);
            $hosts[$key] = ['name' => $name, 'addresses' => $addresses];
        }
        return $hosts;
    }

    private static function nameserverXml(array $hosts): string
    {
        if (!$hosts) {
            return '';
        }
        // A single ns block must use one representation for all its hosts.
        $attributes = array_filter(array_column($hosts, 'addresses')) !== [];
        $xml = '<domain:ns>';
        foreach ($hosts as $host) {
            $name = self::escape($host['name']);
            if (!$attributes) {
                $xml .= "<domain:hostObj>$name</domain:hostObj>";
                continue;
            }
            $xml .= "<domain:hostAttr><domain:hostName>$name</domain:hostName>";
            foreach ($host['addresses'] as $ip => $family) {
                $xml .= "<domain:hostAddr ip=\"$family\">$ip</domain:hostAddr>";
            }
            $xml .= '</domain:hostAttr>';
        }
        return $xml . '</domain:ns>';
    }

    public function domainInfo($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $r = $this->request('info', 'domain', self::domainName($params) . self::auth('domain', $params));
            $data = $r->resData->children('urn:ietf:params:xml:ns:domain-1.0')->infData;
            if (!isset($data->name) || trim((string)$data->name) === '') {
                throw new EppException('Missing RNIDS domain information.');
            }
            $out = self::result($r) + self::readExtension($r, 'domain')
                + ['status' => [], 'contact' => [], 'ns' => [], 'host' => [], 'nss' => []];
            foreach (['name', 'roid', 'registrant', 'clID', 'crID', 'crDate', 'upID', 'upDate', 'exDate', 'trDate'] as $field) {
                $out[$field] = (string)$data->$field;
            }
            $out['authInfo'] = (string)($data->authInfo->pw ?? '');
            foreach ($data->status as $status) {
                $out['status'][count($out['status']) + 1] = (string)$status->attributes()->s;
            }
            foreach ($data->contact as $contact) {
                $out['contact'][count($out['contact']) + 1] = ['type' => (string)$contact->attributes()->type, 'id' => (string)$contact];
            }
            foreach ($data->host as $host) {
                $out['host'][count($out['host']) + 1] = (string)$host;
            }
            foreach ($data->ns->hostObj ?? [] as $host) {
                $out['nss'][] = ['hostName' => (string)$host];
            }
            foreach ($data->ns->hostAttr ?? [] as $host) {
                $entry = ['hostName' => (string)$host->hostName];
                foreach ($host->hostAddr as $addr) {
                    $entry[str_contains((string)$addr, ':') ? 'ipv6' : 'ipv4'][] = (string)$addr;
                }
                $out['nss'][] = $entry;
            }
            foreach ($out['nss'] as $i => $entry) {
                $out['ns'][$i + 1] = $entry['hostName'];
            }
            if (isset($r->extension)) {
                $sec = $r->extension->children(self::SECDNS)->infData;
                foreach ($sec->dsData ?? [] as $ds) {
                    $out['dsData'][] = ['keyTag' => (int)$ds->keyTag, 'alg' => (int)$ds->alg,
                        'digestType' => (int)$ds->digestType, 'digest' => (string)$ds->digest];
                }
            }
            return $out;
        });
    }

    public function domainUpdateNS($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $numbered = preg_grep('/^ns\d+$/iD', array_keys($params));
            if (!$numbered && !empty($params['nss']) && ($params['removeAllNameservers'] ?? false) !== true) {
                if (!is_array($params['nss']) || !array_is_list($params['nss'])) {
                    throw new EppException('Expected a nameserver list.');
                }
                $desired = self::hosts($params['nss']);
            } else {
                $desired = self::hosts($this->requestedHostNameservers($params));
            }
            $name = self::domainName($params);
            $info = $this->domainInfo(['domainname' => $params['domainname']]);
            if (isset($info['error']) || $info['code'] !== 1000) {
                return $info;
            }
            if (strcasecmp(rtrim($info['name'], '.'), rtrim($params['domainname'], '.')) !== 0) {
                throw new EppException('RNIDS returned information for a different domain.');
            }
            $current = self::hosts($info['nss']);
            $add = array_diff_key($desired, $current);
            $rem = array_diff_key($current, $desired);
            foreach (array_intersect_key($desired, $current) as $key => $host) {
                // A hostname-only request leaves existing glue intact.
                if ($host['addresses'] && $host['addresses'] !== $current[$key]['addresses']) {
                    $add[$key] = $host;
                    $rem[$key] = $current[$key];
                }
            }
            if (!$add && !$rem) {
                return ['code' => 1000, 'msg' => 'Nameservers unchanged; nothing sent.'];
            }
            $body = $name;
            if ($add) {
                $body .= '<domain:add>' . self::nameserverXml($add) . '</domain:add>';
            }
            if ($rem) {
                $body .= '<domain:rem>' . self::nameserverXml($rem) . '</domain:rem>';
            }
            return self::result($this->request('update', 'domain', $body));
        });
    }

    private static function dsRecord(array $params, int $index): string
    {
        $xml = '<secDNS:dsData>';
        foreach (['keyTag', 'alg', 'digestType', 'digest'] as $key) {
            $xml .= "<secDNS:$key>" . self::required($params, $key . '_' . $index) . "</secDNS:$key>";
        }
        return $xml . '</secDNS:dsData>';
    }

    private function registerDomain(array $params, bool $dnssec): array
    {
        return $this->runCommand(function () use ($params, $dnssec) {
            $body = self::domainName($params);
            if (isset($params['period'])) {
                $body .= '<domain:period unit="y">' . self::required($params, 'period') . '</domain:period>';
            }
            $nss = $params['nss'] ?? [];
            if (!is_array($nss)) {
                throw new EppException('Expected a nameserver list.');
            }
            $body .= self::nameserverXml(self::hosts($nss));
            $body .= '<domain:registrant>' . self::required($params, 'registrant') . '</domain:registrant>';
            $contacts = $params['contacts'] ?? [];
            if (!is_array($contacts) || !isset($contacts['admin'], $contacts['tech'])) {
                throw new EppException('RNIDS requires admin and tech contacts.');
            }
            foreach ($contacts as $role => $id) {
                if (!in_array($role, ['admin', 'tech', 'billing'], true)) {
                    throw new EppException('Invalid RNIDS contact role.');
                }
                $body .= '<domain:contact type="' . $role . '">' . self::required($contacts, $role) . '</domain:contact>';
            }
            $body .= self::auth('domain', $params);
            $extension = self::extension('domain', $params);
            if ($dnssec) {
                $count = filter_var($params['dnssec_records'] ?? 1, FILTER_VALIDATE_INT);
                if (!$count || $count < 1) {
                    throw new EppException('Supply at least one DS record.');
                }
                $extension .= '<secDNS:create xmlns:secDNS="' . self::SECDNS . '">';
                for ($i = 1; $i <= $count; $i++) {
                    $extension .= self::dsRecord($params, $i);
                }
                $extension .= '</secDNS:create>';
            }
            $r = $this->request('create', 'domain', $body, $extension);
            if (!isset($r->resData)) {
                return self::result($r);
            }
            $data = $r->resData->children('urn:ietf:params:xml:ns:domain-1.0')->creData;
            return self::result($r) + ['name' => (string)$data->name, 'crDate' => (string)$data->crDate, 'exDate' => (string)$data->exDate];
        });
    }

    public function domainCreate($params = array())
    {
        return $this->registerDomain($params, false);
    }

    public function domainCreateDNSSEC($params = array())
    {
        return $this->registerDomain($params, true);
    }

    /** Keep RSreg policy changes separate from registrant and DNSSEC updates. */
    public function domainUpdateExtension(array $params): array
    {
        return $this->runCommand(function () use ($params) {
            $ext = self::extension('domain', $params);
            if ($ext === '') {
                throw new EppException('No RNIDS domain changes supplied.');
            }
            return self::result($this->request('update', 'domain', self::domainName($params), $ext));
        });
    }

    public function domainUpdateStatus($params = array())
    {
        if ($this->isLoggedIn && (($params['status'] ?? '') !== 'clientUpdateProhibited'
            || !in_array($params['command'] ?? '', ['add', 'rem'], true))) {
            return ['error' => 'RNIDS only allows adding or removing clientUpdateProhibited.'];
        }
        return parent::domainUpdateStatus($params);
    }

    public function domainUpdateDNSSEC($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $cmd = $params['command'] ?? '';
            if (!in_array($cmd, ['add', 'rem', 'addrem', 'removeAll', 'replace'], true)) {
                throw new EppException('Invalid DS update command.');
            }
            $ext = '<secDNS:update xmlns:secDNS="' . self::SECDNS . '">';
            if ($cmd === 'removeAll' || $cmd === 'replace') {
                $ext .= '<secDNS:rem><secDNS:all>true</secDNS:all></secDNS:rem>';
            } elseif ($cmd === 'rem' || $cmd === 'addrem') {
                $ext .= '<secDNS:rem>' . self::dsRecord($params, 1) . '</secDNS:rem>';
            }
            if ($cmd === 'add' || $cmd === 'addrem' || $cmd === 'replace') {
                $ext .= '<secDNS:add>' . self::dsRecord($params, $cmd === 'addrem' ? 2 : 1) . '</secDNS:add>';
            }
            return self::result($this->request('update', 'domain', self::domainName($params), $ext . '</secDNS:update>'));
        });
    }

    public function domainTransfer($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $op = $params['op'] ?? '';
            if (!in_array($op, ['request', 'query', 'approve', 'reject', 'cancel'], true)) {
                throw new EppException('Invalid transfer operation.');
            }
            $body = self::domainName($params);
            if ($op === 'request' && isset($params['years'])) {
                $body .= '<domain:period unit="y">' . self::required($params, 'years') . '</domain:period>';
            }
            if (isset($params['authInfoPw']) && $params['authInfoPw'] !== '') {
                $body .= self::auth('domain', $params);
            }
            $r = $this->request('transfer', 'domain', $body, '', $op);
            $out = self::result($r);
            // Approve, cancel and reject can return just the EPP result.
            if (isset($r->resData)) {
                $data = $r->resData->children('urn:ietf:params:xml:ns:domain-1.0')->trnData;
                foreach (['name', 'trStatus', 'reID', 'reDate', 'acID', 'acDate', 'exDate'] as $key) {
                    if (isset($data->$key)) {
                        $out[$key] = (string)$data->$key;
                    }
                }
            }
            return $out;
        });
    }

    public function hostCheck($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<host:name>' . self::required($params, 'hostname') . '</host:name>';
            $r = $this->request('check', 'host', $body);
            $data = $r->resData->children('urn:ietf:params:xml:ns:host-1.0')->chkData;
            $hosts = [];
            foreach ($data->cd as $cd) {
                $hosts[count($hosts) + 1] = [
                    'name' => (string)$cd->name,
                    'reason' => (string)$cd->reason,
                    'avail' => (int)in_array((string)$cd->name->attributes()->avail, ['1', 'true'], true),
                ];
            }
            return self::result($r) + ['hosts' => $hosts];
        });
    }

    private function unsupported(string $operation): array
    {
        if (!$this->isLoggedIn) {
            return ['code' => 2002, 'msg' => 'Command use error'];
        }
        throw new EppException("$operation is not supported by the RNIDS profile.");
    }

    public function contactTransfer($params = array())
    {
        return $this->unsupported('Contact transfer');
    }

    public function domainCheckClaims($params = array())
    {
        return $this->unsupported('Claims');
    }

    public function domainCheckFee($params = array())
    {
        return $this->unsupported('Fee extension');
    }

    public function domainCreateClaims($params = array())
    {
        return $this->unsupported('Claims');
    }

    public function domainCreateSunrise($params = array())
    {
        return $this->unsupported('Sunrise');
    }

    public function domainRestore($params = array())
    {
        return $this->unsupported('RGP restore');
    }

    public function domainReport($params = array())
    {
        return $this->unsupported('RGP report');
    }
}
