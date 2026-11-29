<?php

namespace Frytimo\Fusor\resources\classes;

use Frytimo\Fusor\resources\attributes\on;
use Frytimo\Fusor\resources\attributes\on_method;
use Frytimo\Fusor\resources\attributes\runtime_function;

/**
 * Registers #[on(...)] listeners and dispatches events to them.
 *
 * Event patterns use fnmatch() syntax. A pattern ending in '/*' also matches the
 * base path unless match_directory_on_wildcard=false, and '/**\/' also matches
 * zero directories.
 */
class fusor_dispatcher {
	/** @var array<string,array<int,array<string,callable>>> event pattern => priority => key => listener */
	private static array $listeners = [];

	/** @var array<int,array{0:string[],1:array}> event groups dispatched when output is complete */
	private static array $output_groups = [];

	private static ?int $output_level = null;

	/**
	 * @param string   $event_name Event name or fnmatch() pattern
	 * @param callable $listener
	 * @param int      $priority   Higher priorities run first
	 *
	 * @return void
	 */
	public static function register_listener(string $event_name, callable $listener, int $priority = 0): void {
		$event_name = trim($event_name);
		if ($event_name !== '') {
			self::$listeners[$event_name][$priority][self::get_listener_key($listener)] = $listener;
		}
	}

	/**
	 * Builds a stable key so a listener is only invoked once per dispatch.
	 *
	 * @param callable $listener
	 *
	 * @return string
	 */
	private static function get_listener_key(callable $listener): string {
		if (is_string($listener)) {
			return 'fn:' . $listener;
		}

		if (is_array($listener)) {
			[$target, $method] = $listener;
			return is_object($target)
				? 'obj:' . spl_object_id($target) . '::' . $method
				: 'cls:' . strtolower(ltrim($target, '\\')) . '::' . strtolower($method);
		}

		return 'obj:' . spl_object_id($listener);
	}

	public static function clear_listeners(): void {
		self::$listeners = [];
	}

	public static function has_listeners(string $event_name): bool {
		return !empty(self::get_matching_listeners(trim($event_name)));
	}

