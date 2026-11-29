<?php

/*
 * FusionPBX
 * Version: MPL 1.1
 *
 * The contents of this file are subject to the Mozilla Public License Version
 * 1.1 (the "License"); you may not use this file except in compliance with
 * the License. You may obtain a copy of the License at
 * http://www.mozilla.org/MPL/
 *
 * Software distributed under the License is distributed on an "AS IS" basis,
 * WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
 * for the specific language governing rights and limitations under the
 * License.
 *
 * The Original Code is FusionPBX
 *
 * The Initial Developer of the Original Code is
 * Mark J Crane <markjcrane@fusionpbx.com>
 * Portions created by the Initial Developer are Copyright (C) 2008-2024
 * the Initial Developer. All Rights Reserved.
 *
 * Contributor(s):
 * Mark J Crane <markjcrane@fusionpbx.com>
 * Tim Fry <tim@fusionpbx.com>
 */

/**
 * Auto Loader class
 *
 * Maps class, interface and trait names to files and indexes method/function
 * attributes for Fusor discovery. The maps are cached in APCu or a PHP file.
 * Logging is controlled by the debug_level setting in .env.
 */
class auto_loader {
	const CACHE_KEY     = 'autoloader_cache';
	const CACHE_FILE    = 'autoloader_cache.php';
	const CACHE_VERSION = 8;

	/** @var array<string,string> class/interface/trait name (exact and lowercase) => file */
	private array $classes = [];

	/** @var array<string,string[]> interface name => implementing classes */
	private array $interfaces = [];

	/** @var array<string,string> class/interface name => parent name */
	private array $inheritance = [];

	/** @var array<string,array> target type => target name => attribute entries */
	private array $attributes = [];

	private bool $cache_enabled;
	private bool $apcu_enabled;

	/** @var array<string,bool> */
	private array $missing_class_warnings = ['Smarty_Autoloader' => true, 'domain' => true];

	/**
	 * @param bool $cache When true, the class map is persisted to APCu or a file cache.
	 */
	public function __construct($cache = true) {
		$this->cache_enabled = (bool) $cache;
		$this->apcu_enabled  = $this->cache_enabled && self::is_apcu_available();
		$this->attributes    = self::default_attribute_map();

		if (!$this->load_cache()) {
			self::info("No valid autoloader cache found. Building class map from resources.");
			$this->reload_classes();
			$this->update_cache();
		}

		self::info("auto_loader initialized with " . count($this->classes) . " class keys, " . count($this->interfaces) . " interface keys and " . count($this->attributes['method']) . " attributed methods.");
		spl_autoload_register([$this, 'loader']);
	}

	public function __destruct() {
		spl_autoload_unregister([$this, 'loader']);
	}

	private static function is_apcu_available(): bool {
		return function_exists('apcu_enabled') && apcu_enabled();
	}

	/**
	 * Loads the class metadata from APCu or the file cache.
	 *
	 * @return bool True when a valid cache entry was loaded.
	 */
	public function load_cache(): bool {
		$this->reset_maps();
		if (!$this->cache_enabled) {
			return false;
		}

		if ($this->apcu_enabled) {
			$payload = apcu_fetch(self::CACHE_KEY, $found);
			$source  = 'APCu';
		} else {
			$file    = self::get_cache_file();
			$payload = is_file($file) ? @include $file : null;
			$source  = $file;
		}

		if (!is_array($payload)) {
			return false;
		}

		$valid = ($payload['version'] ?? null) === self::CACHE_VERSION
			&& !empty($payload['classes']) && is_array($payload['classes'])
			&& is_array($payload['interfaces'] ?? null)
			&& is_array($payload['inheritance'] ?? null)
			&& is_array($payload['attributes'] ?? null);

		$expire_secs = (int) ($_ENV['cache_expire_time'] ?? 0);
		$expired     = $expire_secs > 0 && (time() - (int) ($payload['written_at'] ?? 0)) > $expire_secs;

		if (!$valid || $expired) {
			self::notice("Autoloader cache in $source is " . ($valid ? 'expired' : 'invalid or outdated') . ". Rebuilding.");
			self::clear_cache();
			return false;
		}

		$this->classes     = $payload['classes'];
		$this->interfaces  = $payload['interfaces'];
		$this->inheritance = $payload['inheritance'];
		$this->attributes  = array_replace(self::default_attribute_map(), $payload['attributes']);
		self::debug("Autoloader cache loaded from $source.");

		return true;
	}

