<?php

require_once __DIR__ . '/fusor_test_bootstrap.php';

global $autoload;

$attributes = $autoload->get_attributes();
var_dump($attributes);
