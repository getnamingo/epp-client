# Tembo EPP Client — Registry-specific parameters

Use this guide to build the PHP arrays passed to Tembo. Start with the [common parameters](#common), then follow the profile link for additional keys, different array shapes and command restrictions. Key names are case-sensitive. For example, Latvia uses `vatNr`, Serbia uses `vatNo` and Sweden uses `vatno`.

```php
use Pinga\Tembo\EppRegistryFactory;

$epp = EppRegistryFactory::create('RS');
```

Pass the exact registry code. An unknown code selects the generic client. A suffix such as `.rs` will therefore miss the `RS` driver.

## Registry index

The last column describes `nss` on domain creation. **Flat** means a list of hostname strings. **Records** means a list of arrays keyed by `hostName`. **Either** accepts either format. See [nameserver updates](#nameservers) before reusing a create payload. DS denotes `domainCreateDNSSEC()`.

| Profile | Registry | Fields or behaviour to check | Create nameservers |
| --- | --- | --- | --- |
| [`BE`](#be) | [Belgium · DNS Belgium](src/Registries/BeEpp.php) | Contact roles, groups, DNSKEYs and quarantine | Either |
| [`EE`](#ee) | [Estonia · Internet.ee](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/EeEpp.php) | Identity and supporting document | Records |
| [`EU`](#eu) | [European Union · EURid](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/EuEpp.php) | Contact category and natural person flag | Records |
| [`FI`](#fi) | [Finland · Traficom](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/FiEpp.php) | Role, identity and Finnish status | Records |
| [`FR`](#fr) | [France · AFNIC](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/FrEpp.php) | Split names and transfer contacts | Either |
| [`FRED`](#fred) | [Czechia and other FRED registries](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/FredEpp.php) | NSSET and admin handle | NSSET |
| [`GE`](#ge) | [Georgia · Caucasus Online](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/GeEpp.php) | Identification number | Records |
| [`GR`](#gr) | [Greece · FORTH-ICS](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/GrEpp.php) | Transfer registrant and deletion password | Either / flat for DS |
| [`HK`](#hk) | [Hong Kong · HKIRC](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/HkEpp.php) | Identity documents and contact categories | Flat |
| [`HR`](#hr) | [Croatia · CARNET](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/HrEpp.php) | Identity type and number | Records |
| [`IS`](#is) | [Iceland · ISNIC](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/IsEpp.php) | Contact SID and payment reference | Either |
| [`IT`](#it) | [Italy · Registro.it](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/ItEpp.php) | Publication consent, registrant data and trade | Records |
| [`LT`](#lt) | [Lithuania · DOMREG](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/LtEpp.php) | Role, organisation code and transfer type | Records |
| [`LV`](#lv) | [Latvia · NIC.LV](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/LvEpp.php) | VAT and registration numbers | Records |
| [`MX`](#mx) | [Mexico · NIC Mexico](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/MxEpp.php) | Login extensions | Either |
| [`NO`](#no) | [Norway · Norid](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/NoEpp.php) | Contact category and declarations | Flat |
| [`PL`](#pl) | [Poland · NASK](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/PlEpp.php) | Individual flag and HTTPS login | Flat |
| [`PT`](#pt) | [Portugal · DNS.PT](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/PtEpp.php) | VAT, validation and technical contact | Flat |
| [`RO`](#ro) | [Romania · RoTLD](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/RoEpp.php) | Person type and fiscal identifiers | Either / numbered |
| [`RS`](#rs) | [Serbia · RNIDS / RSreg](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/RsEpp.php) | Identity, privacy, approvals and DNSSEC | Either |
| [`SE`](#se) | [Sweden and .nu · IIS](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/SeEpp.php) | Organisation and VAT numbers | Flat |
| [`SI`](#si) | [Slovenia · ARNES](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/SiEpp.php) | Identity type and transfer operations | Either |
| [`SK`](#sk) | [Slovakia · SK-NIC](src/Registries/SkEpp.php) | Legal form, identifiers and auxiliary contacts | Flat |
| [`UA`](#ua) | [Ukraine · Hostmaster](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/UaEpp.php) | Delegation and restore support | Flat |
| [`VRSN`](#vrsn) | [Verisign](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/VrsnEpp.php) | Subproduct selection and contact limits | Flat |

[Generic EPP backends and DENIC](#generic) · [Command restrictions by driver](#limits)

<a id="common"></a>

## Common parameters

These are the conventions in [`Epp.php`](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Epp.php). The registry sections describe exceptions. A key read by PHP may be needed to populate a template even if the corresponding value is optional at the registry. Where a template reads a key directly, supply it explicitly. Use an empty string only where an empty value is valid.

### Connection and login

- For socket `connect()`, pass `host`, `port`, `tls`, `timeout`, `bind`, `bindip`, `verify_peer`, `verify_peer_name` and `allow_self_signed`. Certificate options include `local_cert`, `local_pk`, `passphrase` and `cafile`. Use `read_timeout` to set a separate socket read timeout in positive integer seconds.
- `GR`, `IT` and `PL` use HTTPS through cURL. Supply a full URL in `host`, plus `port` and `timeout`. Check `bind`, `bindip`, `verify_peer`, `verify_peer_name`, `cafile`, `local_cert`, `local_pk` and `passphrase` for your account. The separate socket `read_timeout` does not apply.
- `login()` uses `clID`, `pw` and `prefix`. Send `newpw` only for an intentional password change on a supporting profile.

### Contact creation and updates

```php
$contact = [
    'type' => 'int', 'id' => 'C-100',
    'firstname' => 'Ana', 'lastname' => 'Example', 'companyname' => '',
    'address1' => '10 Example Street', 'address2' => '', 'address3' => '',
    'city' => 'Sofia', 'state' => '', 'postcode' => '1000', 'country' => 'BG',
    'fullphonenumber' => '+359.21234567', 'email' => 'ana@example.net',
    'authInfoPw' => $contactPassword,
];
```

`contactCreate()` normally uses `type` for the postal form (`int` or `loc`). `address3` is optional. For generic `contactUpdate()`, supply `id` and the complete postal, phone and email fields. The generic update template does not change `authInfoPw`. Avoid sending blank placeholders for existing values you intend to keep. Several profiles use a registry-assigned ID, so retain the ID from the create response.

| Command | Parameters |
| --- | --- |
| `contactCheck()` | `contact` as a list of IDs |
| `contactInfo()`, `contactDelete()` | `contact` as a single ID. Info also accepts `authInfoPw`. |
| `contactUpdateAuthinfo()` | `contactid`, `authInfo` |
| `contactUpdateStatus()` | `contactid`, `command` (`add` or `rem`), `status` |
| `contactTransfer()` | `contactid`, `op` and, for a request, `authInfoPw` |

### Domain creation

```php
$domain = [
    'domainname' => 'example.test', 'period' => 1,
    'registrant' => 'C-100',
    'contacts' => ['admin' => 'C-101', 'tech' => 'C-102'],
    'nss' => ['ns1.example.net', 'ns2.example.net'],
    'authInfoPw' => $domainPassword,
];
```

`domainCreate()` uses years for `period`. The usual `contacts` map is **role to handle**. A separate `registrant` identifies the holder. Plain generic create also accepts `extensions`, an array of XML fragments. Use this only with a method that inserts the fragments. Registry overrides may construct their own extension block.

<a id="nameservers"></a>

### Nameserver formats and updates

```php
$flat = ['ns1.example.net', 'ns2.example.net'];
$records = [
    ['hostName' => 'ns1.example.test', 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1'],
    ['hostName' => 'ns2.example.net'],
];
```

Pass one format per list. Flat entries usually produce `hostObj`. Records produce `hostAttr` with optional glue. **Send the complete desired delegation** to `domainUpdateNS()`. A missing server can be removed.

- The generic updater and `FRED`, `IS`, `PL`, `SI`, `SK`, `UA` and `VRSN` use `domainname` with numbered keys (`ns1`, `ns2`, …) or a non-empty flat `nss` list. Numbered keys take precedence. To remove every server deliberately, supply `removeAllNameservers => true` without names. An unchanged set can return `1000` without an update.
- `EE`, `EU`, `FI`, `GE`, `HR`, `IT`, `LT` and `LV` use `domainname` and `nss` records for updates. Do not rely on the numbered-key safety check here. Validate the list before sending it, since an empty list may remove existing servers.
- See [DNS Belgium](#be), [RoTLD](#ro) and [RNIDS](#rs) for their own update rules. On [FRED](#fred), changing a nameserver set is a separate operation.

### DNSSEC, transfers and other commands

For `domainCreateDNSSEC()`, add `dnssec_records` (normally `1` or `2`) and one group of fields per DS record. For record 1 use `keyTag_1`, `alg_1`, `digestType_1` and `digest_1`. For record 2 repeat with `_2`. Use the actual DS values supplied by the DNS operator.

For `domainUpdateDNSSEC()`, pass `domainname` and `command`. Use `add` or `rem` with record 1. For a rollover with `addrem`, **record 1 is removed and record 2 is added**. Check [Serbia](#rs) for additional modes.

| Command | Common inputs |
| --- | --- |
| `domainCheck()` | `domains` as a list of domain names |
| `domainInfo()` | `domainname` and optional `authInfoPw` |
| `domainUpdateContact()` | `domainname`, `contacttype`, `new_contactid`. Include `old_contactid` for roles other than `registrant`. |
| `domainUpdateAuthinfo()` | `domainname`, `authInfo` |
| `domainUpdateStatus()` | `domainname`, `command` (`add` or `rem`), `status` |
| `domainTransfer()` | `domainname`, `op` (`request`, `query`, `approve`, `reject` or `cancel`). A generic request adds `years` and `authInfoPw`. |
| `domainRenew()` | `domainname`, `regperiod` in years |
| `domainDelete()`, `domainRestore()` | `domainname` |
| `hostCheck()`, `hostInfo()`, `hostDelete()` | `hostname` |
| `hostCreate()`, `hostUpdate()` | `hostname` plus `ipaddress` on create. Use `currentipaddress` to remove and `newipaddress` to add on update. |
| `hostUpdateStatus()` | `hostname`, `command` (`add` or `rem`), `status` |
| `pollReq()`, `pollAck()` | Request a message, then acknowledge its `msgID` after processing it. |
| `rawXml()` | `xml` containing the caller-supplied request |

### Fees, launch periods and restores

- **Fee checks.** On generic EPP, use `domainCheckFee()` with `domainname`, `command`, `currency`, `years` and `feeVersion` (`0.9` by default or `1.0`). Include the matching extension URI via `setLoginExtensions()` before login. Use `urn:ietf:params:xml:ns:fee-0.9` for version `0.9` or `urn:ietf:params:xml:ns:epp:fee-1.0` for `1.0`.
- **Fee acceptance.** Where the base method handles fees, pass `feeAmount` as a decimal string or list of decimal strings, `currency` as a three-letter uppercase code and the matching `feeVersion`. This applies to create variants, renewal, transfer requests and restore (`fee:update`). Use the entire `feeAmounts` list returned by the check when accepting multiple lines. Only acknowledge an amount you have approved. A driver override can omit fee handling.
- **Launch.** `domainCheckClaims()` takes `domainname`. Add `noticeID`, `notAfter` and `acceptedDate` for `domainCreateClaims()`. `domainCreateSunrise()` takes `encodedSignedMark` alongside domain and contact data.
- **Redemption.** After `domainRestore()`, use `domainReport()` where supported. For the shared report builder, pass `domainname`, `preData`, `postData`, `delTime`, `resTime`, `resReason`, `statements` (exactly two strings) and `other`. Use RFC 3339 timestamps or `DateTimeInterface` objects. Pass `false` for `other` to omit it. Supply the actual case details, because omitted values can produce example data.

## Registry profiles

Unless a section says otherwise, pass extra keys directly in the method’s parameter array. “Both creates” refers to `domainCreate()` and `domainCreateDNSSEC()`. The [command restrictions](#limits) table lists commands explicitly refused in the drivers.

<a id="be"></a>

### Belgium (.be) — DNS Belgium

Select `EppRegistryFactory::create('BE')`. Use the server assigned to your registrar account and TLS on port `33128`. Change your password through My registrations. The driver declines `newpw` on login. See [DNS Belgium EPP services](https://docs.dnsbelgium.be/be/epp/).

#### Contacts

- `contactCreate()` requires `beType` of `licensee` (registrant), `billing`, `tech` or `onsite`. Create separate contacts for separate roles. The driver sends postal type `loc`. Include `companyname` for billing and technical contacts. Supply `id` in the request and **store the returned `id`** because DNS Belgium assigns the handle.
- `lang` accepts `en` (default on create), `fr` or `nl`. `vat` is optional. The required create password element is sent empty. `disclose` accepts `0` or `1` and applies to the name, organisation, address, voice and email together.
- `contactUpdate()` takes `id` plus the fields to change, including `lang`, `vat` and `disclose`. Send the complete name when editing either name component. For an address change supply `address1`, `city`, `postcode` and `country`, plus any other street lines and state to keep. An explicit empty `companyname` sends an empty organisation. Registry policy limits changes to a licensee’s identity. The contact role is fixed.
- `contactInfo(['contact' => $id])` requests version 2.0. Look for `beType`, `lang`, `vat`, `onhold`, `verification`, `verificationtype`, `verificationurl` and `monitoringStatus` when present. Treat verification links as private.

```php
// Add these fields to the common contact array, then retain the returned handle.
$result = $epp->contactCreate(array_replace($contact, [
    'beType' => 'licensee', 'lang' => 'nl',
]));
```

#### Registration and delegation

- Both creates require `registrant`, exactly one `contacts['billing']` and at least one of `contacts['tech']` or `contacts['onsite']`. Each of the latter two accepts a handle or a list of up to five handles. `period` is one year. DNS Belgium disregards the create password and renews domains automatically.
- Use up to nine inline nameservers in `nss`. Strings and `hostName` records both produce `hostAttr`. Add `ipv4` or `ipv6` only for required glue. `domainUpdateNS()` accepts the full desired list or numbered names. An empty delegation requires `removeAllNameservers => true`. Group links are managed separately.
- `nsgroup` and `keygroup` accept an existing group name or a list. `domainCreateDNSSEC()` uses **DNSKEY public keys**. Supply `dnssec_records` (1–4, default 1), `alg_1`, `pubKey_1` and further numbered pairs as needed. `flags_1` and `protocol_1` default to the required `257` and `3`. Use plain `domainCreate()` to link a keygroup. A domain cannot combine a keygroup with individual keys.

```php
$result = $epp->domainCreate([
    'domainname' => 'example.be', 'registrant' => $licenseeId,
    'contacts' => ['billing' => $billingId, 'tech' => [$techId, $backupTechId]],
    'nss' => ['ns1.example.net', 'ns2.example.net'],
]);
```

#### Other commands

- `domainCheck()` uses the ordinary check by default. `checkV2 => true` requests additional `availableDate` or `status` data under each result and has a lower registry rate limit. `domainInfo()` requests version 2.0 and can return `nsgroup`, `keygroup`, `keyData`, `reseller`, `quarantined`, `onhold`, `deletionDate`, `availableDate` and `nameserversOverridden`.
- `domainUpdateContact()` accepts `billing`, `tech`, `onsite` or `registrant` as `contacttype`. Use `new_contactid` to add, `old_contactid` to remove, or both to replace a role. A registrant change uses `new_contactid` and is subject to registry restrictions. For an ownership transfer use `domainTransfer()`. The only writable lock is `clientTransferProhibited`.
- `domainUpdateExtension()` accepts `domainname` and `add` or `rem` maps containing `nsgroup` or `keygroup`. To link, change or remove a reseller, pass `resellerAction` of `add`, `chg` or `rem`. Supply `reseller` for `add` and `chg`.
- `domainUpdateDNSSEC()` uses `command` of `add`, `rem` or `addrem`. The last removes DNSKEY 1 and adds DNSKEY 2. Include group changes in the same call to switch between keys and a keygroup.
- `domainRequestAuthCode()` takes `domainname` and optional `url`. **This sends a message to the registrant.** `domainTransfer()` accepts `op => 'request'`, `authInfoPw`, `registrant` (a new handle or `#AUTO#`), the contact roles above and optional `nss`, `nsgroup`, `keygroup` or numbered public keys. Set `fromQuarantine => true` for a transfer out of quarantine. If supplied, `years` must be 1.
- `domainDelete()` without `deleteDate` requests immediate deletion. To schedule, supply a future UTC timestamp such as `2035-09-10T12:00:00Z`. Set `overwriteDeleteDate => true` to reschedule. `domainUndelete()` cancels a scheduled deletion. `domainRestore()` reactivates a quarantined domain. Both take `domainname`.
- `pollReq()` exposes registry details under `event` when present. Group and reseller object administration is separate from linking existing objects to a domain.

<a id="ee"></a>

### Estonia (.ee) — Internet.ee

- `contactCreate()` adds `ident_type` (identifier type), `ident_cc` (issuing country), `ident_id` (identifier) and `ident_pdf` (legal document). The driver XML-escapes the supplied document string. It does not open a file or encode its contents. Prepare the value in the registry’s required format.
- `contactUpdate()` takes `ident_pdf`. Both contact methods use only `address1` for the street. `contactDelete()` takes `contact` plus all four identity and document keys.
- `domainUpdateContact()` and `domainDelete()` also take `ident_pdf`. `domainTransfer()` reads `ident_pdf` before selecting the operation and sends it on request. The request reads `years` but omits the period from the XML.

<a id="eu"></a>

### European Union (.eu) — EURid

- `contactCreate()` takes `euType` for the contact category, for example `tech`. The driver fixes postal type to `loc` and language to `en`. An empty `companyname` marks a natural person. A populated company name sets `naturalPerson` to false.
- `contactUpdate()` uses `loc` and has no `euType` input.
- `domainCreate()` sends `registrant` and `contacts`. **The DNSSEC create template omits both.** Check this before provisioning a domain that requires contact references at creation.

<a id="fi"></a>

### Finland (.fi) — Traficom

- `contactCreate()` reads `role`, `type`, `isfinnish`, `registernumber`, `identity` and `birthDate` directly. Here `type` identifies the registry contact category. The postal form is fixed at `loc`. The driver also uses `email` for the legal email address.
- `contactUpdate()` uses `type` and `isfinnish`. The create-only identity, role and registration fields are absent from this update.
- Both creates use `registrant` without the separate `contacts` map. A `domainTransfer()` request takes `authInfoPw` without `years`.

<a id="fr"></a>

### France (.fr and other AFNIC zones) — AFNIC

- `contactCreate()` reads `type` but fixes postal information to `loc`. It sends `lastname` as `contact:name` and `firstname` separately as `frnic:firstName`. Keep the two name components separate.
- On a `domainTransfer()` request, supply top-level `admin` and `tech` along with `years` and `authInfoPw`. The driver fixes `keepDS` to `1` and **casts both handles to integers**. An alphanumeric handle can become `0` or lose characters. Check the generated values before requesting a transfer.

<a id="fred"></a>

### Czechia (.cz) and other FRED registries — FRED

- `contactCreate()` reads `type` and `authInfoPw`, but the contact XML omits these values. The contact update also ignores the supplied postal type.
- `domainCreate()` takes `domainname`, `period`, `registrant`, a top-level `admin` and `nsid` for the nameserver set. The template reads `authInfoPw` but omits it from the request. Use the NSSET ID in place of `nss`. A transfer request also omits the period even though it reads `years`.
- The host methods operate on **NSSETs**. For `hostCheck()`, `hostInfo()` and `hostDelete()`, `hostname` is the set ID. Info also accepts `authInfoPw`.
- `hostCreate()` takes `nsid`, `nstech`, `hostname`, `ipaddress`, `hostname2` and `ipaddress2`. `hostUpdate()` takes `nsid`, `oldhostname`, `newhostname`, `newipaddress`, `nstech_old` and `nstech_new`. Check which domains share the set before changing it. The numbered `domainUpdateNS()` method does not provide a native NSSET reassignment parameter.

```php
$epp->domainCreate([
    'domainname' => 'example.cz', 'period' => 1,
    'registrant' => 'REG-1', 'admin' => 'ADM-1',
    'nsid' => 'NSSET-1', 'authInfoPw' => $domainPassword,
]);
```

<a id="ge"></a>

### Georgia (.ge) — Caucasus Online

`contactCreate()` takes `nin` and sends it as `idNumber`. The ordinary `contactUpdate()` does not expose a change to that identifier. Use `nss` records for creation and delegation changes. The driver disables separate host commands, domain contact replacement and domain authInfo updates.

<a id="gr"></a>

### Greece (.gr, .ελ) — FORTH-ICS

- Use the HTTPS connection settings. `contactCreate()` and both domain creates send an empty password element. They do not consume `authInfoPw` for that element.
- `domainCreate()` uses the usual role-to-handle mapping. **`domainCreateDNSSEC()` reverses the mapping** and takes flat hostnames. The same reversal applies to the Italian DNSSEC create method.
- `domainTransfer()` adds a top-level `registrant` on request. `domainDelete()` uses the key `password`.

```php
// Greece and Italy
$plain['contacts'] = ['admin' => 'ADM-1', 'tech' => 'TECH-1'];
$withDS['contacts'] = ['ADM-1' => 'admin', 'TECH-1' => 'tech'];
```

A handle used for two roles cannot appear twice as the same PHP array key in the reversed map.

<a id="hk"></a>

### Hong Kong (.hk) — HKIRC

- `contactCreate()` adds `fax`, `surname`, `cttype`, `type_e`, `docType`, `docNum`, `docCC`, `industry` and `mobile`. Keep `firstname`, `lastname` and the postal `type` too. The extension uses `type_e` for its own type, `industry` for `industryType` and `mobile` for `mbNumber`.
- Create uses only `address1` for the street. It reads `id` but omits it from the create XML. Use the returned handle.
- `contactUpdate()` accepts `docType`, `docNum`, `docCC`, `industry` and `mobile` with the usual address fields. The extra create-only fields do not have equivalent update inputs.
- Plain `domainCreate()` fixes `cttype` to `O` and omits the caller’s `authInfoPw`. The DNSSEC variant reads `authInfoPw`.

<a id="hr"></a>

### Croatia (.hr) — CARNET

`contactCreate()` takes `nin_type` for `hr:type` and `nin` for `hr:in`. The ordinary contact update has no matching identity fields. Supply `nss` records on both domain creates and on `domainUpdateNS()`.

<a id="is"></a>

### Iceland (.is) — ISNIC

- `contactCreate()` adds `isType` and optional `contact_sid`. Keep the standard postal `type` separate.
- `contactUpdate()` adds `old_pw` to the usual fields including `id`. `contactUpdateAuthinfo()` uses `contactid`, `authInfo` and `old_pw`.
- Both creates and `domainRenew()` read `domain_card_id` and `domain_card_cvc`. Use the payment reference supplied for the account and keep payment values out of logs and examples. Renewals still take `regperiod`.
- The driver rejects `domainTransfer()`. Check the applicable registry update procedure for a change of holder or registrar.

<a id="it"></a>

### Italy (.it) — Registro.it

- Use HTTPS. `contactCreate()` adds `fax` and `consentForPublishing`. For a registrant, pass **all three** of `nationalityCode`, `entityType` and `regCode`. The driver emits the registrant block only if all three are non-empty.
- `contactUpdate()` reads `fax` and optionally `consentForPublishing`. Omitting consent or passing an empty string leaves its extension out. There are no matching update fields for the registrant block.
- Both creates take `nss` records. Use role-to-handle `contacts` for plain create and handle-to-role for DNSSEC create, as in the [Greek example](#gr).
- `domainTransfer()` reads `authInfoPw` for all operations and has no `years` input. For a transfer with a registrant change, supply `newRegistrant` and `newAuthInfo` together. The driver does not implement `domainRenew()`.

<a id="lt"></a>

### Lithuania (.lt) — DOMREG

- `contactCreate()` uses `role` and `orgcode`. It omits `id` and `authInfoPw`. `contactUpdate()` takes `id` and `orgcode`. Both use a single street field, `address1`.
- `hostCreate()` and `hostUpdate()` manage nameserver groups. Supply `hostname` as the group name and `ns` as a list of hostname strings. Only the first 13 entries are used.
- Both domain creates use `registrant` and a top-level `tech`. They omit the `contacts` map and `authInfoPw`. For the domain itself, use `nss` records, distinct from the host group’s `ns`.
- `domainInfo()` accepts lowercase **`authinfo`**. Pass `'request'` or boolean `true` to request a code, or `'cancel'` to cancel it. The response exposes `authInfoPw` and `authInfoValidUntil` when available.
- `domainTransfer()` accepts only `op => 'request'`. Supply `trType`, `registrant`, `tech` and, when needed, `authInfoPw`. There is no `years` parameter. Check `pollReq()` for an `event` array with `obType`, `object` and `notice`.

```php
$info = $epp->domainInfo(['domainname' => 'example.lt', 'authinfo' => 'request']);
```

<a id="lv"></a>

### Latvia (.lv) — NIC.LV

`contactCreate()` accepts optional `vatNr` and `regNr`. The generic contact update has no corresponding fields. Plain `domainCreate()` reads `period` but sends **one year**. The DNSSEC variant uses the supplied period. There is no `domainRenew()` implementation for this profile.

<a id="mx"></a>

### Mexico (.mx) — NIC Mexico

The profile advertises the `nicmx-msg-1.0` and `nicmx-res-1.0` extensions at login. Use the common contact and domain parameters. There are no additional Mexican identity, VAT or domain creation keys in this driver.

<a id="no"></a>

### Norway (.no) — Norid

- `contactCreate()` requires `no_contype` set to exactly `organization` or `role`. For `organization`, supply `companyid` as the organisation number. The template reads `vat` if supplied but has no corresponding XML element.
- The driver requests an automatic ID, uses `loc` and sends an empty password. It reads `id`, `type`, `state` and `authInfoPw` without using those values in the create XML. Keep the ID returned by the registry. The contact update does not expose `no_contype` or `companyid`.
- `hostCreate()` adds `contact` for the host’s contact handle. Supply it explicitly, as the XML always contains the contact slot.
- Both creates use `registrant`, a top-level `tech`, `reg_pers` (accepting person) and `reg_date` (acceptance date). The declaration version is fixed at `3.2`. The template reads `period` but omits the period element.
- A `domainTransfer()` request adds `trans_pers` and `trans_date` for the transfer declaration, version `2.0`. Use the name and date recorded for that specific acceptance.

<a id="pl"></a>

### Poland (.pl) — NASK

Use HTTPS. The profile’s `login()` does not read `newpw`. On contact creation, the driver fixes the postal type to `int` and derives `individual` from `companyname`. An empty company name gives `1`, otherwise `0`. No separate `individual` input is needed. Both creates use flat hostnames and emit a separate `domain:ns` wrapper per host. Use the numbered or flat nameserver updater.

<a id="pt"></a>

### Portugal (.pt) — DNS.PT

- `contactCreate()` takes `vat`, `validated` and `validatedDate`. Supply the actual VAT value where applicable. With empty `vat`, the template can retain an unresolved placeholder. `companyid` is read but has no corresponding XML field. The mobile number comes from `fullphonenumber`.
- `contactUpdate()` takes `validated` and `validatedDate` without a VAT change field. `contactInfo()` exposes `vat`, `mobile`, `validated` and `validatedDate`.
- Both creates take `registrant` and a top-level `tech`. The template fixes `autoRenew` and `Arbitration` to `true` and `ownerConf` to `false`. A transfer request sets `autoRenew` to `1`. `domainRenew()` reads `regperiod` but sends **one year**.

<a id="ro"></a>

### Romania (.ro) — RoTLD

- `contactCreate()` uses `person_type`, `cnp_fiscal_code` and `registration_number`. When `country` is `RO`, the fiscal code is required. Romanian commercial contacts (`c`) also require a registration number. If `person_type` is empty, the driver selects `c` for a populated `companyname` and `p` otherwise.
- Create requests an automatic ID, uses postal type `int` and falls back to `city` when `state` is empty. The generic `contactUpdate()` does not send the RoTLD-specific fields.

| `person_type` | Contact category |
| --- | --- |
| `p` | Private person |
| `ap` | Authorized person |
| `nc` | Non-commercial organization |
| `c` | Commercial |
| `gi` | Government institute |
| `pi` | Public institute |
| `o` | Other juridical |

For billing integrations, direct keys take precedence over these fallback names in `additionalfields`.

| Direct key | Fallback names in lookup order |
| --- | --- |
| `person_type` | `Registrant Type`, `Person Type` |
| `cnp_fiscal_code` | `CNPFiscalCode`, `CNP / Fiscal Code` |
| `registration_number` | `Registration Number` |

```php
$roContact = array_replace($contact, [
    'country' => 'RO', 'city' => 'București', 'companyname' => $legalName,
    'person_type' => 'c', 'cnp_fiscal_code' => $fiscalCode,
    'registration_number' => $registrationNumber,
]);
```

- Both creates take `registrant` without a `contacts` map and a `period` of 1–10 years. `authInfoPw` must be 6–40 characters from the driver’s allowed set, including uppercase, lowercase, a digit and a special character.
- Use up to six nameservers. Supply a flat `nss` list, a list of records or numbered keys such as `ns1` and `ns2`. Keep the format consistent. `domainUpdateNS()` rejects an empty delegation even with `removeAllNameservers`.
- `domainTransfer()` supports only `op => 'request'`. Pass the registrar-transfer authorization key in `authInfoPw`. Omit `years`.

<a id="rs"></a>

### Serbia (.rs) — RNIDS / RSreg

Select `EppRegistryFactory::create('RS')` with the usual Tembo TLS connection
and login parameters. Supply the certificate and key issued for your account.
The driver sends an explicit hello on `epp-test.rnids.rs` and expects a server
greeting elsewhere. Set `greetingMode` to `hello` or `unsolicited` in
`connect()` to override this. Use ASCII/Punycode domain and host names.

- `contactCreate()` uses the usual Tembo contact fields, including a required
  `fullphonenumber`. The optional RS fields for create and update are `ident`,
  `identDescription`, `identExpiry`, `isLegalEntity`, `identKind`
  (`personal_ID`, `personal_IDDocument`, `passport` or `other`) and `vatNo`.
  Pass them directly in the parameter array. Omit unchanged fields on update.
  On update, an omitted or null `companyname` leaves the organization unchanged.
  An empty string sends an empty `<contact:org>`.
- `domainCreate()` and `domainCreateDNSSEC()` require `registrant` and both
  `contacts['admin']` and `contacts['tech']`. Use `nss` with hostnames or
  records containing `hostName` and optional `ipv4`/`ipv6` glue. Use the same
  list for `domainUpdateNS()`. Empty delegation requires `removeAllNameservers => true`.
- Domain extension fields are `remark`, `isWhoisPrivacy`, `operationMode`
  (`normal` or `secure`), `notifyAdmin` and `dnsSec`. Use `domainUpdateExtension()`
  for a separate policy change. Check `domainInfo()` for pending approvals.
  Setting `dnsSec` alone does not provision DS records. Use the numbered DS
  fields and `domainUpdateDNSSEC()` with `add`, `rem`, `addrem`, `removeAll`
  or `replace` (remove all and add record 1).
- `domainTransfer()` accepts `authInfoPw` on approval as well as request.
  Domain lock changes use `clientUpdateProhibited`. The profile does not
  implement fee, launch, contact transfer or RGP commands.

```php
// After connecting and logging in with the RS profile:
$result = $epp->domainCreate([
    'domainname' => 'example.rs', 'period' => 1,
    'registrant' => 'REG-1', 'contacts' => ['admin' => 'ADM-1', 'tech' => 'TECH-1'],
    'nss' => ['ns1.example.net', 'ns2.example.net'],
    'operationMode' => 'normal', 'notifyAdmin' => true,
]);
```

#### Additional RS options

- Use the same profile for .срб with names converted to ASCII/Punycode. For contacts, send `id` and use `type` of `int` (default) or `loc`. Optional `fax`, `authInfoPw` and `disclose` are available on create and update. `disclose` accepts `0` or `1` and applies to the name, organisation, address, voice and email as a group.
- When changing a name, supply the complete desired name. Sending either name component rebuilds the combined name. When changing any part of the address, include at least `address1`, `city` and `country`.
- `contacts['billing']` is optional. The driver accepts one address or an array per glue family. `domainCreateDNSSEC()` defaults `dnssec_records` to `1` and reads numbered records up to the supplied positive count.
- `domainInfo()` can return `isDomainVerified`, `isWhoisPrivacyPaid`, `domainVerifiedOn`, `domainVerificationRequestExpiresOn` and `whoisPrivacyPaidUntil`. These are response fields. For `domainUpdateExtension()`, pass `domainname` and at least one of the writable policy fields above.

<a id="se"></a>

### Sweden (.se) and Niue (.nu) — IIS

`contactCreate()` adds `orgno` and `vatno`. Pass the identifier without a country prefix. The driver prepends the supplied `country` in brackets, for example `[SE]`, fixes the postal type to `loc` and omits the caller’s `authInfoPw`. The generic update does not change these identifiers. Both domain creates use only `registrant` for the holder, without the `contacts` map. `domainInfo()` does not take `authInfoPw` here.

<a id="si"></a>

### Slovenia (.si) — ARNES

`contactCreate()` adds `nin_type`. Unlike Croatia, there is no separate `nin` input in this method. The update has no `nin_type` field. Use `op` of `request` or `query` for `domainTransfer()`. Both creates accept either nameserver format, while the updater uses numbered keys or a flat list.

<a id="sk"></a>

### Slovakia (.sk) — SK-NIC

Select `EppRegistryFactory::create('SK')`. Use TLS on port `700` with `epp.ote.sk-nic.sk` for testing or `epp.sk-nic.sk` for production. See [SK-NIC EPP documentation](https://sk-nic.sk/en/epp-documentation/).

- `contactCreate()` requires `legalForm` and the usual postal fields, `fullphonenumber`, `email` and `authInfoPw`. For `PERS`, supply `firstname` and `lastname`. The optional `persIdent` is the date of birth in `YYYY-MM-DD` form. For `CORP` (including self-employed entrepreneurs), supply `companyname` as the legal name and `corpIdent` as the IČO or equivalent foreign registration number. Pass identifiers as strings to preserve leading zeroes.
- `contactInfo()` returns `legalForm`, `corpIdent` or `persIdent` when available. Identification is a create extension. `contactUpdate()` rejects changes to `corpIdent` and `persIdent`. For a corporate name update pass `legalForm => 'CORP'` and `companyname`. The hint determines how the name is formatted and cannot change the legal form. Supply the entire address block for an address change.
- On contact create or update, optional `fax` sets the fax number. `hideFields` is a list of `voice`, `fax` and/or `email` to withhold using disclosure flag `0`. Omit it to leave disclosure untouched on update. An explicit empty list sends the visibility reset described in the registry FAQ.
- Both domain creates use `registrant`, a role-to-handle `contacts` map, `authInfoPw`, optional `period` of 1–10 years and a flat list of existing host objects in `nss`. Use `hostCreate()` and `hostUpdate()` for glue. `domainUpdateNS()` uses the common numbered or flat list format.
- Optional `auxContacts` maps a registry-defined role to one handle or a list. For a separate delivery address, first create another contact. SK-NIC’s [example](https://sk-nic.sk/en/epp-documentation/) spells the role `delivery adress`. `domainUpdateExtension()` takes `domainname` and `rem` and/or `add` maps in that same format. `domainInfo()` returns lists under `auxContacts` by role.
- `domainCreateDNSSEC()` uses the common numbered DS fields and `dnssec_records` (default 1). `domainUpdateDNSSEC()` accepts `add`, `rem`, `addrem`, `removeAll` and `replace`. The last removes all DS records and adds record 1. Both DNSSEC methods accept `maxSigLife` in seconds. SK-NIC documents that this value has no effect on its signing policy.
- `domainTransfer()` supports `request`, `cancel`, `approve` and `reject`. A request requires `authInfoPw` and accepts optional `years` of 1–10. A pending transfer may return `1001` without transfer data. Check `domainInfo()['rgpStatus']` for `redemptionPeriod`. `domainRestore()` sends the RGP request. No separate restore report is needed.

```php
$result = $epp->contactCreate(array_replace($contact, [
    'legalForm' => 'CORP', 'companyname' => $legalName, 'corpIdent' => $ico,
    'type' => 'loc', 'hideFields' => ['voice', 'email'],
]));

// On an existing domain, replace the delivery contact.
$result = $epp->domainUpdateExtension([
    'domainname' => 'example.sk',
    'rem' => ['delivery adress' => $oldContact],
    'add' => ['delivery adress' => $newContact],
]);
```

<a id="ua"></a>

### Ukraine (.ua) — Hostmaster

Use the usual contact and domain keys. The profile adds no local contact or domain creation fields. Both creates use flat nameservers. For `domainUpdateNS()`, supply numbered keys or a flat `nss` list. The driver exposes restore without a separate `domainReport()` implementation.

<a id="vrsn"></a>

### Verisign — VRSN

- Both creates use `domainname`, `period`, flat `nss` and `authInfoPw`. The templates omit both `registrant` and `contacts`. There is no domain contact replacement command in this profile.
- The driver constructs the NameStore `subProduct` internally. Several domain commands derive it from the domain suffix, while `domainCheck()` and some host commands explicitly send `dotCOM`. There is no per-call `subProduct` override. Verify that the command selects the intended product before using another zone.

<a id="generic"></a>

## Generic EPP backends and DENIC

For an EPP service with no dedicated factory code, use `EppRegistryFactory::create('GENERIC')` to select the [generic driver](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/Registries/GenericEpp.php) through the factory default. Check the registry’s greeting and onboarding documentation for the supported object types and extensions.

The [project registry list](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/README.md) also names CentralNic, CoCCA, CORE/Knipp, Domicilium, DRS.UA, GoDaddy Registry, Google Nomulus, Hello Registry, Identity Digital, IT.COM, Namingo, NIC Chile, Regtons, RyCE, SIDN, SWITCH, Tucows Registry, ZADNA and ZDNS without separate factory codes. There are no additional per-provider PHP keys in the factory for these entries. Select a dedicated profile only when the service uses its protocol.

For DENIC’s .de RRI service, use [`Pinga\Tembo\RRIClient`](https://github.com/getnamingo/epp-client/blob/09cbe8475e668ac99f506f3c663db28d1dd487f0/src/RRIClient.php). `connect()` accepts `host`, `port`, `timeout` and optional `read_timeout`. Pass the connection and the RRI order string to `RRI_SendAndRead($conn, $order)`. It returns the response or `false`. Discard a failed stream and verify the outcome before repeating a change.

<a id="limits"></a>

## Command restrictions by driver

All 25 dedicated profiles explicitly decline `domainCheckFee()`, `domainCheckClaims()`, `domainCreateClaims()` and `domainCreateSunrise()`. The table lists **additional** command refusals. “Five host commands” means `hostCheck()`, `hostInfo()`, `hostCreate()`, `hostUpdate()` and `hostDelete()`. Operation-specific limits such as request-only transfers appear in the profiles above.

| Profiles | Additional commands declined by the driver |
| --- | --- |
| [`BE`](#be) | Five host commands, `hostUpdateStatus()`, `contactCheck()`, `contactUpdateAuthinfo()`, `contactUpdateStatus()`, `contactTransfer()`, `domainUpdateAuthinfo()`, `domainRenew()`, `domainReport()` |
| [`EE`](#ee), [`FI`](#fi) | `domainRestore()`, `domainReport()` |
| [`EU`](#eu) | Five host commands, `contactCheck()`, `domainRestore()`, `domainReport()` |
| [`FR`](#fr), [`HK`](#hk), [`MX`](#mx), [`PL`](#pl), [`PT`](#pt), [`SE`](#se) | No further explicit refusals identified |
| [`FRED`](#fred) | `domainUpdateStatus()`, `domainUpdateDNSSEC()`, `domainCreateDNSSEC()`, `domainRestore()`, `domainReport()` |
| [`GE`](#ge) | Five host commands, `domainUpdateContact()`, `domainUpdateAuthinfo()`, `domainRestore()`, `domainReport()` |
| [`GR`](#gr) | `domainUpdateStatus()`, `domainRestore()`, `domainReport()` |
| [`HR`](#hr) | Five host commands, `domainRestore()`, `domainReport()` |
| [`IS`](#is) | `contactCheck()`, `contactUpdateStatus()`, `contactDelete()`, `contactTransfer()`, `domainTransfer()` |
| [`IT`](#it) | Five host commands, `domainRenew()`, `domainReport()` |
| [`LT`](#lt) | `hostUpdateStatus()`, `contactCheck()`, `contactUpdateStatus()`, `contactTransfer()`, `domainUpdateStatus()`, `domainUpdateAuthinfo()`, `domainRestore()`, `domainReport()` |
| [`LV`](#lv) | `domainRenew()`, `domainRestore()`, `domainReport()` |
| [`NO`](#no) | `domainUpdateStatus()` |
| [`RO`](#ro) | `domainUpdateContact()`, `domainRestore()`, `domainReport()` |
| [`RS`](#rs) | `contactTransfer()`, `domainRestore()`, `domainReport()` |
| [`SI`](#si) | `hostUpdateStatus()`, `contactUpdateStatus()`, `contactTransfer()`, `domainReport()` |
| [`SK`](#sk) | `contactUpdateStatus()`, `contactTransfer()`, `domainReport()` |
| [`UA`](#ua) | `domainReport()` |
| [`VRSN`](#vrsn) | `contactCheck()`, `contactInfo()`, `contactCreate()`, `contactUpdate()`, `contactDelete()`, `domainUpdateContact()` |

A method inherited from the generic client can still be rejected by the registry. Before deploying a new mapping, check the request on the registry’s test service and read back the affected object. This is especially important for identity fields, nameserver replacement and explicit field clears.
