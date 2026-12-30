# Changelog

## 2.3.3

- The HostinPK logo moved from the header to a new footer, with a short description and links to our services.

## 2.3.2

- Looks for updates every hour instead of every six hours, also while the page stays open, so the "Update Available" button appears by itself.

## 2.3.1

- Expiry dates of .pk domains checked against real PKNIC records: .pk, .com.pk, .net.pk, .org.pk, .edu.pk and .gov.pk.
- Support for .res.pk.

## 2.3.0

- New "Expired" label for domains whose registration has run out, also when their DNS still works.
- Reports show the expiry date of each domain, also in the CSV file.
- Domains that are not registered at all now say so.

## 2.2.0

- New "Update Available" button. It appears when GitHub has a newer version, shows what is new, and installs it after you confirm.
- New "Check for updates" link at the bottom of the page.

## 2.1.1

- The logo now sits to the left of the DNS Report title.

## 2.1.0

- New colors to match hostinpk.com, and the HostinPK logo with a link to the site.

## 2.0.0

- Rewritten for CWP API v2. The module no longer reads the CWP database.
- New design based on the CWP website.
- DNS is checked against public resolvers, in parallel, instead of through `gethostbyname()`.
- New AAAA, NS and MX records, Cloudflare detection, and warnings for partly wrong DNS.
- Checks run in steps with progress, and respect the API rate limit.
- Security: `downloadreport.php`, which served reports without a login, is gone. All actions need POST and a CSRF token. Reports and settings are stored in a root-only folder.
- Removed the updater that ran `git pull` as root from the browser. Update with `git pull && bash install.sh`.
- Removed Smarty and Bootstrap. The module has no dependencies.
