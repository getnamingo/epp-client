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

/** DNS Belgium (.be). */
class BeEpp extends Epp
{
    private const DNSBE = 'http://www.dns.be/xml/epp/dnsbe-1.0';
    private const SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
    private const ORGEXT = 'urn:ietf:params:xml:ns:epp:orgext-1.0';

    protected array $loginObjects = [
        'urn:ietf:params:xml:ns:contact-1.0',
        'urn:ietf:params:xml:ns:domain-1.0',
    ];

    protected $loginExtensions = [
        self::DNSBE,
        'http://www.dns.be/xml/epp/nsgroup-1.0',
        'http://www.dns.be/xml/epp/keygroup-1.0',
        self::SECDNS,
    ];

    public function login($params = array())
    {
        if (!empty($params['newpw'])) {
            return ['error' => 'DNS Belgium password changes must be made in My registrations.'];
        }
        return parent::login($params);
    }

    protected function maskSensitiveXml(string $xml): string
    {
        if (str_contains($xml, self::DNSBE) && preg_match('~<(?:[\w.-]+:)?(?:vat|verificationurl)\b~i', $xml)) {
            return '[DNS Belgium contact XML withheld]';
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
            throw new EppException("Missing required DNS Belgium field: $key.");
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
            throw new EppException("Missing DNS Belgium $object $verb result data.");
        }
        return $response;
    }

    private static function result(\SimpleXMLElement $response): array
    {
        return ['code' => (int)$response->result['code'], 'msg' => (string)$response->result->msg];
    }

    private static function extension(string $verb, string $body): string
    {
        return '<dnsbe:ext xmlns:dnsbe="' . self::DNSBE . '"><dnsbe:' . $verb . '>'
            . $body . '</dnsbe:' . $verb . '></dnsbe:ext>';
    }

    private static function contactExtension(array $params, bool $create): string
    {
        $body = '';
        if ($create) {
            $type = $params['beType'] ?? '';
            if (!in_array($type, ['licensee', 'billing', 'tech', 'onsite'], true)) {
                throw new EppException('Expected beType licensee, billing, tech or onsite.');
            }
            if ($type === 'billing' || $type === 'tech') {
                self::required($params, 'companyname');
            }
            $body = "<dnsbe:type>$type</dnsbe:type>";
        }
        if (isset($params['vat']) && (!$create || $params['vat'] !== '')) {
            $body .= '<dnsbe:vat>' . self::escape($params['vat']) . '</dnsbe:vat>';
        }
        if ($create || isset($params['lang'])) {
            $lang = $params['lang'] ?? 'en';
            if (!in_array($lang, ['en', 'fr', 'nl'], true)) {
                throw new EppException('Expected contact lang en, fr or nl.');
            }
            $body .= "<dnsbe:lang>$lang</dnsbe:lang>";
        }
        if ($body === '') {
            return '';
        }
        if (!$create) {
            $body = "<dnsbe:chg>$body</dnsbe:chg>";
        }
        return self::extension($create ? 'create' : 'update', "<dnsbe:contact>$body</dnsbe:contact>");
    }

    private static function readExtension(\SimpleXMLElement $r, string $object): array
    {
        $out = [];
        if (!isset($r->extension)) {
            return $out;
        }
        $info = $r->extension->children(self::DNSBE)->ext->infData->$object ?? null;
        if ($info !== null) {
            foreach ($info->children(self::DNSBE) as $key => $node) {
                if ($key === 'nsgroup' || $key === 'keygroup') {
                    $out[$key][] = (string)$node;
                } elseif (in_array($key, ['onhold', 'quarantined', 'nameserversOverridden'], true)) {
                    $out[$key] = in_array((string)$node, ['true', '1'], true);
                    if (isset($node->attributes()->reason)) {
                        $out[$key . 'Reason'] = (string)$node->attributes()->reason;
                    }
                } elseif (in_array($key, ['type', 'vat', 'lang', 'verification', 'verificationurl',
                    'verificationtype', 'monitoringStatus', 'deletionDate', 'deleteDate', 'availableDate'], true)) {
                    $out[$key === 'type' ? 'beType' : $key] = (string)$node;
                }
            }
        }
        foreach ($r->extension->children(self::ORGEXT)->infData->id ?? [] as $id) {
            if ((string)$id->attributes()->role === 'reseller') {
                $out['reseller'] = (string)$id;
            }
        }
        return $out;
    }

