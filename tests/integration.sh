#!/usr/bin/env bash
# Runs tests/integration.php against a PowerDNS and a MariaDB in throwaway Docker containers.
set -euo pipefail
cd "$(dirname "$0")"
id="dnsmanager-test-$$"
trap 'docker rm -f "$id-pdns" "$id-db" >/dev/null 2>&1 || true' EXIT

docker run -d --name "$id-pdns" -p 127.0.0.1::8081 -e PDNS_AUTH_API_KEY=test "${PDNS_IMAGE:-powerdns/pdns-auth-50}" >/dev/null
docker run -d --name "$id-db" -p 127.0.0.1::3306 -e MARIADB_ROOT_PASSWORD=test -e MARIADB_DATABASE=whmcs "${DB_IMAGE:-mariadb:10.11}" >/dev/null
export PDNS_KEY=test
PDNS_URL="http://$(docker port "$id-pdns" 8081/tcp | head -1)"; export PDNS_URL
MYSQL_PORT="$(docker port "$id-db" 3306/tcp | head -1 | sed 's/.*://')"; export MYSQL_PORT

ready=
for _ in $(seq 60); do
    if curl -fsS -m 2 -H 'X-API-Key: test' "$PDNS_URL/api/v1/servers/localhost" >/dev/null 2>&1 \
        && docker exec "$id-db" mariadb -h127.0.0.1 -uroot -ptest whmcs -e 'SELECT 1' >/dev/null 2>&1; then
        ready=1
        break
    fi
    sleep 0.5
done
[ -n "$ready" ] || { echo "The containers did not start"; docker logs --tail 20 "$id-pdns"; docker logs --tail 20 "$id-db"; exit 1; }
php integration.php
