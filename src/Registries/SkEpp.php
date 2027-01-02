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

/** SK-NIC (.sk). */
class SkEpp extends Epp
{
    private const IDENT = 'http://www.sk-nic.sk/xml/epp/sk-contact-ident-0.2';
    private const AUX = 'urn:ietf:params:xml:ns:auxcontact-0.1';
    private const SECDNS = 'urn:ietf:params:xml:ns:secDNS-1.1';
    private const RGP = 'urn:ietf:params:xml:ns:rgp-1.0';

    protected $loginExtensions = [self::IDENT, self::AUX, self::SECDNS, self::RGP];

    protected function maskSensitiveXml(string $xml): string
    {
        if (str_contains($xml, self::IDENT)) {
            return '[SK-NIC contact XML withheld]';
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
            throw new EppException("Missing required SK-NIC field: $key.");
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
            throw new EppException("Missing SK-NIC $object $verb result data.");
        }
        return $response;
    }

    private static function result(\SimpleXMLElement $response): array
    {
        return ['code' => (int)$response->result['code'], 'msg' => (string)$response->result->msg];
    }

    private static function identity(array $p): string
    {
        $form = $p['legalForm'] ?? '';
        if (!in_array($form, ['PERS', 'CORP'], true)) {
            throw new EppException('Expected legalForm PERS or CORP.');
        }
        $value = '';
        if ($form === 'CORP') {
            if (($p['persIdent'] ?? '') !== '') {
                throw new EppException('persIdent is for PERS contacts only.');
            }
            $value = '<skContactIdent:corpIdent>' . self::required($p, 'corpIdent') . '</skContactIdent:corpIdent>';
        } else {
            if (($p['corpIdent'] ?? '') !== '') {
                throw new EppException('corpIdent is for CORP contacts only.');
            }
            if (($p['persIdent'] ?? '') !== '') {
                $date = self::required($p, 'persIdent');
                if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                    throw new EppException('Expected persIdent in YYYY-MM-DD format.');
                }
                $value = "<skContactIdent:persIdent>$date</skContactIdent:persIdent>";
            }
        }
        return '<skContactIdent:create xmlns:skContactIdent="' . self::IDENT . '">'
            . "<skContactIdent:legalForm>$form</skContactIdent:legalForm>"
            . ($value === '' ? '' : "<skContactIdent:identValue>$value</skContactIdent:identValue>")
            . '</skContactIdent:create>';
    }

    private static function readIdentity(\SimpleXMLElement $r): array
    {
        $out = [];
        if (isset($r->extension)) {
            $data = $r->extension->children(self::IDENT)->infData;
            if (isset($data->legalForm)) {
                $out['legalForm'] = (string)$data->legalForm;
            }
            foreach (['corpIdent', 'persIdent'] as $field) {
                if (isset($data->identValue->$field)) {
                    $out[$field] = (string)$data->identValue->$field;
                }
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
        $corporate = ($p['legalForm'] ?? '') === 'CORP';
        if ($corporate && ($create || isset($p['companyname']))) {
            $postal .= '<contact:name>' . self::required($p, 'companyname') . '</contact:name>';
        } elseif ($corporate && (isset($p['firstname']) || isset($p['lastname']))) {
            throw new EppException('Supply companyname for the corporate contact name.');
        } elseif ($create || isset($p['firstname']) || isset($p['lastname'])) {
            $name = trim(self::escape($p['firstname'] ?? '') . ' ' . self::escape($p['lastname'] ?? ''));
            if ($name === '') {
                throw new EppException('Contact name is required.');
            }
            $postal .= '<contact:name>' . $name . '</contact:name>';
        }
        if (!$corporate && isset($p['companyname']) && (!$create || $p['companyname'] !== '')) {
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

        if ($create || isset($p['authInfoPw'])) {
            self::required($p, 'authInfoPw');
            $body .= self::auth('contact', $p);
        }
        if (isset($p['hideFields'])) {
            $fields = $p['hideFields'];
            if (!is_array($fields) || !array_is_list($fields)
                || array_filter($fields, static fn ($field) => !in_array($field, ['voice', 'fax', 'email'], true))) {
                throw new EppException('hideFields must list voice, fax or email.');
            }
            $body .= '<contact:disclose flag="0">';
            foreach (['voice', 'fax', 'email'] as $field) {
                if (in_array($field, $fields, true)) {
                    $body .= "<contact:$field/>";
                }
            }
            $body .= '</contact:disclose>';
        }
        return $body;
    }

    public function contactCreate($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<contact:id>' . self::required($params, 'id') . '</contact:id>' . self::contactFields($params, true);
            $r = $this->request('create', 'contact', $body, self::identity($params));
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
            // On update legalForm only selects how to format the postal name.
            if (isset($params['legalForm']) && !in_array($params['legalForm'], ['PERS', 'CORP'], true)) {
                throw new EppException('Expected legalForm PERS or CORP.');
            }
            if (isset($params['corpIdent']) || isset($params['persIdent'])) {
                throw new EppException('SK-NIC identity fields are create-only.');
            }
            $changes = self::contactFields($params, false);
            if ($changes === '') {
                throw new EppException('No contact changes supplied.');
            }
            return self::result($this->request('update', 'contact', $body . "<contact:chg>$changes</contact:chg>"));
        });
    }

    public function contactInfo($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $body = '<contact:id>' . self::required($params, 'contact') . '</contact:id>' . self::auth('contact', $params);
            $r = $this->request('info', 'contact', $body);
            $data = $r->resData->children('urn:ietf:params:xml:ns:contact-1.0')->infData;
            if (!isset($data->id)) {
                throw new EppException('Missing SK-NIC contact information.');
            }
            $out = self::result($r) + self::readIdentity($r) + ['status' => []];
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

    public function domainInfo($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $r = $this->request('info', 'domain', self::domainName($params) . self::auth('domain', $params));
            $data = $r->resData->children('urn:ietf:params:xml:ns:domain-1.0')->infData;
            if (!isset($data->name) || trim((string)$data->name) === '') {
                throw new EppException('Missing SK-NIC domain information.');
            }
            $out = self::result($r)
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
            foreach ($out['nss'] as $i => $entry) {
                $out['ns'][$i + 1] = $entry['hostName'];
            }
            if (isset($r->extension)) {
                $rgp = $r->extension->children(self::RGP)->infData;
                foreach ($rgp->rgpStatus ?? [] as $status) {
                    $out['rgpStatus'][] = (string)$status->attributes()->s;
                }
                $aux = $r->extension->children(self::AUX)->infData;
                foreach ($aux->contact ?? [] as $contact) {
                    $out['auxContacts'][(string)$contact->attributes()->type][] = (string)$contact;
                }
                $sec = $r->extension->children(self::SECDNS)->infData;
                foreach ($sec->dsData ?? [] as $ds) {
                    $out['dsData'][] = ['keyTag' => (int)$ds->keyTag, 'alg' => (int)$ds->alg,
                        'digestType' => (int)$ds->digestType, 'digest' => (string)$ds->digest];
                }
            }
            return $out;
        });
    }

    private static function auxContacts(array $contacts): string
    {
        $xml = '';
        foreach ($contacts as $type => $ids) {
            if (!is_string($type) || trim($type) === '' || $ids === null || $ids === []) {
                throw new EppException('Expected an auxiliary contact type and handle.');
            }
            foreach ((array)$ids as $id) {
                $xml .= '<auxcontact:contact type="' . self::escape($type) . '">'
                    . self::required(['id' => $id], 'id') . '</auxcontact:contact>';
            }
        }
        return $xml;
    }

    public function domainUpdateExtension(array $params): array
    {
        return $this->runCommand(function () use ($params) {
            $changes = '';
            foreach (['rem', 'add'] as $action) {
                $contacts = $params[$action] ?? [];
                if (!is_array($contacts)) {
                    throw new EppException('Expected auxiliary contact map.');
                }
                if ($contacts) {
                    $changes .= "<auxcontact:$action>" . self::auxContacts($contacts) . "</auxcontact:$action>";
                }
            }
            if ($changes === '') {
                throw new EppException('No auxiliary contact changes supplied.');
            }
            $extension = '<auxcontact:update xmlns:auxcontact="' . self::AUX . '">' . $changes . '</auxcontact:update>';
            return self::result($this->request('update', 'domain', self::domainName($params), $extension));
        });
    }

    private static function period($years): string
    {
        if ((!is_int($years) && !is_string($years)) || !preg_match('/^(?:[1-9]|10)$/D', (string)$years)) {
            throw new EppException('SK-NIC periods must be 1 to 10 years.');
        }
        return '<domain:period unit="y">' . $years . '</domain:period>';
    }

    private function registerDomain(array $params, bool $dnssec): array
    {
        return $this->runCommand(function () use ($params, $dnssec) {
            $body = self::domainName($params);
            if (isset($params['period'])) {
                $body .= self::period($params['period']);
            }
            $hosts = $params['nss'] ?? [];
            if (!is_array($hosts) || !array_is_list($hosts)) {
                throw new EppException('Expected a list of host object names.');
            }
            if ($hosts) {
                $body .= '<domain:ns>';
                foreach ($this->requestedHostNameservers(['nss' => $hosts]) as $host) {
                    $body .= '<domain:hostObj>' . self::escape($host) . '</domain:hostObj>';
                }
                $body .= '</domain:ns>';
            }
            $body .= '<domain:registrant>' . self::required($params, 'registrant') . '</domain:registrant>';
            $contacts = $params['contacts'] ?? [];
            if (!is_array($contacts)) {
                throw new EppException('Expected a contact map.');
            }
            foreach ($contacts as $role => $id) {
                if (!in_array($role, ['admin', 'tech', 'billing'], true)) {
                    throw new EppException('Invalid SK-NIC contact role.');
                }
                $body .= '<domain:contact type="' . $role . '">' . self::required($contacts, $role) . '</domain:contact>';
            }
            $body .= '<domain:authInfo><domain:pw>' . self::required($params, 'authInfoPw') . '</domain:pw></domain:authInfo>';
            $extension = '';
            $aux = $params['auxContacts'] ?? [];
            if (!is_array($aux)) {
                throw new EppException('Expected auxiliary contact map.');
            }
            if ($aux) {
                $extension = '<auxcontact:create xmlns:auxcontact="' . self::AUX . '">'
                    . self::auxContacts($aux) . '</auxcontact:create>';
            }
            if ($dnssec) {
                $count = filter_var($params['dnssec_records'] ?? 1, FILTER_VALIDATE_INT);
                if (!$count || $count < 1) {
                    throw new EppException('Supply at least one DS record.');
                }
                $extension .= '<secDNS:create xmlns:secDNS="' . self::SECDNS . '">';
                if (isset($params['maxSigLife'])) {
                    $extension .= '<secDNS:maxSigLife>' . self::required($params, 'maxSigLife') . '</secDNS:maxSigLife>';
                }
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

    private static function dsRecord(array $params, int $index): string
    {
        $xml = '<secDNS:dsData>';
        foreach (['keyTag', 'alg', 'digestType', 'digest'] as $key) {
            $xml .= "<secDNS:$key>" . self::required($params, $key . '_' . $index) . "</secDNS:$key>";
        }
        return $xml . '</secDNS:dsData>';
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
            if (isset($params['maxSigLife'])) {
                $ext .= '<secDNS:chg><secDNS:maxSigLife>' . self::required($params, 'maxSigLife')
                    . '</secDNS:maxSigLife></secDNS:chg>';
            }
            return self::result($this->request('update', 'domain', self::domainName($params), $ext . '</secDNS:update>'));
        });
    }

    public function domainTransfer($params = array())
    {
        return $this->runCommand(function () use ($params) {
            $op = $params['op'] ?? '';
            if (!in_array($op, ['request', 'approve', 'reject', 'cancel'], true)) {
                throw new EppException('Invalid transfer operation.');
            }
            $body = self::domainName($params);
            if ($op === 'request' && isset($params['years'])) {
                $body .= self::period($params['years']);
            }
            if ($op === 'request') {
                $body .= '<domain:authInfo><domain:pw>' . self::required($params, 'authInfoPw') . '</domain:pw></domain:authInfo>';
            }
            $r = $this->request('transfer', 'domain', $body, '', $op);
            $out = self::result($r);
            // A transfer can return 1001 with no trnData.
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

    private function unsupported(string $operation): array
    {
        if (!$this->isLoggedIn) {
            return ['code' => 2002, 'msg' => 'Command use error'];
        }
        throw new EppException("$operation is not supported by SK-NIC.");
    }

    public function contactUpdateStatus($params = array())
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
