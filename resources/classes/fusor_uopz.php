<?php

declare(strict_types=1);

namespace Frytimo\Fusor\resources\classes;

use Frytimo\Fusor\resources\attributes\on_method;
use Frytimo\Fusor\resources\attributes\runtime_function;

/**
 * Optional uopz integration for #[on_method_*], #[method_around],
 * #[method_replace] and #[runtime_function] attributes.
 *
 * Hooks (uopz_set_hook) and return wrappers (uopz_set_return) do not persist
 * across FPM requests and are installed on every request. Runtime functions
 * (uopz_add_function) do persist, so they are only added or removed when needed.
 */
class fusor_uopz {
	private const UOPZ_FUNCTIONS = ['uopz_set_hook', 'uopz_set_return', 'uopz_unset_return', 'uopz_add_function', 'uopz_del_function'];

	/** @var array<string,bool> */
	private static array $installed = [];

	/** @var array<string,bool> */
	private static array $logged = [];

	/**
	 * Installs every discovered uopz-backed attribute.
	 *
	 * @param \auto_loader $autoload
	 * @param bool         $force_refresh Rebuild the class map and attribute registry first
	 *
	 * @return int Number of hooks and runtime functions in place
	 */
	public static function register_discovered_hooks(\auto_loader $autoload, bool $force_refresh = false): int {
		if ($force_refresh) {
			$autoload->update();
		}

		fusor_discovery::discover_attributes($autoload, $force_refresh);

		$handlers = self::get_handlers();
		if (empty($handlers)) {
			return 0;
		}

		foreach (self::UOPZ_FUNCTIONS as $function_name) {
			if (!function_exists($function_name)) {
				self::log_once('missing_uopz', 'uopz extension is not loaded or is incomplete (' . $function_name . ' is unavailable); skipping on_method and runtime_function attributes.');
				return 0;
			}
		}

		$registered = 0;
		foreach ($handlers as [$callable, $reflection]) {
			foreach ($reflection->getAttributes() as $reflection_attribute) {
				if (!is_a($reflection_attribute->getName(), on_method::class, true) && !is_a($reflection_attribute->getName(), runtime_function::class, true)) {
					continue;
				}

				try {
					$attribute = $reflection_attribute->newInstance();
					$installed = $attribute instanceof runtime_function
						? self::apply_runtime_function($attribute, $callable)
						: self::install_hook($attribute, $callable);
				} catch (\Throwable $exception) {
					self::log_once('attribute:' . self::callable_key($callable) . ':' . $reflection_attribute->getName(), 'Failed to apply ' . $reflection_attribute->getName() . ' on ' . self::callable_key($callable) . ': ' . $exception->getMessage());
					continue;
				}

				if ($installed) {
					$registered++;
				}
			}
		}

		return $registered;
	}

	/**
	 * Returns [callable, reflection] for each method or function carrying a uopz attribute.
	 *
	 * @return array<int,array{0:callable,1:\ReflectionFunctionAbstract}>
	 */
	private static function get_handlers(): array {
		$attribute_names = ['on_method', 'on_method_enter', 'on_method_exit', 'on_method_before', 'on_method_after', 'method_around', 'method_replace', 'runtime_function'];
		$handlers        = [];
		foreach (array_merge(fusor_discovery::get_by_target_type('method'), fusor_discovery::get_by_target_type('function')) as $entry) {
			if (!in_array(strtolower($entry['attribute_short']), $attribute_names, true) || isset($handlers[$entry['target']])) {
				continue;
			}

			try {
				if ($entry['target_type'] === 'method') {
					$reflection = new \ReflectionMethod($entry['class'], $entry['method']);
					if (!$reflection->isPublic() || !$reflection->isStatic()) {
						self::log_once('handler:' . $entry['target'], 'Skipping uopz handler ' . $entry['target'] . ' because it must be public static.', LOG_WARNING);
						continue;
					}
					$callable = [$reflection->class, $reflection->name];
				} else {
					// functions cannot be autoloaded
					if (!function_exists($entry['target']) && is_file($entry['file'])) {
						require_once $entry['file'];
					}
					$reflection = new \ReflectionFunction($entry['target']);
					$callable   = $entry['target'];
				}
			} catch (\Throwable $exception) {
				self::log_once('handler:' . $entry['target'], 'Unable to reflect uopz handler ' . $entry['target'] . ': ' . $exception->getMessage(), LOG_WARNING);
				continue;
			}

			$handlers[$entry['target']] = [$callable, $reflection];
		}

		return array_values($handlers);
	}

