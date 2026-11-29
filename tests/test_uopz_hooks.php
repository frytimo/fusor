<?php

require_once __DIR__ . '/fusor_test_bootstrap.php';

use Frytimo\Fusor\resources\attributes\on_method_enter;
use Frytimo\Fusor\resources\attributes\on_method_exit;
use Frytimo\Fusor\resources\classes\fusor_uopz;

if (!extension_loaded('uopz')) {
	echo "SKIP: uopz extension is not loaded\n";
	exit(0);
}

function uopz_hook_test_function(int $value): int {
	return $value * 2;
}

class uopz_hook_test_class {
	public static function triple(int $value): int {
		return $value * 3;
	}
}

$entered = [];
$install = new ReflectionMethod(fusor_uopz::class, 'install_hook');
foreach (['uopz_hook_test_function', 'uopz_hook_test_class::triple'] as $target) {
	$install->invoke(null, new on_method_enter($target), static function (array $context) use (&$entered): void {
		$entered[] = $context['target'] . '(' . $context['arguments'][0] . ')';
	});
	$install->invoke(null, new on_method_exit($target), static fn(array $context): int => $context['result'] + 1);
}

// call twice to prove the return wrapper restores itself after each call
$results = [uopz_hook_test_function(2), uopz_hook_test_function(5), uopz_hook_test_class::triple(2), uopz_hook_test_class::triple(5)];
if ($results !== [5, 11, 7, 16]) {
	echo "FAIL: expected exit hooks to adjust every result, got " . json_encode($results) . "\n";
	exit(1);
}

if (count($entered) !== 4) {
	echo "FAIL: expected 4 enter hook calls, got " . json_encode($entered) . "\n";
	exit(1);
}

echo "PASS: uopz enter and exit hooks fire for functions and static methods\n";
