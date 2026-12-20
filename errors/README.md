# OqlOS Pay Error Runbooks

- `PLS-DNS-002` — Authoritative DNS on `apollo.ns.cloudflare.com` / `rita.ns.cloudflare.com` does not return `217.160.250.222` yet. Sync `oqlos.com` zone in Plesk (`cloudflaredns`).
- `OQL-PAY-503` — PSP keys missing or `pay.config.php` not provisioned under `/var/www/vhosts/oqlos.com/oqlos-pay-private/pay.config.php` (`0600`). Live PSP gateways fail closed; B2B Proforma (`bank_transfer`) remains explicit if configured.
- `OQL-PAY-401` — HMAC merchant authentication (`X-Oqlos-Pay-Merchant`, `X-Oqlos-Pay-Timestamp`, `X-Oqlos-Pay-Signature`) or PersonAuth session missing/expired.
