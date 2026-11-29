#!/bin/bash
#
# Tests of ojsbrMcp, sourced by pkp/pkp-github-actions (run-plugin-actions.sh) from the OJS folder,
# after OJS is installed with the PKP test dataset and served at http://localhost.
#
#  1. setup.php install: version row, tables, a second journal, plugin enabled in every journal
#  2. PHPUnit tests of the plugin (tests/*Test.php)
#  3. MCP over HTTP against the running OJS (tests/ci/mcp_test.py): auth, discovery, reading,
#     authorization, preview/confirm writes, SSE, role changes, revocation, audit

set -e
PLUGIN_PATH=plugins/generic/ojsbrMcp

echo "::group::ojsbrMcp: PHPUnit"
php "${PLUGIN_PATH}/tests/ci/setup.php" install
php lib/pkp/lib/vendor/phpunit/phpunit/phpunit --bootstrap lib/pkp/tests/phpunit-bootstrap.php --no-configuration --testdox "${PLUGIN_PATH}/tests"
echo "::endgroup::"

echo "::group::ojsbrMcp: MCP over HTTP"
OJS_BASE="${BASEURL:-http://localhost}/index.php" python3 "${PLUGIN_PATH}/tests/ci/mcp_test.py"
echo "::endgroup::"
