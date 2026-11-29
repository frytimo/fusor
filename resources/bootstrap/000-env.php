<?php

// Global Namespace for Fusor Resources

// Some uopz installs default uopz.exit=0, which turns exit/die into no-ops.
// FusionPBX authentication and logout flows rely on exit after redirects, so
// restore normal behavior as early as possible when Fusor is active.
if (extension_loaded('uopz')) {
	if (function_exists('uopz_allow_exit')) {
		try {
			@call_user_func('\\uopz_allow_exit', true);
		} catch (\Throwable $exception) {
			// Ignore environments that do not allow changing this at runtime.
		}
	}

	if ((string) ini_get('uopz.exit') !== '1') {
		@ini_set('uopz.exit', '1');
	}
}

// Load the first .env found in the Fusor directory, the project root, or the parent of the project root.
// Settings are then available as $_ENV['key'] (for example $_ENV['cache']).
foreach ([FUSOR_DIR, PROJECT_ROOT_DIR, dirname(PROJECT_ROOT_DIR)] as $env_directory) {
	if (is_file($env_directory . '/.env')) {
		require_once FUSOR_DIR . '/resources/classes/env_loader.php';
		env_loader::load_env_file($env_directory . '/.env');
		env_loader::set_env();
		break;
	}
}
