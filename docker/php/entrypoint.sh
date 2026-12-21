#!/bin/sh
set -eu

cd /var/www/adis
mkdir -p storage/logs storage/sessions storage/cache storage/tmp

if [ ! -f .env ]; then
  echo "ADIS container requires /var/www/adis/.env (mount .env.compose)." >&2
  exit 1
fi

db_host=$(php -r '$config = require "config/config.php"; echo $config->get("database.host");')
ldap_host=$(php -r '$config = require "config/config.php"; echo $config->get("ldap.host");')

if [ "$db_host" != "mariadb" ] || [ "$ldap_host" != "samba" ]; then
  echo "ADIS container config must use DB_HOST=mariadb and LDAP_HOST=samba." >&2
  exit 1
fi

exec "$@"
