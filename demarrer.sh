#!/bin/sh
cd "$(dirname "$0")"
echo "Ecran : http://localhost:8080/   Administration : http://localhost:8080/admin.php"
PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8080 -t public
