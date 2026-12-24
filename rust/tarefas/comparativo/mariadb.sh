#!/bin/bash
# A mesma comparação de regras.sh, em MariaDB, que é o banco do staging e da produção.
#   testar-local alfa-teste/php:8.2 'bash rust/tarefas/comparativo/mariadb.sh'
set -euo pipefail
( apt-get update -q; DEBIAN_FRONTEND=noninteractive apt-get install -yq --no-install-recommends mariadb-server ) > /var/log/mariadb-apt 2>&1 || { tail -5 /var/log/mariadb-apt; exit 1; }
mkdir -p /run/mysqld; chown mysql /run/mysqld
mariadbd --user=mysql --innodb-flush-log-at-trx-commit=0 --innodb-doublewrite=0 --bind-address=127.0.0.1 --port=3306 > /var/log/mariadb 2>&1 &
for _ in $(seq 60); do mariadb-admin ping > /dev/null 2>&1 && break; sleep 0.5; done
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=teste DB_USERNAME=teste DB_PASSWORD; DB_PASSWORD=$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')
mariadb -e "CREATE DATABASE teste CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER teste@'%' IDENTIFIED BY '$DB_PASSWORD'; GRANT ALL ON *.* TO teste@'%'; SELECT version()" | tail -1
exec bash "$(dirname "$0")/regras.sh"
