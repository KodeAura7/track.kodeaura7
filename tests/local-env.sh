# Source this file, then start the dev server:  . tests/local-env.sh && php -d pdo_mysql.default_socket=$KA7_TEST_SOCK -S 127.0.0.1:8099 -t public tests/dev-router.php
# (host "localhost" + the socket setting lets the app reach a private test MySQL without touching the normal one.)
export KA7_TEST_SOCK=/tmp/ka7test/my.sock
export KA7_DB_HOST=localhost KA7_DB_NAME=tracker_test KA7_DB_USER=kt KA7_DB_PASS=ktpass
export KA7_DEBUG=1 KA7_MAIL_MODE=log KA7_MAIL_LOG=/tmp/ka7test/mail.log KA7_BASE_URL=http://127.0.0.1:8099
