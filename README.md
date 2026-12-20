# oqlos/pay — OqlOS Payment Portal (`pay.oqlos.com`)

Provider-neutral hosted checkout & B2B payment gateway portal for the OqlOS ecosystem (`https://pay.oqlos.com/`).

## Architecture

- **Merchant API (`/api.php`)**:
  - `POST ?op=sessions/create` — authenticated with `X-Oqlos-Pay-Merchant` + `X-Oqlos-Pay-Timestamp` + `X-Oqlos-Pay-Signature` (`HMAC-SHA256(ts + "." + raw_body, secret)`).
  - `GET ?op=sessions/status&session=...` — signed merchant status lookup.
  - `POST ?op=checkout/start` — initiates Stripe / Przelewy24 / PayU / Tpay (fail-closed if unconfigured) or registers B2B Proforma bank transfer (`OQL-...`).
  - `POST ?op=checkout/sandbox-complete` — test-only settlement when `providers.sandbox.enabled === true`.
  - `POST ?op=webhook/stripe`, `POST ?op=webhook/przelewy24` — verified PSP webhook ingestion, signed outbox dispatch (`X-Oqlos-Pay-Event`, `X-Oqlos-Pay-Timestamp`, `X-Oqlos-Pay-Signature`) back to `user.oqlos.com`.
- **PersonAuth gate (`/`)**: Buyers authenticate via `https://personauth.com` (`pay-oqlos-com`, PKCE S256) to inspect sessions or select payment methods.
- **SQLite WAL storage**: `checkout_sessions`, `payment_events`, and `outbox_deliveries` stored under `/var/www/vhosts/oqlos.com/oqlos-pay-private/pay.sqlite`.

## Commands

```bash
make validate
make test
make publish
make check
```
