<?php

// Runs itself in a child process so the shutdown-time output dispatch can be observed.

use Frytimo\Fusor\resources\classes\fusor_dispatcher;
use Frytimo\Fusor\resources\classes\fusor_event;

if (($argv[1] ?? '') === '--child') {
	require_once __DIR__ . '/fusor_test_bootstrap.php';
	fusor_dispatcher::clear_listeners();
	fusor_dispatcher::register_listener('after_render_page', static function (fusor_event $event): void {
		$event->data['html'] = str_replace('</body>', '<render/></body>', $event->data['html']);
	});
	fusor_dispatcher::register_listener('after_http_get*', static function (fusor_event $event): void {
		$event->data['html'] = str_replace('</body>', '<http path="' . $event->data['path'] . '"/></body>', $event->data['html']);
	});
	fusor_dispatcher::dispatch_render_events('/app/test/page.php');
	fusor_dispatcher::dispatch_on_output(['after_http_get', 'after_http_get:/app/test/page.php'], ['path' => '/app/test/page.php']);
	ob_start();
	echo '<html><body>page</body></html>';
	exit(0);
}

$output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child 2>&1');
$expected = '<html><body>page<render/><http path="/app/test/page.php"/></body></html>';
if ($output !== $expected) {
	echo "FAIL: expected after-output listeners to modify the full page once each\n  expected: $expected\n  actual:   $output\n";
	exit(1);
}

echo "PASS: render and http after-output listeners share the captured page html\n";
