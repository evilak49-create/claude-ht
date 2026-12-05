<?php

use Illuminate\Http\Request;

require __DIR__.'/bootstrap.php';

$app->handleRequest(Request::capture());
