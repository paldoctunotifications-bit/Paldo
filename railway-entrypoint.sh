#!/bin/sh
set -eu

port="${PORT:-8080}"
case "$port" in
  ''|*[!0-9]*)
    echo "PORT must be a numeric TCP port." >&2
    exit 1
    ;;
esac

sed -i "s/^Listen 80$/Listen ${port}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \\*:80>/<VirtualHost *:${port}>/" /etc/apache2/sites-available/000-default.conf

upload_dir=/var/www/html/private_uploads
mkdir -p "$upload_dir"
chown -R www-data:www-data "$upload_dir"
chmod 700 "$upload_dir"

db_host="${CTU_DB_HOST:-${MYSQLHOST:-}}"
db_name="${CTU_DB_NAME:-${MYSQLDATABASE:-}}"
db_user="${CTU_DB_USER:-${MYSQLUSER:-}}"
db_password="${CTU_DB_PASSWORD:-${MYSQLPASSWORD:-}}"
db_port="${CTU_DB_PORT:-${MYSQLPORT:-3306}}"

if [ -z "$db_host" ] || [ -z "$db_name" ] || [ -z "$db_user" ]; then
  echo "Database configuration is missing. Set CTU_DB_* or Railway MYSQL* variables." >&2
  exit 1
fi

case "$db_port" in
  ''|*[!0-9]*)
    echo "Database port must be numeric." >&2
    exit 1
    ;;
esac

attempt=0
while [ "$attempt" -lt 30 ]; do
  if MYSQL_PWD="$db_password" mysql \
    --host="$db_host" --port="$db_port" --user="$db_user" \
    --database="$db_name" --batch --skip-column-names \
    --execute="SELECT 1;" >/dev/null 2>&1; then
    table_exists=$(MYSQL_PWD="$db_password" mysql \
      --host="$db_host" --port="$db_port" --user="$db_user" \
      --database="$db_name" --batch --skip-column-names \
      --execute="SHOW TABLES LIKE 'users';")
    if [ "$table_exists" = "users" ]; then
      break
    fi

    echo "Database is reachable but schema is missing; importing database.sql."
    if [ ! -f /var/www/html/database.sql ]; then
      echo "Database schema file /var/www/html/database.sql is missing." >&2
      exit 1
    fi
    if MYSQL_PWD="$db_password" mysql \
      --host="$db_host" --port="$db_port" --user="$db_user" \
      --database="$db_name" < /var/www/html/database.sql; then
      break
    fi
    echo "Database schema import failed." >&2
    exit 1
  fi

  attempt=$((attempt + 1))
  sleep 2
done

if [ "$attempt" -ge 30 ]; then
  echo "Could not connect to the configured MySQL database after 60 seconds." >&2
  exit 1
fi

exec apache2-foreground