	/**
	 * Persists the current maps to APCu or the file cache.
	 *
	 * @return bool True when the cache state is valid for the current request.
	 */
	public function update_cache(): bool {
		if (empty($this->classes)) {
			return false;
		}

		if (!$this->cache_enabled) {
			return true;
		}

		$payload = [
			'version'     => self::CACHE_VERSION,
			'written_at'  => time(),
			'classes'     => $this->classes,
			'interfaces'  => $this->interfaces,
			'inheritance' => $this->inheritance,
			'attributes'  => $this->attributes,
		];

		if ($this->apcu_enabled) {
			if (apcu_store(self::CACHE_KEY, $payload, max(0, (int) ($_ENV['cache_expire_time'] ?? 0)))) {
				return true;
			}
			self::warning("Failed to persist the autoloader map to APCu.");
			return false;
		}

		$cache_file = self::get_cache_file();
		$cache_dir  = dirname($cache_file);
		if (!is_dir($cache_dir) && !@mkdir($cache_dir, 0775, true) && !is_dir($cache_dir)) {
			self::warning("Failed to create autoloader cache directory at $cache_dir.");
			return false;
		}

		$temp_file = $cache_file . '.' . getmypid() . '.tmp';
		if (@file_put_contents($temp_file, "<?php\nreturn " . var_export($payload, true) . ";\n", LOCK_EX) === false || !@rename($temp_file, $cache_file)) {
			@unlink($temp_file);
			self::warning("Failed to write autoloader cache to $cache_file. Check that the directory is writable by the PHP process user.");
			return false;
		}

		return true;
	}

	/**
	 * Returns true when the file cache is older than cache_expire_time (0 disables expiry).
	 *
	 * @return bool
	 */
	public function is_cache_expired(): bool {
		$expire_secs = (int) ($_ENV['cache_expire_time'] ?? 0);
		$mtime       = @filemtime(self::get_cache_file());

		return $expire_secs > 0 && $mtime !== false && (time() - $mtime) > $expire_secs;
	}

	/**
	 * Clears the APCu and file caches.
	 *
	 * @return void
	 */
	public static function clear_cache() {
		if (self::is_apcu_available()) {
			apcu_delete(self::CACHE_KEY);
		}

		$cache_file = self::get_cache_file();
		if (is_file($cache_file)) {
			@unlink($cache_file);
		}
		self::notice("Autoloader cache cleared.");
	}

	private static function get_cache_file(): string {
		$cache_dir = trim((string) ($_ENV['auto_loader_cache_path'] ?? ''));
		if ($cache_dir === '') {
			$cache_dir = sys_get_temp_dir() . '/fusionpbx_cache';
		}

		return rtrim($cache_dir, '/') . '/' . self::CACHE_FILE;
	}

	/**
	 * Rebuilds all maps and the cache.
	 *
	 * @return void
	 */
	public function update(): void {
		self::clear_cache();
		$this->reload_classes();
		$this->update_cache();
	}

	/**
	 * Rebuilds the class, interface and inheritance maps, keeping attribute metadata.
	 *
	 * @return void
	 */
	public function rebuild_classes_cache(): void {
		$this->reload_classes(false);
		$this->update_cache();
	}

