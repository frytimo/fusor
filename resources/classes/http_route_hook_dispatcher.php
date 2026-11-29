<?php

namespace Frytimo\Fusor\resources\classes;

/**
 * Http route hook dispatcher.
 */
class http_route_hook_dispatcher {
	private static string $last_request_fingerprint = '';

	/**
	 * Dispatches before_http_{method}[:{path}] now and after_http_{method}[:{path}]
	 * with the response html once the script has finished. Runs once per request.
	 *
	 * @param \auto_loader $autoload
	 * @param bool         $force_refresh Unused; kept for API compatibility
	 *
	 * @return int Number of before events dispatched, plus one when after events are pending
	 */
	public static function dispatch_request_hooks(\auto_loader $autoload, bool $force_refresh = false): int {
		$request_fingerprint = self::resolve_request_fingerprint();
		if ($request_fingerprint !== '' && self::$last_request_fingerprint === $request_fingerprint) {
			return 0;
		}

		if ($request_fingerprint !== '') {
			self::$last_request_fingerprint = $request_fingerprint;
		}

		$request_method = strtolower(trim((string) ($_SERVER['REQUEST_METHOD'] ?? '')));
		if ($request_method !== 'get' && $request_method !== 'post') {
			return 0;
		}

		$request_url = http_request_url::from_request();
		$request_path = self::resolve_request_path();
		if ($request_path === '') {
			return 0;
		}

		fusor_discovery::discover_attributes($autoload);

		$event_data = [
			'method' => strtoupper($request_method),
			'path' => $request_path,
			'params' => [],
			'query' => $_GET,
			'query_safe' => $request_url->get_query_array(),
			'body' => $_POST,
			'body_safe' => $request_url->get_body_array(),
			'url' => $request_url,
			'html' => '',
		];

		$invoked = 0;
		$invoked_listeners = [];
		foreach (['before_http_' . $request_method, 'before_http_' . $request_method . ':' . $request_path] as $event_name) {
			if (fusor_dispatcher::has_listeners($event_name)) {
				fusor_dispatcher::dispatch(new fusor_event($event_name, data: $event_data), $invoked_listeners);
				++$invoked;
			}
		}

		unset($event_data['html']);
		if (fusor_dispatcher::dispatch_on_output(['after_http_' . $request_method, 'after_http_' . $request_method . ':' . $request_path], $event_data)) {
			++$invoked;
		}

		return $invoked;
	}

	/**
	 * Resolve request fingerprint.
	 * @return string
	 */
	private static function resolve_request_fingerprint(): string {
		$request_time = (string) ($_SERVER['REQUEST_TIME_FLOAT'] ?? $_SERVER['REQUEST_TIME'] ?? '');
		$request_method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
		$request_uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
		$script_name = (string) ($_SERVER['SCRIPT_NAME'] ?? '');

		$fingerprint = trim($request_time . '|' . $request_method . '|' . $request_uri . '|' . $script_name, '|');
		if ($fingerprint === '') {
			return '';
		}

		return sha1($fingerprint);
	}

	/**
	 * Resolve the canonical path of the script the web server executed.
	 *
	 * Route hooks must match the script that actually runs. The raw REQUEST_URI
	 * can be spelled many ways (percent-encoding, dot segments, repeated slashes)
	 * that the web server resolves to the same script, so matching on it allows
	 * path-specific hooks to be bypassed. SCRIPT_NAME is already decoded and
	 * resolved by the web server.
	 * @return string
	 */
	private static function resolve_request_path(): string {
		$script_name = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
		if ($script_name === '' || preg_match('/[\x00-\x1F\x7F]/', $script_name) === 1) {
			return '';
		}

		return http_request_url::normalize_path($script_name);
	}
}

