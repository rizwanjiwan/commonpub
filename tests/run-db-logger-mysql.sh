#!/usr/bin/env bash
# Run the logger against a new disposable MySQL server and synthetic certificates.
# Usage: bash tests/run-db-logger-mysql.sh [local|8.3|8.5]
# Returns nonzero on setup or assertion failure. The EXIT trap removes only this
# run's container, network, and temporary files; existing databases are never used.
set -euo pipefail

runtime="${1:-local}"
case "$runtime" in
    local|8.3|8.5) ;;
    *) echo 'Usage: bash tests/run-db-logger-mysql.sh [local|8.3|8.5]' >&2; exit 2 ;;
esac
repo_root="$(cd "$(dirname "$0")/.." && pwd)"
fixture_root="$(mktemp -d /tmp/commonpub-logger-ssl.XXXXXXXX)"
fixture_name="$(basename "$fixture_root" | tr '[:upper:].' '[:lower:]-')"
network_name="$fixture_name-network"

# Release only resources named for this run, even when PHP or Docker fails.
cleanup() {
    docker rm -f -v "$fixture_name" >/dev/null 2>&1 || true
    docker network rm "$network_name" >/dev/null 2>&1 || true
    rm -rf "$fixture_root"
}
trap cleanup EXIT

# Generate certificates from a local test CA. The server names 127.0.0.1 and
# logger-mysql; localhost./logger-mismatch deliberately fail identity verification.
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=Commonpub synthetic test CA' \
    -keyout "$fixture_root/ca-key.pem" -out "$fixture_root/ca.pem" >"$fixture_root/openssl.log" 2>&1
openssl req -newkey rsa:2048 -nodes -subj '/CN=logger-mysql' \
    -keyout "$fixture_root/server-key.pem" -out "$fixture_root/server.csr" >>"$fixture_root/openssl.log" 2>&1
cat >"$fixture_root/server.ext" <<'EOF'
basicConstraints=CA:FALSE
extendedKeyUsage=serverAuth
subjectAltName=DNS:logger-mysql,IP:127.0.0.1
EOF
openssl x509 -req -days 2 -in "$fixture_root/server.csr" -CA "$fixture_root/ca.pem" \
    -CAkey "$fixture_root/ca-key.pem" -CAcreateserial -extfile "$fixture_root/server.ext" \
    -out "$fixture_root/server-cert.pem" >>"$fixture_root/openssl.log" 2>&1
openssl req -newkey rsa:2048 -nodes -subj '/CN=Commonpub synthetic client' \
    -keyout "$fixture_root/client-key.pem" -out "$fixture_root/client.csr" >>"$fixture_root/openssl.log" 2>&1
printf '%s\n' 'basicConstraints=CA:FALSE' 'extendedKeyUsage=clientAuth' >"$fixture_root/client.ext"
openssl x509 -req -days 2 -in "$fixture_root/client.csr" -CA "$fixture_root/ca.pem" \
    -CAkey "$fixture_root/ca-key.pem" -CAcreateserial -extfile "$fixture_root/client.ext" \
    -out "$fixture_root/client-cert.pem" >>"$fixture_root/openssl.log" 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=Commonpub untrusted synthetic CA' \
    -keyout "$fixture_root/untrusted-ca-key.pem" -out "$fixture_root/untrusted-ca.pem" >>"$fixture_root/openssl.log" 2>&1
openssl req -newkey rsa:2048 -nodes -subj '/CN=Commonpub untrusted synthetic client' \
    -keyout "$fixture_root/untrusted-client-key.pem" -out "$fixture_root/untrusted-client.csr" >>"$fixture_root/openssl.log" 2>&1
openssl x509 -req -days 2 -in "$fixture_root/untrusted-client.csr" -CA "$fixture_root/untrusted-ca.pem" \
    -CAkey "$fixture_root/untrusted-ca-key.pem" -CAcreateserial -extfile "$fixture_root/client.ext" \
    -out "$fixture_root/untrusted-client-cert.pem" >>"$fixture_root/openssl.log" 2>&1

# Only disposable synthetic keys are made readable by the MySQL container user.
chmod 644 "$fixture_root"/*.pem
docker network create "$network_name" >/dev/null
docker run -d --name "$fixture_name" --network "$network_name" \
    --network-alias logger-mysql --network-alias logger-mismatch \
    -p 127.0.0.1::3306 \
    -e MYSQL_ROOT_PASSWORD=synthetic-root-password \
    -v "$fixture_root:/certs:ro" \
    -v "$repo_root/tests/mysql/init.sql:/docker-entrypoint-initdb.d/logger.sql:ro" \
    mysql:8.4 \
    --ssl-ca=/certs/ca.pem --ssl-cert=/certs/server-cert.pem --ssl-key=/certs/server-key.pem \
    --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci >/dev/null

# Poll only this new container. Port 3306 distinguishes the final server from
# MySQL's socket-only initialization server, after fixture accounts are created.
ready=false
for attempt in {1..60}; do
    if [ "$ready" = false ]; then
        if docker exec -e MYSQL_PWD=synthetic-root-password "$fixture_name" \
            mysql --protocol=SOCKET -u root \
            -Nse "SELECT COUNT(*) FROM mysql.user WHERE user='logger_tls' AND @@port=3306" 2>/dev/null | \
            rg -q '^1$'; then
            ready=true
        else
            sleep 1
        fi
    fi
done
if [ "$ready" = false ]; then
    docker logs "$fixture_name" >&2
    echo 'The isolated logger MySQL server did not become ready.' >&2
    exit 1
fi

if [ "$runtime" = local ]; then
    port="$(docker port "$fixture_name" 3306/tcp)"
    COMMONPUB_LOGGER_TEST_ISOLATED=true \
    COMMONPUB_LOGGER_TEST_HOST=127.0.0.1 \
    COMMONPUB_LOGGER_TEST_PORT="${port##*:}" \
    COMMONPUB_LOGGER_TEST_MISMATCH_HOST=localhost. \
    COMMONPUB_LOGGER_TEST_CERTS="$fixture_root" \
        php "$repo_root/tests/db_logger_mysql.php"
else
    image_name="commonpub-logger-tests-php:$runtime"
    docker build --build-arg "PHP_VERSION=$runtime" -t "$image_name" "$repo_root/tests/mysql"
    docker run --rm --network "$network_name" \
        -v "$repo_root:/app:ro" -v "$fixture_root:/certs:ro" \
        -e COMMONPUB_LOGGER_TEST_ISOLATED=true \
        -e COMMONPUB_LOGGER_TEST_HOST=logger-mysql \
        -e COMMONPUB_LOGGER_TEST_PORT=3306 \
        -e COMMONPUB_LOGGER_TEST_MISMATCH_HOST=logger-mismatch \
        -e COMMONPUB_LOGGER_TEST_CERTS=/certs \
        "$image_name" php tests/db_logger_mysql.php
fi
