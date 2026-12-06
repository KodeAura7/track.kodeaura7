#!/bin/sh
# Wipes the LOCAL test database and reloads sql/schema.sql + one owner. Only touches the private test MySQL socket.
cd "$(dirname "$0")/.." && . tests/local-env.sh
S="mysql --no-defaults -uroot -S $KA7_TEST_SOCK"
$S -e "DROP DATABASE IF EXISTS tracker_test; CREATE DATABASE tracker_test CHARACTER SET utf8mb4" || exit 1
$S tracker_test < sql/schema.sql
H=$(php -r 'echo password_hash("OwnerPass123!", PASSWORD_DEFAULT);')
$S tracker_test -e "INSERT INTO users (role,name,email,password_hash,can_create_tasks) VALUES ('owner','Test Owner','owner@test.local','$H',1)"
: > "$KA7_MAIL_LOG"
echo "Test database reset."
