# oqlos/pay Agent Guide

- Repository role: Hosted checkout & B2B payment gateway portal for `https://pay.oqlos.com/`.
- Upstream architecture: `user.oqlos.com` (`oqlos/user`) creates checkout sessions via HMAC-SHA256 (`X-Oqlos-Pay-Timestamp`, `X-Oqlos-Pay-Signature`) and receives signed `payment.paid` webhooks using the exact same HMAC header contract.
- Security rules:
  - NEVER commit `pay.config.php`, `*.sqlite`, or any PSP / HMAC secrets.
  - NEVER auto-complete sandbox payments in production unless `providers.sandbox.enabled` is explicitly `true` in `pay.config.php`.
  - Portal UI requires PersonAuth (`pay-oqlos-com`, OIDC + PKCE S256) and emits strict CSP + security headers.
- Plesk deployment target: `/var/www/vhosts/oqlos.com/pay.oqlos.com` + `oqlos-pay-app/lib` + `oqlos-pay-private/pay.config.php` (`0600`).
- Verification before commit:
  - `make validate`
  - `make test`
  - `wellman check`
