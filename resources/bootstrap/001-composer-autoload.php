<?php

// Global namespace

$composer_candidates = array_values(array_unique([
	FUSOR_DIR . '/vendor/autoload.php',
	PROJECT_ROOT_DIR . '/vendor/autoload.php',
	dirname(PROJECT_ROOT_DIR) . '/vendor/autoload.php',
]));

$composer_autoload_found = false;
foreach ($composer_candidates as $composer_autoload) {
	if (is_file($composer_autoload)) {
		require_once $composer_autoload;
		$composer_autoload_found = true;
		break;
	}
}

// Stay quiet during opcache preload, which runs without a request.
if (!$composer_autoload_found && isset($_SERVER['REQUEST_METHOD'])) {
	trigger_error('Composer autoload file not found. Please run "composer install" to set up the dependencies.', E_USER_WARNING);
}
