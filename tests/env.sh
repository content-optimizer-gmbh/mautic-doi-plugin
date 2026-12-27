#!/bin/sh
# Throw-away environment for the integration tests: containers doifix-db and doifix-m4, table prefix t_.
# Uses the Mautic 4 image (code base in /usr/src/mautic). Nothing outside is touched.
#   tests/env.sh up     create and install (once)
#   tests/env.sh test   install the previous release, seed, update to the working copy, run all tests
#   tests/env.sh stop
set -eu
cd "$(dirname "$0")/.."
IMAGE=${IMAGE:-mautic/mautic:v4}
OLD=${OLD:-0782088}
PLUGIN=/usr/src/mautic/plugins/JotaworksDoiBundle
M=doifix-m4

# the image presets MAUTIC_DB_* and they would override local.php
in_m() { docker exec -w /usr/src/mautic "$M" sh -c "unset MAUTIC_DB_USER MAUTIC_DB_PORT MAUTIC_DB_NAME; $1"; }
sql() { docker exec -i doifix-db mariadb -uroot -proot "$@"; }

install_mautic() {
    sql -e "DROP DATABASE IF EXISTS mautic; CREATE DATABASE mautic; GRANT ALL ON mautic.* TO mautic@'%'"
    in_m "rm -rf $PLUGIN var/cache/* app/config/local.php
        php bin/console mautic:install http://doi.test --force --db_driver=pdo_mysql --db_host=doifix-db --db_port=3306 \
        --db_name=mautic --db_user=mautic --db_password=doifix --admin_username=admin --admin_password=Doifix-Test-12345 \
        --admin_email=admin@doi.test --admin_firstname=A --admin_lastname=B >/dev/null </dev/null"
    # the installer cannot create prefixed tables itself
    sql -N mautic -e "SHOW FULL TABLES WHERE Table_type='BASE TABLE'" |
        awk '{print "RENAME TABLE `" $1 "` TO `t_" $1 "`;"}' | sql mautic
    docker exec -i -w /usr/src/mautic "$M" sh -c 'cat > app/config/local.php' <<'PHP'
<?php
$parameters = array(
    'db_driver' => 'pdo_mysql', 'db_host' => 'doifix-db', 'db_port' => '3306', 'db_name' => 'mautic',
    'db_user' => 'mautic', 'db_password' => 'doifix', 'db_table_prefix' => 't_', 'site_url' => 'http://doi.test',
    'secret_key' => 'doifix-test-secret-key-0123456789abcdef0123456789abcdef',
);
PHP
}

up() {
    docker network inspect doifix-net >/dev/null 2>&1 || docker network create doifix-net >/dev/null
    docker inspect doifix-db >/dev/null 2>&1 || docker run -d --name doifix-db --network doifix-net --memory 1g \
        -e MARIADB_ROOT_PASSWORD=root -e MARIADB_USER=mautic -e MARIADB_PASSWORD=doifix mariadb:11.8 >/dev/null
    docker inspect "$M" >/dev/null 2>&1 || docker run -d --name "$M" --platform linux/amd64 --network doifix-net --memory 2g \
        --entrypoint sleep "$IMAGE" infinity >/dev/null
    docker start doifix-db "$M" >/dev/null
    until sql -e "SELECT 1" >/dev/null 2>&1; do sleep 2; done
}

# $1 = git ref or "worktree"
put_plugin() {
    in_m "rm -rf $PLUGIN"
    if [ "$1" = worktree ]; then
        docker cp src/JotaworksDoiBundle "$M:$PLUGIN"
    else
        git archive "$1:src" JotaworksDoiBundle | docker exec -i "$M" tar x -C /usr/src/mautic/plugins
    fi
    in_m "rm -rf var/cache/* && php bin/console mautic:plugins:reload"
}

run() { echo "== $1"; in_m "php /tmp/tests/$1"; }

case "${1:-}" in
    up) up ;;
    stop) docker stop "$M" doifix-db ;;
    test)
        up
        install_mautic
        docker exec "$M" rm -rf /tmp/tests && docker cp tests/integration "$M:/tmp/tests"
        put_plugin "$OLD"
        run consent_seed.php
        put_plugin worktree
        run consent_test.php
        install_mautic
        docker exec "$M" rm -rf /tmp/tests && docker cp tests/integration "$M:/tmp/tests"
        put_plugin worktree
        run fresh_test.php
        ;;
    *) echo "usage: $0 up|test|stop" >&2; exit 2 ;;
esac
