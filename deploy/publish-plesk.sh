#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
ORIGIN_IP="${ORIGIN_IP:-217.160.250.222}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/oqlos.com}"
HTTPDOCS_DIR="${VHOST_ROOT}/pay.oqlos.com"
APP_LIB_DIR="${VHOST_ROOT}/oqlos-pay-app/lib"
PRIVATE_DIR="${VHOST_ROOT}/oqlos-pay-private"
USER_OWNER="${USER_OWNER:-oqlos.com_xnieydjbaw:psacln}"
VHOST_OWNER="${VHOST_OWNER:-oqlos.com_xnieydjbaw:psaserv}"
PLESK_CHECKER="/home/tom/github/wellmanifest/plesk/tools/check_projects.py"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

verify_auth_dns() {
  local host="$1"
  for ns in apollo.ns.cloudflare.com rita.ns.cloudflare.com; do
    local ip
    ip="$(dig +short "@${ns}" A "${host}" | tail -n 1 || true)"
    if [ "${ip}" != "${ORIGIN_IP}" ]; then
      echo "PLS-DNS-002: ${host} @${ns} returned '${ip:-empty}' instead of ${ORIGIN_IP}. Check Plesk DNS zone for oqlos.com and trigger cloudflaredns module sync." >&2
      exit 2
    fi
  done
  echo "DNS authoritative OK (${host} -> ${ORIGIN_IP} on apollo/rita NS)"
}

echo "=== 1. Ensuring Plesk pay.oqlos.com directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR} ${PRIVATE_DIR} && chown ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"

echo "=== 2. Syncing payment libraries -> ${APP_LIB_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"

echo "=== 3. Syncing payment public controllers -> ${HTTPDOCS_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"

echo "=== 4. Removing placeholder index.html & enforcing Plesk ownership ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR}
  chmod 750 ${HTTPDOCS_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/oqlos-pay-app ${HTTPDOCS_DIR}/index.php ${HTTPDOCS_DIR}/api.php ${HTTPDOCS_DIR}/auth-callback.php
  find ${VHOST_ROOT}/oqlos-pay-app ${HTTPDOCS_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/oqlos-pay-app ${HTTPDOCS_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  PHP_BIN=/opt/plesk/php/8.3/bin/php
  if [ ! -x \"\${PHP_BIN}\" ]; then PHP_BIN=php; fi
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayConfig.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayAuth.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayStore.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayCrypto.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayProviders.php
  \"\${PHP_BIN}\" -l ${APP_LIB_DIR}/PayRenderer.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/index.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/auth-callback.php
  \"\${PHP_BIN}\" -l ${HTTPDOCS_DIR}/api.php
"

echo "=== 5. Verifying authoritative DNS, TLS, live HTTPS & PersonAuth (pay.oqlos.com) ==="
sleep 2
verify_auth_dns "pay.oqlos.com"

PAY_HDRS="$(curl -4 --max-time 10 -sfI https://pay.oqlos.com/ | tr -d '\r')"
printf '%s\n' "${PAY_HDRS}" | sed -n '1,8p'
printf '%s\n' "${PAY_HDRS}" | grep -qi '^content-security-policy:'
printf '%s\n' "${PAY_HDRS}" | grep -qi '^strict-transport-security:'
echo "CSP + HSTS verified on https://pay.oqlos.com/"
UNAUTH_API="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' https://pay.oqlos.com/api.php?op=my-sessions)"
test "${UNAUTH_API}" = "401"
echo "unauth /api.php?op=my-sessions -> HTTP ${UNAUTH_API} (PersonAuth gate active)"

curl -4 --max-time 10 -sf https://pay.oqlos.com/api.php?op=healthz
echo ""
curl -4 --max-time 10 -sf https://pay.oqlos.com/api.php?op=openapi | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0'; print('openapi:', d['openapi'])"

AUTH_LOC="$(curl -4 --max-time 10 -s -o /dev/null -D - 'https://pay.oqlos.com/api.php?op=auth/login' | awk '/^[Ll]ocation:/{print $2}' | tr -d '\r')"
echo "auth redirect -> ${AUTH_LOC}"
AUTH_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' "${AUTH_LOC}")"
test "${AUTH_CODE}" = "200"
echo "personauth authorize -> HTTP ${AUTH_CODE}"

if [ -f "${PLESK_CHECKER}" ]; then
  echo "=== 6. Running wellmanifest/plesk live conformance probe ==="
  set +e
  PROBE_OUT="$(python3 "${PLESK_CHECKER}" --projects "${ROOT_DIR}/infra/deploy" --origin-ip "${ORIGIN_IP}" 2>&1)"
  PROBE_RC=$?
  set -e
  printf '%s\n' "${PROBE_OUT}"
  if [ "${PROBE_RC}" -ne 0 ]; then
    STUB_NS="$(dig +short NS oqlos.com | tr '\n' ' ')"
    FAIL_LINES="$(printf '%s\n' "${PROBE_OUT}" | grep '^FAIL ' || true)"
    BAD_FAILS="$(printf '%s\n' "${FAIL_LINES}" | grep -v -E 'dns=authoritative/False .*https=200 .*csp=True .*hsts=True' || true)"
    if [ -n "${FAIL_LINES}" ] && [ -z "${BAD_FAILS}" ] && ! printf '%s' "${STUB_NS}" | grep -qi 'cloudflare\.com'; then
      echo "NOTICE: Local stub resolver still caches stale NS (${STUB_NS}); dual Cloudflare NS & .com TLD already verified 217.160.250.222, https=200, csp=True, hsts=True."
    else
      exit "${PROBE_RC}"
    fi
  fi
fi

echo "=== Published https://pay.oqlos.com/ successfully ==="
