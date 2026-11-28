<?php

/**
 * PHPUnit bootstrap for the dev container (production image: no dev autoload).
 *   tools/dev/ojs.sh sh -c 'cd /var/www/html && php /tmp/phpunit.phar --bootstrap plugins/generic/ojsbrMcp/tools/dev/phpunit-bootstrap.php --no-configuration plugins/generic/ojsbrMcp/tests'
 */

spl_autoload_register(function (string $class) {
    if (str_starts_with($class, 'PKP\\tests\\')) {
        $file = '/var/www/html/lib/pkp/tests/' . str_replace('\\', '/', substr($class, strlen('PKP\\tests\\'))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
if (is_file('/tmp/devdeps/vendor/autoload.php')) {
    require '/tmp/devdeps/vendor/autoload.php'; // mockery (a dev dependency of pkp-lib)
}
require '/var/www/html/lib/pkp/tests/phpunit-bootstrap.php';
