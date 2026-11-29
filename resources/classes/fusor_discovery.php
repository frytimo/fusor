<?php

namespace Frytimo\Fusor\resources\classes;

use auto_loader;

/**
 * Normalizes the attribute metadata indexed by auto_loader into a registry.
 *
 * The registry is built once per request; pass $force_refresh to rebuild it.
 */
class fusor_discovery {
	private const EMPTY_REGISTRY = ['all' => [], 'by_target_type' => [], 'methods' => []];

	private static array $registry = self::EMPTY_REGISTRY;
	private static bool $discovered = false;

	/**
	 * Builds the registry from the auto_loader attribute map.
	 *
	 * @param auto_loader $auto_loader
	 * @param bool        $force_refresh Rebuild even when already discovered in this request.
	 *
	 * @return void
	 */
	public static function discover_attributes(auto_loader $auto_loader, bool $force_refresh = false): void {
		if (self::$discovered && !$force_refresh) {
			return;
		}

		self::$registry = self::EMPTY_REGISTRY;
		foreach ($auto_loader->get_attributes() as $target_type => $targets) {
			foreach ($targets as $target_name => $entries) {
				foreach (array_values($entries) as $position => $entry) {
					$normalized = self::normalize_entry((string) $target_type, (string) $target_name, $entry, $position);
					self::$registry['all'][] = $normalized;
					self::$registry['by_target_type'][$target_type][] = $normalized;
					if ($target_type === 'method') {
						self::$registry['methods'][] = $normalized;
					}
				}
			}
		}
		self::$discovered = true;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function get_registry(): array {
		return self::$registry;
	}

	/**
	 * Returns all discovered attributes, optionally filtered by attribute name.
	 *
	 * @param string $attribute_name Fully-qualified or short attribute name (case-insensitive)
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_attributes(string $attribute_name = ''): array {
		return self::filter_by_name(self::$registry['all'], $attribute_name);
	}

	/**
	 * @param string $target_type
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_by_target_type(string $target_type): array {
		return self::$registry['by_target_type'][trim($target_type)] ?? [];
	}

	/**
	 * Returns method entries, optionally filtered by attribute name.
	 *
	 * @param string $attribute_name Fully-qualified or short attribute name (case-insensitive)
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_methods(string $attribute_name = ''): array {
		return self::filter_by_name(self::$registry['methods'], $attribute_name);
	}

	/**
	 * Empties the registry so the next discover_attributes() call rebuilds it.
	 *
	 * @return void
	 */
	public static function clear_cache(): void {
		self::$registry   = self::EMPTY_REGISTRY;
		self::$discovered = false;
	}

	private static function filter_by_name(array $entries, string $attribute_name): array {
		$full = strtolower(trim($attribute_name, " \n\r\t\v\x00\\"));
		if ($full === '') {
			return $entries;
		}
		$short = strtolower(self::get_short_name($full));

		return array_values(array_filter($entries, static fn(array $entry): bool =>
			strtolower($entry['attribute']) === $full || strtolower($entry['attribute_short']) === $short
		));
	}

	/**
	 * Normalizes one auto_loader entry.
	 *
	 * @param string $target_type
	 * @param string $target_name
	 * @param array  $entry
	 * @param int    $position Index of the entry among the target's attributes, in source order
	 *
	 * @return array<string,mixed>
	 */
	private static function normalize_entry(string $target_type, string $target_name, array $entry, int $position = 0): array {
		$attribute_name = (string) ($entry['attribute'] ?? '');
		$class_name     = (string) ($entry['class'] ?? '');
		$method_name    = (string) ($entry['method'] ?? '');
		if ($target_type === 'method' && ($class_name === '' || $method_name === '') && str_contains($target_name, '::')) {
			[$class_name, $method_name] = explode('::', $target_name, 2);
		}

		return [
			'attribute'       => $attribute_name,
			'attribute_short' => self::get_short_name($attribute_name),
			'target_type'     => $target_type,
			'target'          => $target_name,
			'class'           => $class_name,
			'method'          => $method_name,
			'is_static'       => (bool) ($entry['is_static'] ?? false),
			'visibility'      => (string) ($entry['visibility'] ?? 'public'),
			'arguments'       => self::reflect_arguments($target_type, $target_name, $attribute_name, $position),
			'arguments_raw'   => (string) ($entry['arguments'] ?? ''),
			'raw'             => (string) ($entry['raw'] ?? ''),
			'file'            => (string) ($entry['file'] ?? ''),
			'line'            => (int) ($entry['line'] ?? 0),
		];
	}

	/**
	 * Returns the attribute's arguments as evaluated by PHP: positional arguments
	 * under integer keys and named arguments under their names.
	 *
	 * Returns an empty array when the target cannot be reflected.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function reflect_arguments(string $target_type, string $target_name, string $attribute_name, int $position): array {
		try {
			$reflection = match ($target_type) {
				'method'   => new \ReflectionMethod($target_name),
				'function' => new \ReflectionFunction($target_name),
				default    => new \ReflectionClass($target_name),
			};
			$attribute = $reflection->getAttributes()[$position] ?? null;
			if ($attribute === null || strcasecmp(self::get_short_name($attribute->getName()), self::get_short_name($attribute_name)) !== 0) {
				return [];
			}

			return $attribute->getArguments();
		} catch (\Throwable $exception) {
			return [];
		}
	}

	private static function get_short_name(string $name): string {
		$position = strrpos($name, '\\');

		return $position === false ? $name : substr($name, $position + 1);
	}
}
