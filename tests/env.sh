#!/bin/sh
# Throw-away environment for the integration tests: containers doifix-db and doifix-m7, table prefix t_.
# Needs an image with a Mautic 7 code base in /srv/mautic (default jw-sim:1). Nothing outside is touched.
#   tests/env.sh up     create and install (once)
#   tests/env.sh test   install the previous release, seed, update to the working copy, run all tests
#   tests/env.sh links  only the link tests
#   tests/env.sh life   only delete, merge, cleanup and field lists; PLUGIN_REF=<git ref> tests that version
#   tests/env.sh stop
set -eu
cd "$(dirname "$0")/.."
IMAGE=${IMAGE:-jw-sim:1}
OLD=${OLD:-m7-v2.11.0}
PLUGIN=/srv/mautic/docroot/plugins/JotaworksDoiBundle
M=doifix-m7

in_m() { docker exec -w /srv/mautic "$M" sh -c "$1"; }
sql() { docker exec -i doifix-db mariadb -uroot -proot "$@"; }

install_mautic() {
    sql -e "DROP DATABASE IF EXISTS mautic; CREATE DATABASE mautic; GRANT ALL ON mautic.* TO mautic@'%'"
    in_m "rm -rf $PLUGIN docroot/plugins/JotaworksWfProbeBundle var/cache/* config/local.php
        php bin/console mautic:install http://doi.test --force --db_driver=pdo_mysql --db_host=doifix-db --db_port=3306 \
        --db_name=mautic --db_user=mautic --db_password=doifix --admin_username=admin --admin_password=Doifix-Test-12345 \
        --admin_email=admin@doi.test --admin_firstname=A --admin_lastname=B -n >/dev/null"
    # the installer cannot create prefixed tables itself
    sql -N mautic -e "SHOW FULL TABLES WHERE Table_type='BASE TABLE'" |
        awk '{print "RENAME TABLE `" $1 "` TO `t_" $1 "`;"}' | sql mautic
    docker exec -i -w /srv/mautic "$M" sh -c 'cat > config/local.php' <<'PHP'
<?php
$parameters = array(
    'db_driver' => 'pdo_mysql', 'db_host' => 'doifix-db', 'db_port' => '3306', 'db_name' => 'mautic',
    'db_user' => 'mautic', 'db_password' => 'doifix', 'db_table_prefix' => 't_', 'site_url' => 'http://doi.test',
    'mailer_dsn' => 'null://default', 'messenger_dsn_jotaworks_doi' => 'doctrine://default?queue_name=jotaworks_doi',
    'secret_key' => 'doifix-test-secret-key-0123456789abcdef0123456789abcdef',
);
PHP
}

up() {
    docker network inspect doifix-net >/dev/null 2>&1 || docker network create doifix-net >/dev/null
    docker inspect doifix-db >/dev/null 2>&1 || docker run -d --name doifix-db --network doifix-net --memory 1g \
        -e MARIADB_ROOT_PASSWORD=root -e MARIADB_USER=mautic -e MARIADB_PASSWORD=doifix mariadb:11.8 >/dev/null
    docker inspect "$M" >/dev/null 2>&1 || docker run -d --name "$M" --network doifix-net --memory 2g "$IMAGE" >/dev/null
    docker start doifix-db "$M" >/dev/null
    until sql -e "SELECT 1" >/dev/null 2>&1; do sleep 2; done
}

# $1 = git ref or "worktree"
put_plugin() {
    in_m "rm -rf $PLUGIN"
    if [ "$1" = worktree ]; then
        docker cp src/JotaworksDoiBundle "$M:$PLUGIN"
    else
        git archive "$1:src" JotaworksDoiBundle | docker exec -i "$M" tar x -C /srv/mautic/docroot/plugins
    fi
    in_m "rm -rf var/cache/* && php bin/console mautic:plugins:reload"
}

run() { echo "== $1"; in_m "php /tmp/tests/$1"; }

# short links: real long links sent with the old version, then update
links() {
    # workers of an earlier test web server survive it and would answer with old code
    docker restart -t 1 "$M" >/dev/null
    install_mautic
    docker exec "$M" rm -rf /tmp/tests && docker cp tests/integration "$M:/tmp/tests"
    put_plugin "$OLD"
    run link_seed.php
    put_plugin worktree
    run link_test.php
}

# rows of deleted and merged contacts, field lists with spaces
life() {
    install_mautic
    docker exec "$M" rm -rf /tmp/tests && docker cp tests/integration "$M:/tmp/tests"
    put_plugin "${PLUGIN_REF:-worktree}"
    run lifecycle_test.php
}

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
        links
        life
        ;;
    links) up; links ;;
    life) up; life ;;
    *) echo "usage: $0 up|test|links|life|stop" >&2; exit 2 ;;
esac
