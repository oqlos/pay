<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Oqlos\Pay;

/**
 * Auth-gated HTML renderer for the dedicated OqlOS Payment Portal (pay.oqlos.com).
 */
final class PayRenderer
{
    public static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', ' ') . ' ' . $currency;
    }

    public static function renderLoginGate(string $sessionId = ''): string
    {
        $loginUrl = '/api.php?op=auth/login' . ($sessionId !== '' ? '&session=' . rawurlencode($sessionId) : '');
        $note = $sessionId !== ''
            ? 'Zaloguj się przez PersonAuth kontem użytym przy składaniu zamówienia, aby otworzyć bezpieczny checkout OqlOS.'
            : 'Portal płatności jest dostępny wyłącznie dla zalogowanych użytkowników PersonAuth (OTP e-mail + PKCE).';
        return self::shell(
            'OqlOS Pay — Wymagane logowanie',
            <<<HTML
    <div class="card" style="max-width:580px;margin:20px auto;">
      <div class="pill">PersonAuth Required &bull; HTTP 401 &bull; Tylko dla zalogowanych</div>
      <h1>Logowanie do bramki płatności</h1>
      <p class="sub">{$note}</p>
      <div class="actions">
        <a class="btn btn-primary" href="{$loginUrl}">Zaloguj się przez PersonAuth (OTP e-mail) &rarr;</a>
        <a class="btn btn-ghost" href="https://user.oqlos.com/">Panel klienta (user.oqlos.com)</a>
      </div>
    </div>
HTML
        );
    }

    public static function renderOverview(array $cfg, array $statuses, array $actor, array $mySessions, string $csrf): string
    {
        $rows = '';
        foreach ($statuses as $st) {
            $badgeCls = $st['enabled']
                ? ($st['mode'] === 'live' ? 'badge ok' : ($st['mode'] === 'sandbox' ? 'badge warn' : 'badge info'))
                : 'badge muted';
            $badgeTxt = $st['enabled']
                ? ($st['mode'] === 'live' ? 'LIVE GOTOWY' : ($st['mode'] === 'sandbox' ? 'SANDBOX TEST' : 'B2B / PROFORMA'))
                : 'NIE SKONFIGUROWANO';
            $rows .= '<tr>'
                . '<td><strong>' . self::h((string)$st['label']) . '</strong></td>'
                . '<td><span class="' . $badgeCls . '">' . self::h($badgeTxt) . '</span></td>'
                . '<td>' . self::h((string)$st['description']) . '</td>'
                . '</tr>';
        }
        $sessRows = '';
        foreach ($mySessions as $s) {
            $sid = self::h((string)$s['id']);
            $pname = self::h((string)$s['plan_name']);
            $gross = self::h(self::money((int)$s['gross_minor'], (string)$s['currency']));
            $st = self::h((string)$s['status']);
            $sessRows .= "<tr><td class=\"mono\">{$sid}</td><td>{$pname}</td><td>{$gross}</td><td><span class=\"badge info\">{$st}</span></td><td><a class=\"btn btn-ghost\" style=\"padding:5px 10px;font-size:0.82rem;\" href=\"/?session={$sid}\">Otwórz</a></td></tr>";
        }
        if ($sessRows === '') {
            $sessRows = '<tr><td colspan="5" style="color:var(--muted);">Brak sesji płatności dla tego konta. Wybierz pakiet na <a href="https://user.oqlos.com/">user.oqlos.com</a>.</td></tr>';
        }
        $email = self::h((string)$actor['email']);
        $plPreview = PayConfig::geoRouteFor('PL', 'payment', 'PLN');
        $euPreview = PayConfig::geoRouteFor('DE', 'subscription', 'EUR', 'DE123456789');
        $plOrder = self::h(implode(' → ', (array)$plPreview['provider_order']));
        $euOrder = self::h(implode(' → ', (array)$euPreview['provider_order']));

        return self::shell(
            'OqlOS Pay — Portal płatności B2B & Checkout',
            <<<HTML
    <div class="hero-box">
      <div class="pill">Zalogowany: {$email} &bull; HMAC-SHA256 &bull; Fail-Closed</div>
      <h1>Twoje płatności w <span class="acc">OqlOS Pay</span></h1>
      <p class="lead">Kanał płatności dostępny wyłącznie dla zalogowanych użytkowników PersonAuth. Płatności są powiązane bezpośrednio z panelem klienta <a href="https://user.oqlos.com/">user.oqlos.com</a>.</p>
      <div class="actions">
        <a class="btn btn-primary" href="https://user.oqlos.com/">Nowe zamówienie w user.oqlos.com &rarr;</a>
        <a class="btn btn-ghost" href="/api.php?op=openapi">OpenAPI 3.1</a>
        <button id="logoutBtn" class="btn btn-ghost" type="button">Wyloguj</button>
      </div>
    </div>

    <div class="card" style="margin-bottom:20px;">
      <h2>Moje sesje płatności</h2>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Sesja</th><th>Pakiet</th><th>Kwota brutto</th><th>Status</th><th>Akcja</th></tr></thead>
          <tbody>{$sessRows}</tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <h2>Geo-Routing operatorów i status bramek</h2>
      <p class="sub">PL (23% VAT): <span class="mono">{$plOrder}</span> &bull; EU B2B (VAT-UE 0%): <span class="mono">{$euOrder}</span></p>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Kanał płatności</th><th>Status</th><th>Opis</th></tr></thead>
          <tbody>{$rows}</tbody>
        </table>
      </div>
    </div>
    <script>
      document.getElementById('logoutBtn')?.addEventListener('click', async function () {
        await fetch('/api.php?op=auth/logout', { method: 'POST', headers: { 'X-Oqlos-Pay': '1', 'X-CSRF': '{$csrf}' } });
        window.location.href = '/';
      });
    </script>
HTML
        );
    }

    public static function renderCheckout(array $cfg, array $session, array $statuses, string $csrf): string
    {
        $sid = self::h((string)$session['id']);
        $extOrder = self::h((string)$session['external_order_id']);
        $planName = self::h((string)$session['plan_name']);
        $tenant = self::h((string)$session['tenant_slug']);
        $buyerName = self::h((string)$session['buyer_name']);
        $buyerEmail = self::h((string)$session['buyer_email']);
        $buyerNip = self::h((string)$session['buyer_nip']);
        $buyerCountry = self::h((string)$session['buyer_country']);
        $currency = (string)$session['currency'];
        $netStr = self::h(self::money((int)$session['amount_minor'], $currency));
        $vatStr = self::h(self::money((int)$session['vat_minor'], $currency));
        $grossStr = self::h(self::money((int)$session['gross_minor'], $currency));
        $status = (string)$session['status'];
        $returnUrl = self::h((string)$session['return_url']);
        $cancelUrl = self::h((string)$session['cancel_url']);
        $bankCfg = $cfg['providers']['bank_transfer'] ?? [];
        $iban = trim((string)($bankCfg['iban'] ?? ''));
        $bankName = trim((string)($bankCfg['bank_name'] ?? ''));
        $recipient = trim((string)($bankCfg['recipient'] ?? (string)$cfg['seller']['name']));
        $geo = json_decode((string)($session['geo_route_json'] ?? '{}'), true);
        if (!is_array($geo) || empty($geo['region'])) {
            $geo = PayConfig::geoRouteFor($buyerCountry ?: 'PL', (string)($session['mode'] ?? 'payment'), $currency, $buyerNip);
        }
        $geoSummary = self::h(($geo['region'] ?? 'PL') . ' • ' . ($geo['billing_entity']['legal_name'] ?? 'OqlOS PL') . ' • ' . implode(' → ', (array)($geo['provider_order'] ?? [])));

        if ($status === 'paid') {
            $isLive = ((int)$session['is_live']) === 1;
            $modeNote = $isLive
                ? '<span class="badge ok">PŁATNOŚĆ POTWIERDZONA (LIVE)</span>'
                : '<span class="badge warn">PŁATNOŚĆ TESTOWA (SANDBOX — BEZ OBCIĄŻENIA)</span>';
            $ref = self::h((string)$session['payment_reference']);
            $sha = self::h((string)$session['receipt_sha256']);
            $paidAt = self::h((string)$session['paid_at']);
            $body = <<<HTML
    <div class="card">
      {$modeNote}
      <h1 style="margin-top:12px;">Zamówienie opłacone: {$planName}</h1>
      <p class="sub">Zamówienie <span class="mono">{$extOrder}</span> &bull; Referencja <span class="mono">{$ref}</span> &bull; Data <span class="mono">{$paidAt}</span></p>
      <div class="summary-grid">
        <div><span>Nabywca</span><strong>{$buyerName}</strong></div>
        <div><span>Kwota brutto</span><strong>{$grossStr}</strong></div>
        <div><span>Geo-Routing</span><strong class="mono">{$geoSummary}</strong></div>
        <div><span>Skrót potwierdzenia SHA-256</span><strong class="mono">{$sha}</strong></div>
      </div>
      <div class="actions" style="margin-top:24px;">
        <a class="btn btn-primary" href="{$returnUrl}">Wróć do Panelu Klienta i odbierz licencję &rarr;</a>
      </div>
    </div>
HTML;
            return self::shell('Potwierdzenie płatności — OqlOS Pay', $body);
        }

        $transferBanner = '';
        if ($status === 'awaiting_transfer') {
            $ref = self::h((string)$session['payment_reference']);
            $ibanHtml = $iban !== '' ? '<span class="mono">' . self::h($iban) . '</span>' : '<em>Numer IBAN zostanie potwierdzony na fakturze proforma e-mailem</em>';
            $bankNameHtml = $bankName !== '' ? ' (' . self::h($bankName) . ')' : '';
            $transferBanner = <<<HTML
    <div class="notice info">
      <strong>Zarejestrowano płatność B2B / Proforma</strong> &bull; Tytuł przelewu: <span class="mono">{$ref}</span><br>
      Odbiorca: <strong>{$recipient}</strong>{$bankNameHtml}<br>
      Rachunek IBAN: {$ibanHtml} &bull; Kwota: <strong>{$grossStr}</strong>
      <div style="margin-top:12px;"><a class="btn btn-ghost" href="{$returnUrl}">Wróć do Moich zamówień &rarr;</a></div>
    </div>
HTML;
        }

        $methodsHtml = '';
        foreach ($statuses as $st) {
            $id = (string)$st['id'];
            $label = self::h((string)$st['label']);
            $desc = self::h((string)$st['description']);
            if (!$st['enabled']) {
                $methodsHtml .= <<<HTML
          <label class="method disabled">
            <input type="radio" name="provider" value="{$id}" disabled>
            <div>
              <strong>{$label}</strong>
              <span class="badge muted">NIE SKONFIGUROWANO</span>
              <p>{$desc}</p>
            </div>
          </label>
HTML;
                continue;
            }
            $checked = $id === 'bank_transfer' ? ' checked' : '';
            $tag = $st['mode'] === 'sandbox'
                ? '<span class="badge warn">SANDBOX TEST</span>'
                : ($st['mode'] === 'live' ? '<span class="badge ok">LIVE</span>' : '<span class="badge info">B2B PROFORMA</span>');
            $methodsHtml .= <<<HTML
          <label class="method">
            <input type="radio" name="provider" value="{$id}"{$checked}>
            <div>
              <strong>{$label}</strong> {$tag}
              <p>{$desc}</p>
            </div>
          </label>
HTML;
        }

        $tenantRow = $tenant !== '' ? '<div><span>Docelowy tenant</span><strong class="mono">' . $tenant . '</strong></div>' : '';
        $nipRow = $buyerNip !== '' ? '<div><span>NIP</span><strong class="mono">' . $buyerNip . '</strong></div>' : '';

        $body = <<<HTML
    {$transferBanner}
    <div class="grid-2">
      <div class="card">
        <div class="pill">Sesja płatności <span class="mono">{$sid}</span></div>
        <h1>Podsumowanie zamówienia</h1>
        <div class="summary-grid">
          <div><span>Pakiet</span><strong>{$planName}</strong></div>
          <div><span>Numer zamówienia</span><strong class="mono">{$extOrder}</strong></div>
          {$tenantRow}
          <div><span>Nabywca</span><strong>{$buyerName}</strong></div>
          <div><span>E-mail</span><strong>{$buyerEmail}</strong></div>
          {$nipRow}
          <div><span>Kraj rozliczeniowy</span><strong>{$buyerCountry}</strong></div>
          <div><span>Geo-Routing</span><strong class="mono">{$geoSummary}</strong></div>
          <div><span>Kwota netto</span><strong>{$netStr}</strong></div>
          <div><span>VAT</span><strong>{$vatStr}</strong></div>
          <div class="total"><span>Do zapłaty brutto</span><strong>{$grossStr}</strong></div>
        </div>
        <p class="sub" style="margin-top:16px;"><a href="{$cancelUrl}">Anuluj i wróć do user.oqlos.com</a></p>
      </div>

      <div class="card">
        <h2>Wybierz metodę płatności</h2>
        <form id="payForm" method="post" action="/api.php?op=checkout/start">
          <input type="hidden" name="_csrf" value="{$csrf}">
          <input type="hidden" name="session_id" value="{$sid}">
          <div class="methods">
            {$methodsHtml}
          </div>
          <div class="consents">
            <label><input type="checkbox" name="consent_terms" value="1" required> Akceptuję <a href="https://oqlos.com/legal/terms.html" target="_blank" rel="noopener">Regulamin (B2B/SLA)</a> oraz <a href="https://oqlos.com/legal/privacy.html" target="_blank" rel="noopener">Politykę prywatności</a>.</label>
            <label><input type="checkbox" name="consent_digital" value="1" required> Wyrażam zgodę na natychmiastowe dostarczenie poświadczenia i instrukcji wdrożenia po zaksięgowaniu płatności.</label>
          </div>
          <div id="payMsg" class="notice" style="display:none;"></div>
          <div class="actions" style="margin-top:18px;">
            <button type="submit" class="btn btn-primary" id="submitBtn">Zamawiam z obowiązkiem zapłaty</button>
          </div>
        </form>
      </div>
    </div>
    <script>
      (function () {
        var form = document.getElementById('payForm');
        var msg = document.getElementById('payMsg');
        var btn = document.getElementById('submitBtn');
        if (!form) return;
        form.addEventListener('submit', async function (ev) {
          ev.preventDefault();
          msg.style.display = 'none';
          btn.disabled = true;
          var fd = new FormData(form);
          var provider = fd.get('provider');
          var payload = {
            session_id: fd.get('session_id'),
            provider: provider,
            consent_terms: !!fd.get('consent_terms'),
            consent_digital: !!fd.get('consent_digital')
          };
          var endpoint = provider === 'sandbox' ? '/api.php?op=checkout/sandbox-complete' : '/api.php?op=checkout/start';
          try {
            var res = await fetch(endpoint, {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'X-Oqlos-Pay': '1',
                'X-CSRF': fd.get('_csrf')
              },
              body: JSON.stringify(payload)
            });
            var data = await res.json();
            if (!res.ok || !data.ok) {
              throw new Error(data.error || ('Błąd HTTP ' + res.status));
            }
            if (data.checkout_url) {
              window.location.href = data.checkout_url;
              return;
            }
            window.location.href = '/?session=' + encodeURIComponent(String(fd.get('session_id')));
          } catch (e) {
            msg.className = 'notice err';
            msg.textContent = e && e.message ? e.message : 'Nie udało się rozpocząć płatności.';
            msg.style.display = 'block';
            btn.disabled = false;
          }
        });
      })();
    </script>
