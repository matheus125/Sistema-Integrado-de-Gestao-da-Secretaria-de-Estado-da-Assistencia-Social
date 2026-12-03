#!/usr/bin/env bash

set -euo pipefail

project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
database_file="${SIGES_E2E_DB:-/tmp/siges-playwright-8010.sqlite}"
server_pid=""

database_name="$(basename "${database_file}")"
if [[ "${database_file}" != /tmp/siges-playwright-*.sqlite ]]; then
  echo "Caminho de banco E2E recusado: ${database_file}" >&2
  exit 1
fi

rm -f -- "${database_file}"
touch "${database_file}"
chmod 600 "${database_file}"

cleanup() {
  if [[ -n "${server_pid}" ]] && kill -0 "${server_pid}" 2>/dev/null; then
    kill "${server_pid}" 2>/dev/null || true
    wait "${server_pid}" 2>/dev/null || true
  fi

  rm -f -- "${database_file}"
}

trap cleanup EXIT INT TERM

export APP_ENV=testing
export APP_DEBUG=false
export APP_KEY='base64:YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE='
export APP_URL='http://127.0.0.1:8010'
export FRONTEND_URL='http://127.0.0.1:9010'
export DB_CONNECTION=sqlite
export DB_DATABASE="${database_file}"
export CACHE_STORE=array
export QUEUE_CONNECTION=sync
export SESSION_DRIVER=array
export MAIL_MAILER=array
export LOG_CHANNEL=stderr
export WHATSAPP_BUSINESS_APP_SECRET='e2e-app-secret-not-used-outside-tests'
export WHATSAPP_BUSINESS_VERIFY_TOKEN='e2e-verify-token-with-at-least-32-characters'

cd "${project_dir}"
php artisan migrate:fresh --seed --seeder=Database\\Seeders\\E2ETestSeeder --force --no-interaction
php artisan serve --host=127.0.0.1 --port=8010 --no-reload &
server_pid=$!
wait "${server_pid}"
