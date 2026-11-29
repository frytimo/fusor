<?php

// Resolve the Fusor install: FUSOR_DIR env, the parent of this tests folder, sibling /var/www/fusor, or legacy app/fusor.
$fusor_root = '';
foreach ([(string) getenv('FUSOR_DIR'), dirname(__DIR__), dirname(__DIR__, 3) . '/fusor', dirname(__DIR__, 2) . '/app/fusor'] as $fusor_candidate) {
	if ($fusor_candidate !== '' && is_file($fusor_candidate . '/bootstrap.php')) {
		$fusor_root = rtrim($fusor_candidate, '/');
		break;
	}
}

if ($fusor_root === '') {
	fwrite(STDERR, "Fusor bootstrap.php not found; set FUSOR_DIR.\n");
	exit(1);
}

require_once $fusor_root . '/bootstrap.php';