	/**
	 * Installs an enter hook, or a return wrapper for the exit/around/replace phases.
	 *
	 * @return bool
	 */
	private static function install_hook(on_method $attribute, callable $handler): bool {
		$registration_key = 'hook:' . $attribute->phase . ':' . $attribute->target . ':' . self::callable_key($handler);
		if (isset(self::$installed[$registration_key])) {
			return false;
		}

		$target = self::resolve_target($attribute);
		if ($target === null) {
			return false;
		}

		if ($attribute->phase === 'enter') {
			$result = self::call_uopz('uopz_set_hook', $target, function (...$arguments) use ($attribute, $target, $handler): void {
				fusor_uopz::invoke_handler($handler, self::build_context($attribute, $target, $arguments, null));
			});
		} else {
			if ($target['is_method'] && !$target['is_static']) {
				self::log_once('wrapper:non_static:' . $attribute->target, 'Skipping ' . $attribute->phase . ' hook for ' . $attribute->target . ' because return wrappers only support static methods and functions. Use enter/before instead.');
				return false;
			}

			$wrapper = null;
			$wrapper = function (...$arguments) use (&$wrapper, $attribute, $target, $handler): mixed {
				fusor_uopz::unset_return_wrapper($target);
				try {
					$result = fusor_uopz::invoke_original_target($target, $arguments);
				} finally {
					fusor_uopz::restore_return_wrapper($target, $wrapper);
				}

				return fusor_uopz::invoke_handler($handler, self::build_context($attribute, $target, $arguments, $result)) ?? $result;
			};
			$result = self::call_uopz('uopz_set_return', $target, $wrapper, true);
		}

		if ($result === false) {
			self::log_once($registration_key, 'uopz returned false installing the ' . $attribute->phase . ' hook for ' . $attribute->target . '.');
			return false;
		}

		self::$installed[$registration_key] = true;
		return true;
	}

	/**
	 * Adds or removes a runtime function or method when it is not already in the requested state.
	 *
	 * @return bool
	 */
	private static function apply_runtime_function(runtime_function $attribute, callable $handler): bool {
		$registration_key = 'runtime_function:' . $attribute->action . ':' . $attribute->target;
		if (isset(self::$installed[$registration_key])) {
			return false;
		}

		$target = ['is_method' => $attribute->is_method, 'class_name' => $attribute->class_name, 'function_name' => $attribute->function_name];
		$exists = $attribute->is_method ? method_exists($attribute->class_name, $attribute->function_name) : function_exists($attribute->function_name);

		// uopz throws when adding an existing function or deleting a missing one (e.g. on FPM worker reuse)
		if ($exists !== ($attribute->action === 'add')) {
			$result = $attribute->action === 'add'
				? self::call_uopz('uopz_add_function', $target, \Closure::fromCallable($handler))
				: self::call_uopz('uopz_del_function', $target);
			if ($result === false) {
				self::log_once($registration_key, 'uopz returned false trying to ' . $attribute->action . ' runtime function ' . $attribute->target . '.');
				return false;
			}
		}

		self::$installed[$registration_key] = true;
		return true;
	}

