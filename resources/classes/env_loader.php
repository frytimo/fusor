<?php

/*
  FusionPBX
  Version: MPL 1.1

  The contents of this file are subject to the Mozilla Public License Version
  1.1 (the "License"); you may not use this file except in compliance with
  the License. You may obtain a copy of the License at
  http://www.mozilla.org/MPL/

  Software distributed under the License is distributed on an "AS IS" basis,
  WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
  for the specific language governing rights and limitations under the
  License.

  The Original Code is FusionPBX
*/

/**
 * Loads a Fusor .env (INI syntax) file into $_ENV and the process environment.
 */
class env_loader {

	/**
	 * Parsed .env settings. INI sections are flattened.
	 *
	 * @var array
	 */
	private static array $env_settings = [];

	/**
	 * Loads and parses the given .env file.
	 *
	 * @param string $env_file
	 *
	 * @return void
	 */
	public static function load_env_file(string $env_file): void {
		$parsed = is_file($env_file) ? @parse_ini_file($env_file, false, INI_SCANNER_RAW) : false;
		self::$env_settings = is_array($parsed) ? $parsed : [];
	}

	/**
	 * Sets parsed values into $_ENV and the process environment.
	 *
	 * Dotted keys (scan_path.0, scan_path.1, ...) become nested arrays.
	 * Existing values (such as CLI-provided env vars) are preserved.
	 *
	 * @return void
	 */
	public static function set_env(): void {
		foreach (self::$env_settings as $key => $value) {
			if (!is_string($key) || !is_scalar($value) || getenv($key) !== false) {
				continue;
			}

			$value = self::normalize_env_value($key, (string) $value);

			if (str_contains($key, '.')) {
				[$parent, $child] = explode('.', $key, 2);
				if (isset($_ENV[$parent]) && !is_array($_ENV[$parent])) {
					continue;
				}

				$child = ctype_digit($child) ? (int) $child : $child;
				if (array_key_exists($child, $_ENV[$parent] ?? [])) {
					continue;
				}

				$_ENV[$parent][$child] = $value;
			} else {
				if (array_key_exists($key, $_ENV)) {
					continue;
				}

				$_ENV[$key] = $value;
			}

			@putenv($key . '=' . $value);
		}
	}

	/**
	 * Strips quotes and trailing commas from path list values.
	 *
	 * @param string $key
	 * @param string $value
	 *
	 * @return string
	 */
	private static function normalize_env_value(string $key, string $value): string {
		$base_key = explode('.', $key, 2)[0];
		if ($base_key !== 'scan_path' && $base_key !== 'project_path') {
			return $value;
		}

		return trim(rtrim(trim($value), ','), " \n\r\t\v\x00\"'");
	}
}
