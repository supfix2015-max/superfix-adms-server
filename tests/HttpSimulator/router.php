<?php

// php -S router: every request goes through the real HTTP kernel, over plain HTTP.
$app = require __DIR__.'/boot.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request = Illuminate\Http\Request::capture())->send();
$kernel->terminate($request, $response);