    private static function contactFields(array $p, bool $create): string
    {
        $body = '';
        $type = 'loc';
        $postal = '';
        if ($create || isset($p['firstname']) || isset($p['lastname'])) {
            $name = trim(self::escape($p['firstname'] ?? '') . ' ' . self::escape($p['lastname'] ?? ''));
            if ($name === '') {
                throw new EppException('Contact name is required.');
            }
            $postal .= '<contact:name>' . $name . '</contact:name>';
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
            if (isset($p['state']) && $p['state'] !== '') {
                $postal .= '<contact:sp>' . self::escape($p['state']) . '</contact:sp>';
            }
            $postal .= '<contact:pc>' . self::required($p, 'postcode') . '</contact:pc>';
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

        if ($create) {
            $body .= '<contact:authInfo><contact:pw/></contact:authInfo>';
        }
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
            $r = $this->request('create', 'contact', $body, self::contactExtension($params, true));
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
            $ext = self::contactExtension($params, false);
            if ($changes === '' && $ext === '') {
                throw new EppException('No contact changes supplied.');
            }
            $body .= "<contact:chg>$changes</contact:chg>";
            return self::result($this->request('update', 'contact', $body, $ext));
        });
    }

    public function contactInfo($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<contact:id>' . self::required($params, 'contact') . '</contact:id>';
            $r = $this->request('info', 'contact', $body, self::extension('info', '<dnsbe:contact version="2.0"/>'));
            $data = $r->resData->children('urn:ietf:params:xml:ns:contact-1.0')->infData;
            if (!isset($data->id)) {
                throw new EppException('Missing DNS Belgium contact information.');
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

    private static function nameserverXml(array $hosts, bool $transfer = false): string
    {
        if (!$hosts) {
            return '';
        }
        if (count($hosts) > 9) {
            throw new EppException('DNS Belgium accepts at most nine inline nameservers.');
        }
        $xml = $transfer ? '<dnsbe:ns xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">' : '<domain:ns>';
        foreach ($hosts as $host) {
            $name = self::escape($host['name']);
            $xml .= "<domain:hostAttr><domain:hostName>$name</domain:hostName>";
            foreach ($host['addresses'] as $ip => $family) {
                $xml .= "<domain:hostAddr ip=\"$family\">$ip</domain:hostAddr>";
            }
            $xml .= '</domain:hostAttr>';
        }
        return $xml . ($transfer ? '</dnsbe:ns>' : '</domain:ns>');
    }

    public function domainInfo($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $r = $this->request('info', 'domain', self::domainName($params),
                self::extension('info', '<dnsbe:domain version="2.0"/>'));
            $data = $r->resData->children('urn:ietf:params:xml:ns:domain-1.0')->infData;
            if (!isset($data->name) || trim((string)$data->name) === '') {
                throw new EppException('Missing DNS Belgium domain information.');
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
                foreach ($sec->keyData ?? [] as $key) {
                    $out['keyData'][] = ['flags' => (int)$key->flags, 'protocol' => (int)$key->protocol,
                        'alg' => (int)$key->alg, 'pubKey' => (string)$key->pubKey];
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
            if (count($desired) > 9) {
                throw new EppException('DNS Belgium accepts at most nine inline nameservers.');
            }
            $name = self::domainName($params);
            $info = $this->domainInfo(['domainname' => $params['domainname']]);
            if (isset($info['error']) || $info['code'] !== 1000) {
                return $info;
            }
            if (strcasecmp(rtrim($info['name'], '.'), rtrim($params['domainname'], '.')) !== 0) {
                throw new EppException('DNS Belgium returned information for a different domain.');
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

    private static function contacts(array $params, bool $transfer): string
    {
        $contacts = $params['contacts'] ?? null;
        if (!is_array($contacts) || array_diff(array_keys($contacts), ['billing', 'tech', 'onsite'])) {
            throw new EppException('Expected DNS Belgium billing, tech or onsite contacts.');
        }
        $xml = '';
        foreach (['billing', 'tech', 'onsite'] as $role) {
            $ids = $contacts[$role] ?? [];
            $ids = is_array($ids) ? $ids : [$ids];
            if (!array_is_list($ids) || ($role === 'billing' ? count($ids) !== 1 : count($ids) > 5)) {
                throw new EppException('Supply one billing and up to five tech and five onsite contacts.');
            }
            foreach ($ids as $value) {
                $id = self::required([$role => $value], $role);
                $xml .= $transfer ? "<dnsbe:$role>$id</dnsbe:$role>"
                    : '<domain:contact type="' . $role . '">' . $id . '</domain:contact>';
            }
        }
        if (empty($contacts['tech']) && empty($contacts['onsite'])) {
            throw new EppException('DNS Belgium requires at least one tech or onsite contact.');
        }
        return $xml;
    }

    private static function groups(array $params): string
    {
        $xml = '';
        foreach (['nsgroup', 'keygroup'] as $key) {
            if (!isset($params[$key])) {
                continue;
            }
            $groups = is_array($params[$key]) ? $params[$key] : [$params[$key]];
            foreach ($groups as $value) {
                $xml .= "<dnsbe:$key>" . self::required([$key => $value], $key) . "</dnsbe:$key>";
            }
        }
        return $xml;
    }

    private static function keyRecord(array $params, int $i): string
    {
        if (!in_array($params["flags_$i"] ?? 257, [257, '257'], true)
            || !in_array($params["protocol_$i"] ?? 3, [3, '3'], true)) {
            throw new EppException('DNS Belgium requires DNSKEY flags 257 and protocol 3.');
        }
        return '<secDNS:keyData><secDNS:flags>257</secDNS:flags><secDNS:protocol>3</secDNS:protocol>'
            . '<secDNS:alg>' . self::required($params, "alg_$i") . '</secDNS:alg>'
            . '<secDNS:pubKey>' . self::required($params, "pubKey_$i") . '</secDNS:pubKey></secDNS:keyData>';
    }

    private static function keys(array $params): string
    {
        if (!empty($params['keygroup'])) {
            throw new EppException('Cannot combine DNSKEYs and keygroups.');
        }
        $count = filter_var($params['dnssec_records'] ?? 1, FILTER_VALIDATE_INT);
        if (!$count || $count < 1 || $count > 4) {
            throw new EppException('Supply one to four DNSKEY records.');
        }
        $xml = '';
        for ($i = 1; $i <= $count; $i++) {
            $xml .= self::keyRecord($params, $i);
        }
        return '<secDNS:create xmlns:secDNS="' . self::SECDNS . '">' . $xml . '</secDNS:create>';
    }

    private static function nameservers(array $params, bool $transfer = false): string
    {
        $list = $params['nss'] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            throw new EppException('Expected a nameserver list.');
        }
        return self::nameserverXml(self::hosts($list), $transfer);
    }

    private function registerDomain(array $params, bool $dnssec): array
    {
        return $this->runCommand(function () use ($params, $dnssec) {
            if (!in_array($params['period'] ?? 1, [1, '1'], true)) {
                throw new EppException('DNS Belgium accepts a one-year period only.');
            }
            $body = self::domainName($params) . '<domain:period unit="y">1</domain:period>'
                . self::nameservers($params)
                . '<domain:registrant>' . self::required($params, 'registrant') . '</domain:registrant>'
                . self::contacts($params, false) . '<domain:authInfo><domain:pw/></domain:authInfo>';
            $groups = self::groups($params);
            $extension = $groups === '' ? '' : self::extension('create', "<dnsbe:domain>$groups</dnsbe:domain>");
            if ($dnssec || isset($params['pubKey_1'])) {
                $extension .= self::keys($params);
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

    private static function groupChanges(array $params): string
    {
        $changes = '';
        foreach (['add', 'rem'] as $action) {
            if (isset($params[$action])) {
                $group = $params[$action];
                if (!is_array($group) || array_diff(array_keys($group), ['nsgroup', 'keygroup'])) {
                    throw new EppException('Expected nsgroup or keygroup changes.');
                }
                $xml = self::groups($group);
                if ($xml !== '') {
                    $changes .= "<dnsbe:$action>$xml</dnsbe:$action>";
                }
            }
        }
        return $changes === '' ? '' : self::extension('update', "<dnsbe:domain>$changes</dnsbe:domain>");
    }

    public function domainUpdateExtension(array $params): array
    {
        return $this->runCommand(function () use ($params) {
            $extension = self::groupChanges($params);
            if (isset($params['resellerAction'])) {
                $action = $params['resellerAction'];
                if (!in_array($action, ['add', 'rem', 'chg'], true)) {
                    throw new EppException('Expected resellerAction add, rem or chg.');
                }
                $id = $action === 'rem' ? '' : self::required($params, 'reseller');
                $extension .= '<orgext:update xmlns:orgext="' . self::ORGEXT . '"><orgext:' . $action . '>'
                    . '<orgext:id role="reseller">' . $id . '</orgext:id></orgext:' . $action . '></orgext:update>';
            }
            if ($extension === '') {
                throw new EppException('No DNS Belgium domain changes supplied.');
            }
            return self::result($this->request('update', 'domain', self::domainName($params), $extension));
        });
    }

    public function domainUpdateDNSSEC($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $cmd = $params['command'] ?? '';
            if (!in_array($cmd, ['add', 'rem', 'addrem'], true)) {
                throw new EppException('Expected DNSKEY command add, rem or addrem.');
            }
            $extension = self::groupChanges($params);
            $extension .= '<secDNS:update xmlns:secDNS="' . self::SECDNS . '">';
            if ($cmd !== 'add') {
                $extension .= '<secDNS:rem>' . self::keyRecord($params, 1) . '</secDNS:rem>';
            }
            if ($cmd !== 'rem') {
                if (!empty($params['add']['keygroup'])) {
                    throw new EppException('Cannot add DNSKEYs and keygroups together.');
                }
                $extension .= '<secDNS:add>' . self::keyRecord($params, $cmd === 'addrem' ? 2 : 1) . '</secDNS:add>';
            }
            $extension .= '</secDNS:update>';
            return self::result($this->request('update', 'domain', self::domainName($params), $extension));
        });
    }

    public function domainUpdateStatus($params = array())
    {
        if ($this->isLoggedIn && (($params['status'] ?? '') !== 'clientTransferProhibited'
            || !in_array($params['command'] ?? '', ['add', 'rem'], true))) {
            return ['error' => 'DNS Belgium only allows adding or removing clientTransferProhibited.'];
        }
        return parent::domainUpdateStatus($params);
    }

    public function domainUpdateContact($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = self::domainName($params);
            $type = $params['contacttype'] ?? '';
            if ($type === 'registrant') {
                $body .= '<domain:chg><domain:registrant>' . self::required($params, 'new_contactid')
                    . '</domain:registrant></domain:chg>';
            } else {
                if (!in_array($type, ['billing', 'tech', 'onsite'], true)) {
                    throw new EppException('Invalid DNS Belgium contact role.');
                }
                if (!isset($params['new_contactid']) && !isset($params['old_contactid'])) {
                    throw new EppException('No contact changes supplied.');
                }
                foreach (['add' => 'new_contactid', 'rem' => 'old_contactid'] as $action => $key) {
                    if (isset($params[$key])) {
                        $body .= "<domain:$action>" . '<domain:contact type="' . $type . '">'
                            . self::required($params, $key) . "</domain:contact></domain:$action>";
                    }
                }
            }
            return self::result($this->request('update', 'domain', $body));
        });
    }

    public function domainTransfer($params = array())
    {
        return $this->runCommand(function () use ($params) {
            if (($params['op'] ?? '') !== 'request') {
                throw new EppException('DNS Belgium accepts transfer requests only.');
            }
            if (!in_array($params['years'] ?? 1, [1, '1'], true)) {
                throw new EppException('DNS Belgium transfers allow a one-year period only.');
            }
            if (isset($params['fromQuarantine']) && !is_bool($params['fromQuarantine'])) {
                throw new EppException('Expected a boolean fromQuarantine.');
            }
            $body = self::domainName($params) . '<domain:authInfo><domain:pw>'
                . self::required($params, 'authInfoPw') . '</domain:pw></domain:authInfo>';
            $ns = self::nameservers($params, true);
            $transfer = '<dnsbe:domain><dnsbe:registrant>' . self::required($params, 'registrant')
                . '</dnsbe:registrant>' . self::contacts($params, true) . $ns . self::groups($params) . '</dnsbe:domain>';
            if (($params['fromQuarantine'] ?? false) === true) {
                $transfer .= '<dnsbe:fromQuarantine>true</dnsbe:fromQuarantine>';
            }
            $extension = self::extension('transfer', $transfer);
            if (isset($params['pubKey_1'])) {
                $extension .= self::keys($params);
            }
            return self::result($this->request('transfer', 'domain', $body, $extension, 'request'));
        });
    }

    /** Ask DNS Belgium to send the code to the registrant. */
    public function domainRequestAuthCode(array $params): array
    {
        return $this->runCommand(function () use ($params) {
            $name = self::required($params, 'domainname');
            $url = isset($params['url']) ? '<dnsbe:url>' . self::required($params, 'url') . '</dnsbe:url>' : '';
            $id = self::escape($this->prefix . '-authcode-' . bin2hex(random_bytes(6)));
            $command = self::extension('command', "<dnsbe:requestAuthCode><dnsbe:domainName>$name</dnsbe:domainName>"
                . "$url</dnsbe:requestAuthCode><dnsbe:clTRID>$id</dnsbe:clTRID>");
            $xml = '<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><extension>' . $command . '</extension></epp>';
            return self::result($this->writeRequest($xml)->response);
        });
    }

    public function domainDelete($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $extension = '';
            if (isset($params['overwriteDeleteDate']) && !is_bool($params['overwriteDeleteDate'])) {
                throw new EppException('Expected a boolean overwriteDeleteDate.');
            }
            if (array_key_exists('deleteDate', $params) || !empty($params['overwriteDeleteDate'])) {
                $date = self::required($params, 'deleteDate');
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?Z$/D', $date, $m)
                    || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || strtotime($date) <= time()) {
                    throw new EppException('Expected a future UTC deleteDate ending in Z.');
                }
                $body = "<dnsbe:domain><dnsbe:deleteDate>$date</dnsbe:deleteDate>";
                if (($params['overwriteDeleteDate'] ?? false) === true) {
                    $body .= '<dnsbe:overwriteDeleteDate>true</dnsbe:overwriteDeleteDate>';
                }
                $extension = self::extension('delete', $body . '</dnsbe:domain>');
            }
            return self::result($this->request('delete', 'domain', self::domainName($params), $extension));
        });
    }

    /** Cancel a scheduled deletion before the domain enters quarantine. */
    public function domainUndelete(array $params): array
    {
        return $this->runCommand(fn () => self::result($this->request('undelete', 'domain', self::domainName($params))));
    }

    public function domainRestore($params = array())
    {
        return $this->runCommand(fn () => self::result($this->request('reactivate', 'domain', self::domainName($params))));
    }

    public function domainCheck($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $names = $params['domains'] ?? [];
            if (!is_array($names) || !$names) {
                throw new EppException('Expected a non-empty list of domains.');
            }
            $body = '';
            foreach ($names as $name) {
                $body .= '<domain:name>' . self::required(['domainname' => $name], 'domainname') . '</domain:name>';
            }
            // Version 2 has a lower registry rate limit. Keep it opt-in.
            $ext = ($params['checkV2'] ?? false) === true ? self::extension('check', '<dnsbe:domain version="2.0"/>') : '';
            $r = $this->request('check', 'domain', $body, $ext);
            $extra = [];
            if (isset($r->extension)) {
                $details = $r->extension->children(self::DNSBE)->ext->chkData->domain ?? null;
                foreach ($details->cd ?? [] as $cd) {
                    $key = strtolower((string)$cd->name);
                    if (isset($cd->availableDate)) {
                        $extra[$key]['availableDate'] = trim((string)$cd->availableDate);
                    }
                    foreach ($cd->status as $status) {
                        $extra[$key]['status'][] = (string)$status->attributes()->s;
                    }
                }
            }
            $domains = [];
            $data = $r->resData->children('urn:ietf:params:xml:ns:domain-1.0')->chkData;
            foreach ($data->cd as $cd) {
                $name = (string)$cd->name;
                $domains[] = ['name' => $name, 'avail' => in_array((string)$cd->name->attributes()->avail, ['true', '1'], true),
                    'reason' => (string)$cd->reason] + ($extra[strtolower($name)] ?? []);
            }
            return self::result($r) + ['domains' => $domains];
        });
    }

    public function pollReq()
    {
        return $this->runCommand(function () {
            $id = self::escape($this->prefix . '-poll-' . bin2hex(random_bytes(6)));
            $r = $this->writeRequest('<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><command><poll op="req"/>'
                . "<clTRID>$id</clTRID></command></epp>")->response;
            $out = self::result($r) + [
                'messages' => (int)($r->msgQ['count'] ?? 0), 'last_id' => (int)($r->msgQ['id'] ?? 0),
                'qDate' => (string)($r->msgQ->qDate ?? ''), 'last_msg' => (string)($r->msgQ->msg ?? ''),
            ];
            if (isset($r->resData)) {
                $event = $r->resData->children(self::DNSBE)->pollRes;
                foreach (['action', 'contact', 'domainname', 'date', 'returncode', 'type'] as $field) {
                    if (isset($event->$field)) {
                        $out['event'][$field] = (string)$event->$field;
                    }
                }
            }
            return $out;
        });
    }

    private function unsupported(string $operation): array
    {
        if (!$this->isLoggedIn) {
            return ['code' => 2002, 'msg' => 'Command use error'];
        }
        throw new EppException("$operation is not supported by DNS Belgium.");
    }

    public function hostCheck($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function hostInfo($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function hostCreate($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function hostUpdate($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function hostUpdateStatus($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function hostDelete($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function contactCheck($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function contactUpdateAuthinfo($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function contactUpdateStatus($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainUpdateAuthinfo($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainRenew($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function contactTransfer($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainCheckClaims($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainCheckFee($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainCreateClaims($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainCreateSunrise($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }

    public function domainReport($params = array())
    {
        return $this->unsupported(__FUNCTION__);
    }
}
