<?php

namespace Frytimo\Fusor\resources\classes;

/**
 * Version 4 UUID value object.
 */
class uuid implements \Stringable {
	private string $uuid;

	/**
	 * Use the given UUID when valid, otherwise generate a new random (v4) UUID.
	 *
	 * @param string $uuid
	 */
	public function __construct(string $uuid = '') {
		$this->uuid = static::is_uuid($uuid) ? $uuid : static::generate();
	}

	public function __toString(): string {
		return $this->uuid;
	}

	/**
	 * Returns true for a 36-character hyphenated or 32-character hex UUID.
	 *
	 * @param string|self $uuid
	 *
	 * @return bool
	 */
	public static function is_uuid(string|self $uuid): bool {
		return preg_match('/^(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-f]{32})$/i', (string) $uuid) === 1;
	}

	/**
	 * Generate a random RFC 4122 version 4 UUID.
	 *
	 * @return string
	 */
	public static function generate(): string {
		$bytes = random_bytes(16);
		$bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
		$bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}
}