	/**
	 * Rebuilds attribute metadata, keeping the class maps.
	 *
	 * @param bool $methods_only When true only method attributes are rebuilt.
	 *
	 * @return void
	 */
	public function rebuild_attributes_cache(bool $methods_only = false): void {
		$files = $this->get_scan_files();
		if ($files === null) {
			return;
		}

		$previous         = $this->attributes;
		$this->attributes = self::default_attribute_map();
		foreach ($files as $file) {
			$this->scan_file($file, false, true);
		}

		if ($methods_only) {
			$previous['method'] = $this->attributes['method'];
			$this->attributes   = $previous;
		}

		$this->update_cache();
	}

	/**
	 * Rescans all project files and rebuilds the in-memory maps.
	 *
	 * @param bool $include_attributes When false, attribute metadata is left unchanged.
	 *
	 * @return void
	 */
	public function reload_classes(bool $include_attributes = true): void {
		$files = $this->get_scan_files();
		if ($files === null) {
			return;
		}

		$attributes = $this->attributes;
		$this->reset_maps();
		if (!$include_attributes) {
			$this->attributes = $attributes;
		}

		foreach ($files as $file) {
			$this->scan_file($file, true, $include_attributes);
		}
	}

	private function reset_maps(): void {
		$this->classes     = [];
		$this->interfaces  = [];
		$this->inheritance = [];
		$this->attributes  = self::default_attribute_map();
	}

	/**
	 * Returns the PHP files to scan from the configured project paths and Fusor's own resources.
	 *
	 * @return array|null Null when no project scan paths are configured.
	 */
	private function get_scan_files(): ?array {
		$scan_paths = $_ENV['scan_path'] ?? [];
		if (empty($scan_paths) || !is_array($scan_paths)) {
			self::error("No scan paths defined for auto_loader. Check the environment settings.");
			return null;
		}

		$project_path = defined('PROJECT_ROOT_DIR') ? PROJECT_ROOT_DIR : dirname(__DIR__, 4);
		$fusor_dir    = defined('FUSOR_DIR') ? FUSOR_DIR : dirname(__DIR__, 2);
		$patterns     = [];
		foreach ($scan_paths as $path) {
			$patterns[] = $project_path . $path;
		}
		foreach (['interfaces/*.php', 'traits/*.php', 'classes/*.php', 'classes/*/*.php', 'attributes/*.php'] as $path) {
			$patterns[] = $fusor_dir . '/resources/' . $path;
		}

		$files = [];
		foreach ($patterns as $pattern) {
			foreach (glob($pattern) ?: [] as $file) {
				$files[realpath($file) ?: $file] ??= $file;
			}
		}

		return array_values($files);
	}