	/**
	 * Checks that the hook target exists.
	 *
	 * @return array{is_method:bool,class_name:?string,function_name:string,is_static:bool}|null
	 */
	private static function resolve_target(on_method $attribute): ?array {
		try {
			$reflection = $attribute->is_method
				? new \ReflectionMethod($attribute->class_name, $attribute->function_name)
				: new \ReflectionFunction($attribute->function_name);
		} catch (\Throwable $exception) {
			self::log_once('target:' . $attribute->target, 'Unable to auto-wire uopz target ' . $attribute->target . ': ' . $exception->getMessage());
			return null;
		}

		return [
			'is_method'     => $attribute->is_method,
			'class_name'    => $attribute->class_name,
			'function_name' => $attribute->function_name,
			'is_static'     => !$attribute->is_method || $reflection->isStatic(),
		];
	}

	private static function build_context(on_method $attribute, array $target, array $arguments, mixed $result): array {
		return [
			'phase'     => $attribute->phase,
			'target'    => $attribute->target,
			'class'     => $target['class_name'],
			'function'  => $target['function_name'],
			'is_method' => $target['is_method'],
			'arguments' => $arguments,
			'result'    => $result,
		];
	}

	/**
	 * Calls a handler with no arguments, the context array (when its first parameter
	 * is typed array) or a fusor_event named on_method/{phase}/{target}.
	 *
	 * @return mixed The handler's return value, or the original result when it throws
	 */
	public static function invoke_handler(callable $handler, array $context): mixed {
		try {
			$reflection = is_array($handler) ? new \ReflectionMethod($handler[0], $handler[1]) : new \ReflectionFunction($handler);
			if ($reflection->getNumberOfParameters() === 0) {
				return $handler();
			}

			$type = $reflection->getParameters()[0]->getType();
			if ($type instanceof \ReflectionNamedType && $type->getName() === 'array') {
				return $handler($context);
			}

			return $handler(new fusor_event('on_method/' . $context['phase'] . '/' . $context['target'], new uuid(), $context));
		} catch (\Throwable $exception) {
			self::log_once('handler_failure:' . self::callable_key($handler), 'uopz handler ' . self::callable_key($handler) . ' failed: ' . $exception->getMessage());
			return $context['result'] ?? null;
		}
	}

	/**
	 * Calls the original target while its return wrapper is removed.
	 */
	public static function invoke_original_target(array $target, array $arguments): mixed {
		return $target['is_method']
			? forward_static_call_array([$target['class_name'], $target['function_name']], $arguments)
			: call_user_func_array($target['function_name'], $arguments);
	}

	public static function unset_return_wrapper(array $target): void {
		try {
			self::call_uopz('uopz_unset_return', $target);
		} catch (\Throwable $exception) {
			self::log_once('unset_return:' . self::target_name($target), 'Failed to unset uopz return wrapper for ' . self::target_name($target) . ': ' . $exception->getMessage());
		}
	}

	public static function restore_return_wrapper(array $target, \Closure $wrapper): void {
		try {
			self::call_uopz('uopz_set_return', $target, $wrapper, true);
		} catch (\Throwable $exception) {
			self::log_once('restore_return:' . self::target_name($target), 'Failed to restore uopz return wrapper for ' . self::target_name($target) . ': ' . $exception->getMessage());
		}
	}

	/**
	 * Calls a uopz function with the target as (class, method) or (function) followed by $arguments.
	 */
	private static function call_uopz(string $function_name, array $target, mixed ...$arguments): mixed {
		$target_arguments = $target['is_method'] ? [$target['class_name'], $target['function_name']] : [$target['function_name']];

		return ('\\' . $function_name)(...$target_arguments, ...$arguments);
	}

	private static function target_name(array $target): string {
		return ($target['is_method'] ? $target['class_name'] . '::' : '') . $target['function_name'];
	}

	private static function callable_key(callable $callable): string {
		if (is_array($callable)) {
			return (is_object($callable[0]) ? get_class($callable[0]) : $callable[0]) . '::' . $callable[1];
		}

		return is_string($callable) ? $callable : 'closure:' . spl_object_id($callable);
	}

	private static function log_once(string $key, string $message, int $level = LOG_ERR): void {
		if (!isset(self::$logged[$key])) {
			self::$logged[$key] = true;
			fusor_logger::log($level, '[fusor_uopz] ' . $message);
		}
	}
}