	/**
	 * Registers every public static method carrying an #[on(...)] attribute
	 * (including #[http_get]/#[http_post]), replacing existing listeners.
	 *
	 * #[on_method_*] and #[runtime_function] are uopz hooks and are not registered here.
	 *
	 * @param \auto_loader $autoload
	 * @param bool         $force_refresh Rebuild the class map and attribute registry first
	 *
	 * @return int Number of listeners registered
	 */
	public static function register_discovered_listeners(\auto_loader $autoload, bool $force_refresh = false): int {
		if ($force_refresh) {
			$autoload->update();
		}

		self::clear_listeners();
		fusor_discovery::discover_attributes($autoload, $force_refresh);

		$registered = 0;
		$processed  = [];
		foreach (fusor_discovery::get_methods() as $entry) {
			$method_key = $entry['class'] . '::' . $entry['method'];
			if (isset($processed[$method_key])) {
				continue;
			}
			$processed[$method_key] = true;

			try {
				$reflection = new \ReflectionMethod($entry['class'], $entry['method']);
				if (!$reflection->isPublic() || !$reflection->isStatic()) {
					continue;
				}

				foreach ($reflection->getAttributes(on::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
					$listener = $attribute->newInstance();
					if ($listener instanceof on_method || $listener instanceof runtime_function) {
						continue;
					}

					self::register_listener($listener->event_name, [$reflection->class, $reflection->name], $listener->priority);
					++$registered;
				}
			} catch (\Throwable $exception) {
				trigger_error('Fusor failed to register listeners on ' . $method_key . ': ' . $exception->getMessage(), E_USER_WARNING);
			}
		}

		return $registered;
	}

	/**
	 * Calls every listener whose pattern matches the event, highest priority first.
	 *
	 * Listeners with equal priority run in registration order. A listener already
	 * present in $invoked_listeners is skipped, so the same set can be shared by
	 * related events to call each listener only once.
	 *
	 * @param fusor_event             $event
	 * @param array<string,bool>|null $invoked_listeners
	 *
	 * @return void
	 */
	public static function dispatch(fusor_event $event, ?array &$invoked_listeners = null): void {
		$invoked_listeners ??= [];
		foreach (self::get_matching_listeners($event->name) as $key => $listener) {
			if (isset($invoked_listeners[$key])) {
				continue;
			}
			$invoked_listeners[$key] = true;

			try {
				$listener($event);
			} catch (\Throwable $exception) {
				trigger_error('Fusor listener failure for event ' . $event->name . ': ' . $exception->getMessage(), E_USER_WARNING);
			}
		}
	}

	/**
	 * Dispatches the events after the script finishes, with the script's output in
	 * $event->data['html'] (by reference). The modified html is then sent.
	 *
	 * All callers share one output buffer, so every group sees the full output and
	 * the changes made by earlier groups. Within a group each listener runs once.
	 *
	 * @param string[] $event_names
	 * @param array    $data Additional event data
	 *
	 * @return bool True when at least one event has listeners and output is being captured
	 */
	public static function dispatch_on_output(array $event_names, array $data = []): bool {
		$event_names = array_values(array_filter($event_names, [self::class, 'has_listeners']));
		if (empty($event_names)) {
			return false;
		}

		self::$output_groups[] = [$event_names, $data];
		if (self::$output_level === null) {
			self::$output_level = ob_get_level();
			ob_start();
			register_shutdown_function([self::class, 'flush_output']);
		}

		return true;
	}

	/**
	 * Shutdown handler for dispatch_on_output().
	 *
	 * @internal
	 *
	 * @return void
	 */
	public static function flush_output(): void {
		if (self::$output_level === null) {
			return;
		}

		while (ob_get_level() > self::$output_level + 1) {
			ob_end_flush();
		}
		$html = ob_get_level() > self::$output_level ? (string) ob_get_clean() : '';

		foreach (self::$output_groups as [$event_names, $data]) {
			$data['html'] = &$html;
			$invoked      = [];
			foreach ($event_names as $event_name) {
				self::dispatch(new fusor_event($event_name, data: $data), $invoked);
			}
			unset($data);
		}

		self::$output_groups = [];
		self::$output_level  = null;
		echo $html;
	}

	/**
	 * Dispatches before_render_{page} now and after_render_{page} once the page output is complete.
	 *
	 * Any html set by before_render listeners is sent before the page output.
	 *
	 * @param string $script_name
	 *
	 * @return void
	 */
	public static function dispatch_render_events(string $script_name): void {
		if ($script_name === '') {
			return;
		}

		$page = basename($script_name, '.php');
		$html = '';
		self::dispatch(new fusor_event("before_render_$page", data: ['html' => &$html]));
		echo $html;

		self::dispatch_on_output(["after_render_$page"]);
	}

	/**
	 * Returns the listeners for every pattern matching the event, ordered by
	 * priority (high to low) and then registration order.
	 *
	 * @param string $event_name
	 *
	 * @return array<string,callable> listener key => listener
	 */
	private static function get_matching_listeners(string $event_name): array {
		if ($event_name === '') {
			return [];
		}

		$matches = [];
		foreach (self::$listeners as $pattern => $by_priority) {
			if (!self::event_matches($pattern, $event_name)) {
				continue;
			}
			foreach ($by_priority as $priority => $listeners) {
				foreach ($listeners as $key => $listener) {
					$matches[] = [$priority, $key, $listener];
				}
			}
		}
		usort($matches, static fn(array $a, array $b): int => $b[0] <=> $a[0]);

		$result = [];
		foreach ($matches as [, $key, $listener]) {
			$result[$key] ??= $listener;
		}

		return $result;
	}

	private static function event_matches(string $pattern, string $event_name): bool {
		if (fnmatch($pattern, $event_name)) {
			return true;
		}

		if (str_contains($pattern, '/**/') && fnmatch(str_replace('/**/', '/', $pattern), $event_name)) {
			return true;
		}

		$match_base = filter_var($_ENV['match_directory_on_wildcard'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
		if (!$match_base || !str_ends_with($pattern, '/*')) {
			return false;
		}

		$base = substr($pattern, 0, -2);

		return ($event_name !== '/' ? rtrim($event_name, '/') : '/') === ($base !== '/' ? rtrim($base, '/') : '/');
	}
}
