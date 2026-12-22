#!/bin/bash
# Runs tests/run.php with the code of this repository inside a Joomla site with Gridbox (a test copy).
# The folder in the container is made anew each time: "docker cp dir" into an existing folder nests it
# (tests/tests, source/source) and the tests would load the code of an earlier run.
# Usage: tools/test.sh [container] [--update]   (container: gbx-web by default)
set -e
cd "$(dirname "$0")/.."
C=${1:-gbx-web}
[ "$C" = "--update" ] && { C=gbx-web; set -- gbx-web --update; }
D=/tmp/aimd-tests
docker exec "$C" rm -rf "$D"
docker exec "$C" mkdir -p "$D/source"
docker cp tests/. "$C:$D"
docker cp source/. "$C:$D/source"
docker exec "$C" chown -R www-data "$D"
docker exec -w /var/www/html -u www-data "$C" php "$D/llms.php"
docker exec -w /var/www/html -u www-data "$C" php "$D/run.php" ${2:+"$2"}