HTML;
        return self::shell('OqlOS Pay — Checkout ' . $extOrder, $body);
    }

    private static function shell(string $title, string $body): string
    {
        $t = self::h($title);
        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{$t}</title>
  <style>
    :root {
      --bg:#060a13; --surface:#0d1424; --line:#1e293b; --text:#e2e8f0;
      --muted:#94a3b8; --acc:#38bdf8; --ok:#22c55e; --warn:#f59e0b; --err:#ef4444;
    }
    * { box-sizing:border-box; }
    body { margin:0; font-family:ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,sans-serif; background:var(--bg); color:var(--text); line-height:1.55; }
    a { color:var(--acc); text-decoration:none; }
    a:hover { text-decoration:underline; }
    .topbar { border-bottom:1px solid var(--line); background:rgba(13,20,36,.92); padding:14px 20px; display:flex; align-items:center; justify-content:space-between; }
    .brand { font-weight:700; letter-spacing:.02em; color:#f8fafc; }
    .nav { display:flex; gap:18px; font-size:.92rem; }
    .wrap { max-width:1080px; margin:28px auto; padding:0 18px 64px; }
    .hero-box, .card { background:var(--surface); border:1px solid var(--line); border-radius:14px; padding:24px; }
    .hero-box { margin-bottom:20px; }
    h1 { margin:8px 0 12px; font-size:1.65rem; }
    h2 { margin:0 0 14px; font-size:1.2rem; }
    .sub, .lead { color:var(--muted); margin:0 0 12px; }
    .acc { color:var(--acc); }
    .pill { display:inline-block; font-size:.78rem; padding:4px 10px; border-radius:999px; background:#0f172a; border:1px solid var(--line); color:var(--acc); }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:.88em; }
    .actions { display:flex; gap:12px; flex-wrap:wrap; margin-top:16px; }
    .btn { display:inline-block; border:1px solid var(--line); border-radius:10px; padding:10px 16px; font-weight:600; cursor:pointer; font-size:.94rem; }
    .btn-primary { background:var(--acc); border-color:var(--acc); color:#04101c; }
    .btn-ghost { background:transparent; color:var(--text); }
    .grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:20px; }
    @media (max-width:860px) { .grid-2 { grid-template-columns:1fr; } }
    .summary-grid { display:grid; gap:10px; margin-top:14px; }
    .summary-grid > div { display:flex; justify-content:space-between; gap:12px; border-bottom:1px solid rgba(30,41,59,.7); padding-bottom:8px; }
    .summary-grid > div.total { border-bottom:0; font-size:1.08rem; padding-top:6px; color:#f8fafc; }
    .summary-grid span { color:var(--muted); }
    .methods { display:grid; gap:10px; margin-bottom:16px; }
    .method { display:flex; gap:12px; align-items:flex-start; border:1px solid var(--line); border-radius:10px; padding:12px; background:#0a101e; cursor:pointer; }
    .method.disabled { opacity:.52; cursor:not-allowed; }
    .method p { margin:4px 0 0; font-size:.86rem; color:var(--muted); }
    .consents { display:grid; gap:8px; font-size:.88rem; color:var(--muted); }
    .badge { display:inline-block; padding:2px 8px; border-radius:6px; font-size:.74rem; font-weight:700; }
    .badge.ok { background:rgba(34,197,94,.16); color:#86efac; }
    .badge.warn { background:rgba(245,158,11,.16); color:#fcd34d; }
    .badge.info { background:rgba(56,189,248,.16); color:#7dd3fc; }
    .badge.muted { background:rgba(148,163,184,.14); color:#cbd5e1; }
    .notice { border-radius:10px; padding:12px 14px; margin-top:12px; border:1px solid var(--line); }
    .notice.info { background:rgba(56,189,248,.1); border-color:rgba(56,189,248,.35); }
    .notice.err { background:rgba(239,68,68,.12); border-color:rgba(239,68,68,.4); color:#fecaca; }
    .table-wrap { overflow-x:auto; }
    table { width:100%; border-collapse:collapse; font-size:.9rem; }
    th, td { text-align:left; padding:10px 8px; border-bottom:1px solid var(--line); }
    th { color:var(--muted); font-weight:600; }
  </style>
</head>
<body>
  <header class="topbar">
    <a class="brand" href="/">OqlOS Pay</a>
    <nav class="nav">
      <a href="https://oqlos.com/">oqlos.com</a>
      <a href="https://user.oqlos.com/">Panel klienta</a>
      <a href="https://oqlos.com/legal/terms.html">Regulamin</a>
      <a href="https://oqlos.com/legal/privacy.html">Prywatność</a>
    </nav>
  </header>
  <main class="wrap">
    {$body}
  </main>
</body>
</html>
HTML;
    }
}
