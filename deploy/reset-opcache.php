<?php

/*
 * Makes PHP-FPM forget the code it compiled before a deployment. deploy.sh runs it straight through the FPM
 * socket, because the command line has its own cache. Requests that come from a web visitor are refused.
 */
if (isset($_SERVER['REMOTE_ADDR'])) {
    http_response_code(404);
    exit;
}

echo function_exists('opcache_reset') && opcache_reset() ? 'opcache-reset' : 'opcache-unavailable';