	/**
	 * Tokenizes one file and records its class-like declarations and/or attributes.
	 *
	 * @param string $file
	 * @param bool   $index_classes
	 * @param bool   $index_attributes
	 *
	 * @return void
	 */
	private function scan_file(string $file, bool $index_classes, bool $index_attributes): void {
		$tokens = token_get_all((string) @file_get_contents($file));
		$count  = count($tokens);

		$namespace          = '';
		$depth              = 0;
		$current_class      = '';
		$class_depth        = null;
		$next_class         = '';
		$pending_attributes = [];
		$found_declaration  = false;

		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			$id    = is_array($token) ? $token[0] : null;

			if ($token === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
				$depth++;
				if ($next_class !== '') {
					$current_class = $next_class;
					$class_depth   = $depth;
					$next_class    = '';
				}
				continue;
			}

			if ($token === '}') {
				if ($class_depth === $depth) {
					$current_class = '';
					$class_depth   = null;
				}
				$depth = max(0, $depth - 1);
				continue;
			}

			if ($id === T_NAMESPACE) {
				$name_index = $this->next_significant_index($tokens, $i + 1);
				if ($name_index !== null && is_array($tokens[$name_index]) && in_array($tokens[$name_index][0], [T_STRING, T_NAME_QUALIFIED], true)) {
					$namespace = $tokens[$name_index][1];
					$i         = $name_index;
				}
				continue;
			}

			if ($id === T_ATTRIBUTE) {
				array_push($pending_attributes, ...$this->consume_attribute_group($tokens, $i));
				continue;
			}

			if ($id === T_CLASS || $id === T_INTERFACE || $id === T_TRAIT) {
				$previous   = $this->next_significant_index($tokens, $i - 1, -1);
				$name_index = $this->next_significant_index($tokens, $i + 1);
				$is_named   = $name_index !== null && is_array($tokens[$name_index]) && $tokens[$name_index][0] === T_STRING;
				$is_skipped = $previous !== null && is_array($tokens[$previous]) && in_array($tokens[$previous][0], [T_NEW, T_DOUBLE_COLON], true);

				if ($is_named && !$is_skipped) {
					$full_name         = ($namespace !== '' ? $namespace . '\\' : '') . $tokens[$name_index][1];
					$next_class        = $full_name;
					$found_declaration = true;
					if ($index_attributes) {
						$this->add_attributes($pending_attributes, strtolower($token[1]), $full_name, $file, $token[2]);
					}
					if ($index_classes) {
						$this->add_declaration($tokens, $name_index, $id, $full_name, $file);
					}
				}
				$pending_attributes = [];
				continue;
			}

			if ($id === T_FUNCTION) {
				$name_index = $this->next_significant_index($tokens, $i + 1);
				if ($name_index !== null && $tokens[$name_index] === '&') {
					$name_index = $this->next_significant_index($tokens, $name_index + 1);
				}
				if ($index_attributes && $pending_attributes && $name_index !== null && is_array($tokens[$name_index]) && $tokens[$name_index][0] === T_STRING) {
					$name = $tokens[$name_index][1];
					if ($current_class !== '') {
						$this->add_attributes($pending_attributes, 'method', $current_class . '::' . $name, $file, $token[2], $this->extract_method_modifiers($tokens, $i));
					} else {
						$this->add_attributes($pending_attributes, 'function', ($namespace !== '' ? $namespace . '\\' : '') . $name, $file, $token[2]);
					}
				}
				$pending_attributes = [];
				continue;
			}

			// attributes on properties, constants or parameters are not indexed
			if ($id === T_VARIABLE || $id === T_CONST) {
				$pending_attributes = [];
			}
		}

