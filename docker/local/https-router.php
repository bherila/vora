<?php

// Router for PHP's built-in server in the disposable Docker stack. Only the tls
// service (Caddy, sharing this network namespace) can reach the port, and it
// terminates HTTPS, so every request here arrived over HTTPS. Telling Laravel so
// keeps generated URLs on https://127.0.0.1:18080 without trusting proxy headers.
$_SERVER['HTTPS'] = 'on';

return require __DIR__.'/../../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
