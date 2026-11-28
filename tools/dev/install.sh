#!/bin/sh
# Install the clean OJS of tools/dev/docker-compose.yml through the web installer.
set -e
C="docker compose -f $(dirname "$0")/docker-compose.yml -p ojsbrmcp"
PORT="${OJS_PORT:-8090}"
until curl -s -o /dev/null "http://localhost:${PORT}/"; do sleep 2; done
$C exec -T ojs sh -c "sed -i 's/^api_key_secret = .*/api_key_secret = \"devsecret\"/' config.inc.php; sed -i 's|^base_url = .*|base_url = \"http://localhost:${PORT}\"|' config.inc.php"
curl -s -o /dev/null -w '%{http_code}\n' "http://localhost:${PORT}/index/en/install/install" \
  --data "installing=0&adminUsername=admin&adminPassword=admin123&adminPassword2=admin123&adminEmail=admin%40example.org&locale=en&additionalLocales%5B%5D=pt_BR&filesDir=%2Fvar%2Fwww%2Ffiles&databaseDriver=mysqli&databaseHost=db&databaseUsername=ojs&databasePassword=ojs&databaseName=ojs&oaiRepositoryId=localhost&enableBeacon=0&timeZone=UTC"
$C exec -T ojs grep -E '^installed' config.inc.php
