# DNS Report for CWP

An admin module for [Control Web Panel](https://control-webpanel.com/) that checks whether the domains on your server really point to it in public DNS.

## What it does

- Reads accounts, domains and server IPs through **CWP API v2**, with a read-only token
- Checks main domains, addon domains and subdomains
- Asks public DNS resolvers directly, so `/etc/hosts` and local zones cannot hide a problem
- Finds domains whose registration has expired
- Shows A, AAAA, NS and MX records, and recognises domains behind Cloudflare
- Checks in small steps with a progress bar, so servers with many accounts do not time out
- Saves reports that you can filter, search and download as CSV

| Status | Meaning |
|---|---|
| OK | Every A record points to the account's IP |
| Cloudflare | The domain is proxied by Cloudflare, so the origin is hidden |
| Warning | Points to another IP of this server, only partly to this server, or its IPv6 address points elsewhere |
| Problem | Does not exist, has no A record, or points to another server |
| Expired | The registration has run out. This outranks the other labels, because old DNS records can keep working for weeks |
| No answer | The DNS resolvers did not answer |

## Requirements

- CWP with API v2 (`/scripts/cwp_api2` exists). It is part of CWP Free and CWPpro.
- Outgoing UDP port 53 for DNS.
- Outgoing TCP ports 443 and 43 for expiry dates (RDAP and WHOIS).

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

When GitHub has a newer version, an **Update Available** button appears in DNS Report. Click it, read what is new, and confirm. The module looks for updates every hour, when you open the page and while it stays open; **Check for updates** at the bottom of the page looks right away.

The button needs a copy installed with `git clone`, as shown above. If the repository is private, git on the server also needs saved credentials for root.

To update from the shell instead:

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

## Expiry dates

The dates come from the public registries: RDAP where the domain ending supports it, WHOIS for the rest, such as `.pk`. For this the domain names are sent to those registries. Turn off **Find expired domains** on the check page if you do not want that.

- Dates are cached for up to seven days, and results other than "active" for six hours.
- Some registries limit requests or do not publish dates. The report then says "Expiry date not available", and the domain keeps its normal label.
- Registries such as `.com` add a year by themselves on the expiry date, even when the renewal was not paid. In that period the module also asks the registrar.

## Server behind NAT

CWP stores the private IP for each account, while DNS has the public one. Add the public IP under **Settings → Extra IP addresses**.

## Releasing a new version

Raise `VERSION` in `module/dnsreport/src/Config.php`, add an entry to `CHANGELOG.md`, and push to `main`. Servers offer the update only when `VERSION` is higher than the installed one.

Servers install whatever is on `main` as root, so protect the GitHub account with two-factor authentication.

## Development

```bash
php tests/run.php
php tests/expiry.php
php tests/updater.php   # as root, needs git
```

The first command starts a mock CWP API and a mock DNS server. The tests need PHP 7.2 or newer with curl, plus `openssl`.

## License

GPL-3.0. See [LICENSE](LICENSE).
