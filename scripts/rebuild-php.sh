#!/usr/bin/env bash
# Rebuild the Compose PHP image from the current tree and recreate only the php service.
# Volumes are kept. Do not use this script to reset MariaDB or Samba data.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ ! -f compose.yaml ]]; then
  echo "compose.yaml not found in ${ROOT}. Run this script from the project root." >&2
  exit 1
fi

if [[ ! -f .env.compose ]]; then
  echo ".env.compose is missing. Copy .env.compose.example to .env.compose and edit it." >&2
  exit 1
fi

DOCKER=()
if docker info >/dev/null 2>&1; then
  DOCKER=(docker)
elif command -v sudo >/dev/null 2>&1 && sudo -n docker info >/dev/null 2>&1; then
  DOCKER=(sudo docker)
else
  echo "Docker is not available. Start Docker, then retry. Use sudo docker if your user cannot access the Docker socket." >&2
  exit 1
fi

compose() {
  "${DOCKER[@]}" compose --env-file .env.compose "$@"
}

echo "Rebuilding the PHP service from ${ROOT}."
echo "Named volumes (MariaDB, Samba, logs) are kept."
# --no-deps keeps MariaDB and Samba running while only the PHP image is rebuilt.
compose up -d --build --no-deps php

echo
echo "Container status:"
compose ps

php_id="$(compose ps -q php || true)"
if [[ -z "${php_id}" ]]; then
  echo "PHP container is not running." >&2
  exit 1
fi

php_health=""
for _ in $(seq 1 36); do
  php_health="$("${DOCKER[@]}" inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "${php_id}")"
  if [[ "${php_health}" == "healthy" ]]; then
    break
  fi
  if [[ "${php_health}" == "unhealthy" || "${php_health}" == "exited" || "${php_health}" == "dead" ]]; then
    echo "PHP container health is ${php_health}." >&2
    compose ps
    exit 1
  fi
  sleep 5
done

echo
echo "PHP health: ${php_health}"
if [[ "${php_health}" != "healthy" ]]; then
  echo "PHP container did not become healthy." >&2
  exit 1
fi

http_port="8080"
port_line="$(grep -E '^ADIS_HTTP_PORT=' .env.compose | tail -n 1 || true)"
if [[ -n "${port_line}" ]]; then
  http_port="${port_line#ADIS_HTTP_PORT=}"
  http_port="${http_port%%[[:space:]]*}"
fi
echo "Dashboard: http://127.0.0.1:${http_port}/index.php"
echo "MariaDB schema and seed are not reapplied while the MariaDB volume exists."
