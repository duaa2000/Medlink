#!/usr/bin/env bash
# Idempotently provisions the medlink_test MySQL database and its dedicated
# user inside the project's Docker MySQL service, without ever touching the
# runtime `medlink` database.
#
# The PHPUnit suite (backend/phpunit.xml) expects a database named exactly
# `medlink_test`, owned by a user of the same name. Nothing in
# docker-compose.yaml provisions this automatically — it has only ever
# existed because someone created it by hand once, which is why it doesn't
# survive a fresh clone or a volume reset. This script makes that step
# reproducible and safe to re-run at any time.
#
# - The target database name is hardcoded, not a parameter — this script
#   can never be pointed at `medlink` by a bad argument.
# - Uses the MySQL root credentials already committed in docker-compose.yaml
#   (MYSQL_ROOT_PASSWORD: root) and the test user/password already declared
#   in backend/phpunit.xml (medlink_test / medlink_test). No new secrets are
#   introduced; override via environment variables if your local setup
#   differs.
# - Never prints a resolved password.
# - Never runs migrate:fresh, drops any database, or touches `medlink`.
#
# Usage: ./scripts/provision-test-database.sh

set -euo pipefail

# Hardcoded on purpose: this script provisions exactly one database and
# refuses to be parameterised into targeting anything else.
TEST_DATABASE="medlink_test"
TEST_USER="medlink_test"
MYSQL_SERVICE="mysql"

ROOT_PASSWORD="${MEDLINK_MYSQL_ROOT_PASSWORD:-root}"
TEST_DB_PASSWORD="${MEDLINK_TEST_DB_PASSWORD:-medlink_test}"

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$REPO_ROOT/backend/.env"
PHPUNIT_FILE="$REPO_ROOT/backend/phpunit.xml"

step() { echo "==> $1"; }

step "Target database is hardcoded to '$TEST_DATABASE' — no override accepted."

step "Ensuring Docker services are running (safe no-op if already up)..."
docker compose up -d

step "Waiting for MySQL to accept connections..."
ready=false
for _ in $(seq 1 30); do
    if docker compose exec -T "$MYSQL_SERVICE" mysqladmin ping -uroot -p"$ROOT_PASSWORD" --silent >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 2
done
if [ "$ready" != true ]; then
    echo "MySQL did not become ready in time." >&2
    exit 1
fi

step "Creating '$TEST_DATABASE' and its dedicated user if they do not already exist..."
docker compose exec -T "$MYSQL_SERVICE" mysql -uroot -p"$ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS \`$TEST_DATABASE\`;
CREATE USER IF NOT EXISTS '$TEST_USER'@'%' IDENTIFIED BY '$TEST_DB_PASSWORD';
GRANT ALL PRIVILEGES ON \`$TEST_DATABASE\`.* TO '$TEST_USER'@'%';
FLUSH PRIVILEGES;
SQL

step "Verifying isolation between runtime and test databases..."
runtime_db=""
if [ -f "$ENV_FILE" ]; then
    runtime_db="$(grep -m1 '^DB_DATABASE=' "$ENV_FILE" | cut -d'=' -f2-)"
fi

configured_test_db=""
if [ -f "$PHPUNIT_FILE" ]; then
    configured_test_db="$(grep -m1 'name="DB_DATABASE"' "$PHPUNIT_FILE" | sed -E 's/.*value="([^"]*)".*/\1/')"
fi

echo "Runtime database     (backend/.env):        ${runtime_db:-unknown}"
echo "Test database        (backend/phpunit.xml): ${configured_test_db:-unknown}"

if [ "$runtime_db" = "medlink" ] && [ "$configured_test_db" = "$TEST_DATABASE" ] && [ "$runtime_db" != "$configured_test_db" ]; then
    echo ""
    echo "medlink_test is provisioned and isolated from medlink. medlink was not modified."
else
    echo "WARNING: could not fully confirm isolation from the config files above — verify manually before trusting test runs." >&2
fi

echo "Done. No passwords were printed by this script."
