# DNS Report for CWP

An admin module for [Control Web Panel](https://control-webpanel.com/) that checks whether the domains on your server really point to it in public DNS.

## What it does

- Reads accounts, domains and server IPs through **CWP API v2**, with a read-only token
- Checks main domains, addon domains and subdomains
- Asks public DNS resolvers directly, so `/etc/hosts` and local zones cannot hide a problem
- Shows A, AAAA, NS and MX records, and recognises domains behind Cloudflare
- Checks in small steps with a progress bar, so servers with many accounts do not time out
- Saves reports that you can filter, search and download as CSV

| Status | Meaning |
|---|---|
| OK | Every A record points to the account's IP |
| Cloudflare | The domain is proxied by Cloudflare, so the origin is hidden |
| Warning | Points to another IP of this server, only partly to this server, or its IPv6 address points elsewhere |
| Problem | Does not exist, has no A record, or points to another server |
| No answer | The DNS resolvers did not answer |

## Requirements

- CWP with API v2 (`/scripts/cwp_api2` exists). It is part of CWP Free and CWPpro.
- Outgoing UDP port 53. CSF allows it by default.

Port 2304 does not have to be open in the firewall, because the module calls the API on the same server.

## Install

As root:

```bash
cd /usr/local/src
git clone https://github.com/jamshed-khan/cwp_dnsreport.git
cd cwp_dnsreport
bash install.sh
```

The installer creates an API token with `accounts:read`, `domains:read` and `server:read` that works only from `127.0.0.1` and is valid for one year. To create the token yourself, run `bash install.sh --no-token`, then:

1. In CWP, open **CWP Settings → API v2** and create a token with those three permissions and the allowed IP `127.0.0.1`.
2. Save it in **DNS Report → Settings** and click **Test connection**.

## Update

```bash
cd /usr/local/src/cwp_dnsreport
git pull
bash install.sh
```

Settings and reports are kept. Updating from 1.x also removes the old `downloadreport.php` and moves old reports to `/usr/local/cwp/.conf/dnsreport/old-reports`.

## Uninstall

```bash
bash uninstall.sh          # keeps settings and reports
bash uninstall.sh --purge  # deletes them too
```

## Server behind NAT

CWP stores the private IP for each account, while DNS has the public one. Add the public IP under **Settings → Extra IP addresses**.

## Development

```bash
php tests/run.php
```

The tests start a mock CWP API and a mock DNS server. They need PHP 7.2 or newer with curl, plus `openssl`.

## License

GPL-3.0. See [LICENSE](LICENSE).
