# Namingo EPP Client

An open-source PHP EPP client supporting 44 domain registry backends. Works with any PHP framework and is fully customizable.

[![StandWithUkraine](https://raw.githubusercontent.com/vshymanskyy/StandWithUkraine/main/badges/StandWithUkraine.svg)](https://github.com/vshymanskyy/StandWithUkraine/blob/main/docs/README.md)

[![SWUbanner](https://raw.githubusercontent.com/vshymanskyy/StandWithUkraine/main/banner2-direct.svg)](https://github.com/vshymanskyy/StandWithUkraine/blob/main/docs/README.md)

## Introduction  

**Namingo EPP** is an open-source PHP library and tool for working with EPP (Extensible Provisioning Protocol). It provides everything you need to connect to EPP servers, manage domains, and build custom integrations.  

- Works as both a **library** for developers and a **ready-to-use client**  
- Includes  **WHMCS**, **FOSSBilling**, **Loom**, **PNLCS** and **Blesta** registrar modules for easy automation  
- Supports EPP extensions and can be **extended to new backends** with minimal effort  
- Simple to integrate into any PHP project  

With Namingo EPP you can start small, customize as you go, and adapt it to the specific requirements of any domain registry.  

## Features

### Supported EPP Commands

| | domain | contact | host | session |
|----------|----------|----------|----------|----------|
| check | ✅ | ✅ | ✅ | login ✅ |
| checkClaims | ✅ | N/A | N/A | logout ✅ |
| checkFee | ✅ | N/A | N/A | poll ✅ |
| info | ✅ | ✅ | ✅ | hello ✅ |
| create | ✅ | ✅ | ✅ | keep-alive ✅ |
| createDNSSEC | ✅ | N/A | N/A | new password ✅ |
| createClaims | ✅ | N/A | N/A | |
| update | N/A | ✅ | ✅ | |
| updateNS | ✅ | N/A | N/A | |
| updateContact | ✅ | N/A | N/A | |
| updateAuthinfo | ✅ | ✅ | N/A | |
| updateStatus | ✅ | ✅ | ✅ | |
| updateDNSSEC | ✅ | N/A | N/A | |
| renew | ✅ | N/A | N/A | |
| delete | ✅ | ✅ | ✅ |  |
| transferRequest | ✅ | ✅ | N/A | |
| transferQuery | ✅ | ✅ | N/A | |
| transferApprove | ✅ | ✅ | N/A | |
| transferReject | ✅ | ✅ | N/A | |
| transferCancel | ✅ | ✅ | N/A | |
| rgp:restore | ✅ | N/A | N/A | |
| rgp:report | ✅ | N/A | N/A | |

### Supported Connection Types

| type | status |
|----------|----------|
| EPP over TLS/TCP | ✅ |
| EPP over HTTPS | ✅ |
| RPP | 🚧 |
| RRI | ✅ |
| TMCH | ✅ |
| REGRR | ❌ |

### Registry Support (44 backends and counting)

| Registry | TLDs | Extension | Status | TODO |
|----------|----------|----------|----------|----------|
| Generic RFC EPP | any | | ✅ | |
| AFNIC | .fr/others | FR | ✅ | |
| ARNES | .si | SI | ✅ | |
| CARNET | .hr | HR | ✅ | |
| Caucasus Online | .ge | GE | ✅ | |
| CentralNic | all | | ✅ | |
| CoCCA | all | | ✅ | |
| CORE/Knipp | all | | ✅ | |
| DENIC | .de | | ✅ | |
| Domicilium | .im | | ✅ | |
| DOMREG | .lt | LT | ✅ | |
| DRS.UA | all | | ✅ | |
| EURid | .eu | EU | ✅ | |
| FORTH-ICS | .gr, .ελ | GR | ✅ | |
| FRED | .cz/any | FRED | ✅ | domain update NS/DNSSEC |
| GoDaddy Registry | all | | ✅ | |
| Google Nomulus | all | | ✅ | |
| Hostmaster | .ua | UA | ✅ | |
| Identity Digital | all | | ✅ | |
| IIS | .se, .nu | SE | ✅ | |
| Internet.ee | .ee | EE | ✅ | |
| ISNIC | .is | IS | ✅ | |
| IT.COM | all | | ✅ | |
| Hello Registry | all | | ✅ | |
| HKIRC | .hk | HK | ✅ | |
| NASK | .pl | PL | ✅ | |
| Namingo | all | | ✅ | |
| NIC Chile | .cl | | ✅ | |
| NIC Mexico | .mx | MX | ✅ | |
| NIC.LV | .lv | LV | ✅ | |
| NORID | .no | NO | ✅ | |
| .PT | .pt | PT | ✅ | |
| Registro.it | .it | IT | ✅ | |
| Regtons | all | | ✅ | |
| RNIDS / RSreg | .rs | RS | Offline tested | Verify with RNIDS test account |
| RoTLD | .ro | RO | ✅ | |
| RyCE | all | | ✅ | |
| SIDN | all | | ✅ | |
| SWITCH | .ch, .li | | ✅ | |
| Traficom | .fi | FI | ✅ | |
| Tucows Registry | all | | ✅ | |
| Verisign | all | VRSN | ✅ | |
| ZADNA | .za |  | ✅ | |
| ZDNS | all |  | ✅ | |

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
  An empty string sends an empty `<contact:org>`. The [RNIDS test endpoint has
  retained the old value after returning 1000](https://github.com/oblakhost/rnids-rsreg-client-php/blob/8f1e837cfcc66d9ecad0cb4e0990e554881a720f/docs/registry-compatibility.md#contact-phone-requirement-and-clearing).
  Check `contactInfo(['contact' => $id])['org']` to confirm removal.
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

### Integration with billing systems

Would you like to see any registry added as a WHMCS/FOSSBilling/PNLCS/Blesta module? Or an EPP module for any other billing system? Simply create an [issue](https://github.com/getnamingo/epp-client/issues) in this project and let us know.

| Platform | TLDs | Project |
|----------|----------|----------|
| WHMCS EPP Registrar | any | [whmcs-epp-registrar](https://github.com/getnamingo/whmcs-epp-registrar) |
| FOSSBilling EPP Registrar | any | [fossbilling-epp-registrar](https://github.com/getnamingo/fossbilling-epp-registrar) |
| PNLCS EPP Registrar | any | [pnlcs-epp-registrar](https://github.com/getnamingo/pnlcs-epp-registrar) |
| FOSSBilling EPP Registrar | any | [blesta-epp-registrar](https://github.com/getnamingo/blesta-epp-registrar) |

## Installation

To begin, follow these steps for setting up the EPP Client. This installation process is optimized for a VPS running Ubuntu 22.04/24.04/26.04 or Debian 12/13.

### 1. Install PHP

```bash
apt update
apt install -y ca-certificates curl gnupg lsb-release ufw

curl -fsSL https://packages.sury.org/php/apt.gpg | gpg --dearmor -o /usr/share/keyrings/sury-php.gpg

echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" \
  > /etc/apt/sources.list.d/sury-php.list

apt update

apt install -y \
  composer git net-tools unzip wget whois \
  php8.5-bz2 php8.5-cli php8.5-common php8.5-curl \
  php8.5-gmp php8.5-intl php8.5-mbstring php8.5-xml
```

### 2. Install EPP Client Package

#### 2.1 Standalone (clone repository)

Clone the client and install dependencies:

```bash
git clone https://github.com/getnamingo/epp-client
cd epp-client
composer update
```

#### 2.2 Install in existing project (Composer)

If you want to use the client inside your own project:

```bash
composer require pinga/tembo
```

Then include Composer’s autoloader in your code:

```php
require_once __DIR__ . '/vendor/autoload.php';
```

### 3. Configure Access to the Registry

Edit the `examples/Connection.php` file to configure your registry access credentials (host, port, username, password, certificates, etc.).

If the registry requires SSL certificates and you don't have them, refer to the troubleshooting section for steps to generate `cert.pem` and `key.pem`.

### 4. Detailed Logging

The EPP Client supports full logging of raw XML commands and responses via a PSR-3 compatible logger. For detailed debugging (including `<command>` and `<response>` XML), we recommend using Monolog.

Run this in your project root:

```bash
composer require monolog/monolog
```

Check `examples/Connection.php` for details on how to enable logger. Make sure you have `use` statements for the selected package.

## Using the EPP Client

- You can use the commands provided in the `examples` directory to interact with the EPP server.

- Alternatively, include the `Connection.php` file in your project and build your custom application using the `EppClient` class and its functions.

### Extended EPP errors

Since v1.1.27, failed commands using the shared error handler can return an optional
`reason` alongside `code` and `error`. Direct callers of `writeRequest()` can read
`EppException::$reason`. This is a fixed diagnostic summary of nonempty
`extValue/reason` entries. Unknown reasons get a generic summary. Tembo withholds
response XML containing `extValue` from its built-in loggers. The original registry
message in `error` remains unfiltered and may contain sensitive data. This also
applies to the shared extended-error handling in the Greek, Italian and Polish
HTTP profiles.

### Acknowledging registry fees

For generic EPP commands, include the registry's advertised fee URI in
`setLoginExtensions()` alongside your other extensions before login. Use
`urn:ietf:params:xml:ns:epp:fee-1.0` for version `1.0` or
`urn:ietf:params:xml:ns:fee-0.9` for the default `0.9`.

After checking and approving the registry quote for the same domain, command
and period, pass the registry amounts without any retail markup.

```php
$params['feeVersion'] = '1.0'; // Match the domainCheckFee request
$params['currency'] = $quote['currency'];
$params['feeAmount'] = $quote['feeAmounts'];
$result = $epp->domainCreate($params);
```

`domainCheckFee()` returns all fee lines in `feeAmounts` and retains the first
in `feeAmount`. Supply a decimal string or a list of decimal strings. Omit
`feeAmount` for ordinary operations. Do not also supply raw fee XML.

The same parameters work for DNSSEC, claims and sunrise creates, renewals,
transfer requests and RGP restore requests (using `fee:update`). Registry
profiles overriding these methods may have their own extension handling.

### Timeouts

For socket-based EPP and RRI connections, `timeout` limits connecting. Add
`read_timeout` (a positive integer in seconds) to configure the stream timeout;
without it, PHP's `default_socket_timeout` applies. It is not a total command
deadline. The HTTP profiles use their existing cURL `timeout` setting.
After a broken frame or failed write the client closes its own connection;
reconnect and authenticate before sending more commands. Never automatically
retry a mutating command whose outcome is unknown. RRI callers supplying an
external stream must discard it if `RRI_SendAndRead()` returns `false`.

### Nameserver updates

For profiles taking host-object keys, `domainUpdateNS()` takes the new set as
`ns1`, `ns2`, ..., including multi-digit keys such as `ns10`. When no numbered
keys are present, the differential implementations also accept a nonempty flat
list such as `['nss' => ['ns1.example.net', 'ns2.example.net']]`. Numbered keys
take precedence when both formats are supplied. Nested `hostAttr` records are
not converted to host objects. The differential
implementations refuse an empty list unless `removeAllNameservers` is explicitly
`true` (and no nameservers are supplied). The registry must permit an empty
delegation. When nothing changes, they send no update and return code 1000.
Profiles using `nss` host attributes or registry-specific delegation procedures
retain their own input formats and limitations.

### Restore reports (RGP)

`domainReport()` takes the report data: `preData`, `postData`, `delTime` and
`resTime` (RFC 3339 strings or `DateTimeInterface`), `resReason`, `statements`
(two nonempty statements) and `other` (`false` leaves it out). Supplied dates
are validated and converted to UTC. Keys not given still fall back to the old
placeholder text for compatibility; pass actual report data to real registries.

## Troubleshooting

### EPP Server Access

If you're unsure whether your system can access the EPP server, you can test the connection using OpenSSL. Try one or both of the following commands:

1. Basic Connectivity Test:

```bash
openssl s_client -showcerts -connect epp.example.com:700
```

2. Test with Client Certificates:

```bash
openssl s_client -connect epp.example.com:700 -CAfile cacert.pem -cert cert.pem -key key.pem
```

Replace `epp.example.com` with your EPP server's hostname and adjust the paths to your certificate files (`cacert.pem`, `cert.pem`, and `key.pem`) as needed. These tests can help identify issues with SSL/TLS configurations or network connectivity.

### Generating an SSL Certificate and Key

If you do not have an SSL certificate and private key for secure communication with the registry, you can generate one using OpenSSL.

```bash
openssl genrsa -out key.pem 2048
openssl req -new -x509 -key key.pem -out cert.pem -days 365
```

**Note:** For production environments, it's recommended to use a certificate signed by a trusted Certificate Authority (CA) instead of a self-signed certificate.

### Need More Help?

If the steps above don’t resolve your issue, refer to the EPP Client logs (`/path/to/tembo/log`) to identify the specific problem.

## Running the Tests

The scripts in `tests/` run offline: no registry, PHPUnit or Composer packages are needed. Each prints its checks and exits non-zero on a failure.

```bash
php tests/commands.php    # every command of every registry backend against a fake registry
php tests/client.php      # factory, connect, framing, login options, logging, RRIClient
php tests/transport.php   # split, stalled, truncated and huge frames; escaping
php tests/error-code.php  # registry result codes in errors
php tests/fees.php        # fee extension
```

`tests/commands.php` takes backend class names to run only those, e.g. `php tests/commands.php EuEpp FiEpp`. `composer test` runs all of them.

### Integration tests

`tests/Integration/` runs the client against a real server over TLS: the [riftcell/epp-mock](https://hub.docker.com/r/riftcell/epp-mock) Docker image, a stateful EPP registry and DENIC RRI simulator with fault injection. The tests start one container per scenario, so they need Docker and PHPUnit:

```bash
composer install
vendor/bin/phpunit        # or: composer test:integration
```

They cover the session (TLS with and without a client certificate), the life of contacts, hosts and domains (transfers, poll, DNSSEC, RGP restore), responses and requests larger than one TLS record, injected faults (rejected or hanging logins, slow answers, disconnects, corrupt frames) and the RRI client. Set `EPP_MOCK_IMAGE` to test another image tag. Without Docker the tests are skipped.

## Benchmarking an EPP Server

To run tests against an EPP server using the Namingo EPP client, follow these steps:

### 1. Configure Your Connection

Edit the file `benchmark/Connection.php` - this file should contain the connection details for the server you want to test. It uses the same format as `examples/Connection.php`.

### 2. Run the Benchmark

From the root directory, run `php benchmark/Benchmark.php` - this will execute a series of domain check commands to test your server’s response and performance.

### 3. Customize the Benchmark

You can modify `benchmark/Benchmark.php` to:
- Add your own EPP commands
- Change the number of requests
- Adjust the test logic

Use this script as a starting point to test and tune your EPP server setup.

## Support

Your feedback and inquiries are invaluable to Namingo's evolutionary journey. If you need support, have questions, or want to contribute your thoughts:

- **Email**: Feel free to reach out directly at [help@namingo.org](mailto:help@namingo.org).

- **Discord**: Or chat with us on our [Discord](https://discord.gg/97R9VCrWgc) channel.
  
- **GitHub Issues**: For bug reports or feature requests, please use the [Issues](https://github.com/getnamingo/epp-client/issues) section of our GitHub repository.

We appreciate your involvement and patience as Namingo continues to grow and adapt.

## Support This Project

If you find Namingo EPP Client useful, consider donating:

- [Donate via Stripe](https://donate.stripe.com/7sI2aI4jV3Offn28ww)
- BTC: `bc1q9jhxjlnzv0x4wzxfp8xzc6w289ewggtds54uqa`
- ETH: `0x330c1b148368EE4B8756B176f1766d52132f0Ea8`

## Licensing

Namingo EPP Client is licensed under the MIT License.