		// IonCube-encoded files expose no declarations, so register them by file name.
		if ($index_classes && !$found_declaration) {
			$this->classes[basename($file, '.php')] ??= $file;
		}
	}

	/**
	 * Records a class-like declaration with its parent and implemented interfaces.
	 *
	 * Names are stored in their declared case and lowercase so legacy lowercase
	 * namespaces continue to resolve.
	 *
	 * @return void
	 */
	private function add_declaration(array $tokens, int $name_index, int $type, string $full_name, string $file): void {
		$lower_name                 = strtolower($full_name);
		$this->classes[$full_name]  = $file;
		$this->classes[$lower_name] = $file;

		$clause = '';
		$names  = ['extends' => [], 'implements' => []];
		for ($j = $name_index + 1; $j < count($tokens) && $tokens[$j] !== '{'; $j++) {
			$token = $tokens[$j];
			if (!is_array($token)) {
				continue;
			}
			if ($token[0] === T_EXTENDS || $token[0] === T_IMPLEMENTS) {
				$clause = $token[0] === T_EXTENDS ? 'extends' : 'implements';
			} else if ($clause !== '' && in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
				$names[$clause][] = ltrim($token[1], '\\');
			}
		}

		if (!empty($names['extends'])) {
			$this->inheritance[$full_name]  = $names['extends'][0];
			$this->inheritance[$lower_name] = $names['extends'][0];
		}

		if ($type !== T_CLASS) {
			return;
		}

		foreach ($names['implements'] as $interface) {
			foreach (array_unique([$interface, strtolower($interface)]) as $key) {
				$this->interfaces[$key] ??= [];
				if (!in_array($full_name, $this->interfaces[$key], true)) {
					$this->interfaces[$key][] = $full_name;
				}
			}
		}
	}

	/**
	 * Stores attribute entries under the given target.
	 *
	 * @return void
	 */
	private function add_attributes(array $attributes, string $target_type, string $target_name, string $file, int $line, array $modifiers = []): void {
		foreach ($attributes as $attribute) {
			$entry = [
				'attribute'   => $attribute['name'],
				'arguments'   => $attribute['arguments'],
				'raw'         => $attribute['raw'],
				'target_type' => $target_type,
				'target'      => $target_name,
				'file'        => $file,
				'line'        => $line,
			];

			if ($target_type === 'method') {
				[$entry['class'], $entry['method']] = explode('::', $target_name, 2);
				$entry['is_static']  = in_array('static', $modifiers, true);
				$entry['visibility'] = array_values(array_intersect(['private', 'protected'], $modifiers))[0] ?? 'public';
			}

			$this->attributes[$target_type][$target_name][] = $entry;
		}
	}

	/**
	 * Reads one #[...] attribute group and returns its attributes.
	 *
	 * @param array $tokens
	 * @param int   $index Index of the T_ATTRIBUTE token, moved to the closing ']'
	 *
	 * @return array<int,array{name:string,arguments:string,raw:string}>
	 */
	private function consume_attribute_group(array $tokens, int &$index): array {
		$parts   = [];
		$current = '';
		$depth   = 1;
		for ($j = $index + 1; $j < count($tokens); $j++) {
			$text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
			if ($text === '[' || $text === '(' || $text === '{' || (is_array($tokens[$j]) && $tokens[$j][0] === T_ATTRIBUTE)) {
				$depth++;
			} else if ($text === ']' || $text === ')' || $text === '}') {
				$depth--;
			}

			if ($depth === 0 || ($depth === 1 && $text === ',')) {
				$parts[] = trim($current);
				$current = '';
				if ($depth === 0) {
					break;
				}
				continue;
			}
			$current .= $text;
		}
		$index = $j;

		$result = [];
		foreach (array_filter($parts, 'strlen') as $part) {
			preg_match('/^([\\\\\w]+)\s*(?:\((.*)\))?$/s', $part, $match);
			$result[] = [
				'name'      => $match[1] ?? $part,
				'arguments' => trim($match[2] ?? ''),
				'raw'       => $part,
			];
		}

		return $result;
	}

	private function next_significant_index(array $tokens, int $index, int $direction = 1): ?int {
		for (; $index >= 0 && $index < count($tokens); $index += $direction) {
			$token = $tokens[$index];
			if (is_array($token) ? !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true) : trim($token) !== '') {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Returns the modifier keywords preceding a function declaration.
	 *
	 * @return array<int,string>
	 */
	private function extract_method_modifiers(array $tokens, int $function_index): array {
		$modifiers = [];
		for ($i = $function_index - 1; $i >= 0; $i--) {
			$token = $tokens[$i];
			if (in_array($token, ['{', '}', ';', ']'], true)) {
				break;
			}
			if (is_array($token) && in_array($token[0], [T_STATIC, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_ABSTRACT, T_FINAL], true)) {
				$modifiers[] = strtolower($token[1]);
			}
		}

		return array_reverse($modifiers);
	}

	private static function default_attribute_map(): array {
		return ['class' => [], 'interface' => [], 'trait' => [], 'function' => [], 'method' => []];
	}

	/**
	 * Returns attribute metadata grouped by target type and target name.
	 *
	 * @param string $target_type Optional target type (class|interface|trait|function|method)
	 * @param string $target_name Optional target name within the selected target type
	 *
	 * @return array
	 */
	public function get_attributes(string $target_type = '', string $target_name = ''): array {
		if ($target_type === '') {
			return $this->attributes;
		}
		if ($target_name === '') {
			return $this->attributes[$target_type] ?? [];
		}

		return $this->attributes[$target_type][$target_name] ?? [];
	}

	/**
	 * Returns the class map, optionally limited to subclasses of $parent.
	 *
	 * @param string $parent
	 *
	 * @return array
	 */
	public function get_class_list(string $parent = ''): array {
		if ($parent === '') {
			return $this->classes;
		}

		return array_filter($this->classes, fn($path, $class_name) => is_subclass_of($class_name, $parent), ARRAY_FILTER_USE_BOTH);
	}

	/**
	 * Returns classes implementing the interface or any interface extending it.
	 *
	 * @param string $interface_name
	 *
	 * @return array
	 */
	public function get_interface_list(string $interface_name): array {
		$result = $this->interfaces[$interface_name] ?? [];
		foreach ($this->get_child_interfaces($interface_name) as $child) {
			$result = array_merge($result, $this->interfaces[$child] ?? []);
		}

		return array_unique($result);
	}

	private function get_child_interfaces(string $interface_name, array &$visited = []): array {
		if (isset($visited[$interface_name])) {
			return [];
		}
		$visited[$interface_name] = true;

		$children = [];
		foreach ($this->inheritance as $name => $parent) {
			if ($parent === $interface_name) {
				$children[] = $name;
				array_push($children, ...$this->get_child_interfaces($name, $visited));
			}
		}

		return $children;
	}

	/**
	 * Returns the interface => implementing classes map.
	 *
	 * @return array
	 */
	public function get_interfaces(): array {
		return $this->interfaces;
	}

	/**
	 * spl_autoload callback.
	 *
	 * @param string $class_name
	 *
	 * @return bool
	 */
	public function loader($class_name): bool {
		$class_name = preg_replace('/[^a-zA-Z0-9_\\\\]/', '', $class_name);
		$key        = isset($this->classes[$class_name]) ? $class_name : strtolower($class_name);

		if (!isset($this->classes[$key])) {
			if (empty($this->missing_class_warnings[$class_name])) {
				$this->missing_class_warnings[$class_name] = true;
				self::debug("class '$class_name' not found in cache");
			}
			return false;
		}

		if ((@include_once $this->classes[$key]) === false) {
			self::error("class '$class_name' registered but include failed (file deleted?). Removed from cache.");
			unset($this->classes[$key]);
			return false;
		}

		return true;
	}

	/**
	 * Returns the syslog threshold from $_ENV['debug_level'], or null when disabled.
	 *
	 * Accepts true/1/debug, info, notice, warning, error; anything else disables logging.
	 *
	 * @return int|null
	 */
	private static function log_threshold(): ?int {
		return match (strtolower(trim((string) ($_ENV['debug_level'] ?? '')))) {
			'true', '1', 'debug' => LOG_DEBUG,
			'info'               => LOG_INFO,
			'notice'             => LOG_NOTICE,
			'warning'            => LOG_WARNING,
			'error'              => LOG_ERR,
			default              => null,
		};
	}

	private static function log(int $level, string $message): void {
		$threshold = self::log_threshold();
		if ($threshold === null || $level > $threshold) {
			return;
		}

		$message = '[auto_loader] ' . $message;
		if (class_exists(\Frytimo\Fusor\resources\classes\fusor_logger::class, false)) {
			\Frytimo\Fusor\resources\classes\fusor_logger::log($level, $message);
		} else {
			syslog($level, $message);
		}
	}

	public static function debug(string $message): void {
		self::log(LOG_DEBUG, $message);
	}

	public static function info(string $message): void {
		self::log(LOG_INFO, $message);
	}

	public static function notice(string $message): void {
		self::log(LOG_NOTICE, $message);
	}

	public static function warning(string $message): void {
		self::log(LOG_WARNING, $message);
	}

	public static function error(string $message): void {
		self::log(LOG_ERR, $message);
	}
}
