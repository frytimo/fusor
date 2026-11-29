# resources/fusor

## Summary
- Classes/Interfaces/Traits: None
- Functions/Methods: 3

## Functions
- fusor_resolve_dir — Locate the Fusor root directory.
- fusor_restart_php_fpm — Restart the installed php-fpm service so preloaded classes are refreshed.
- fusor_cli — Parse options with `getopt()` and run the requested action.

## Options
- `-h`, `--help` — Show help.
- `-v`, `--version` — Show the version.
- `-u`, `--update-cache` (default) — Rebuild the class and attribute caches, then restart php-fpm.
- `-r`, `--rebuild-cache[=target]` — Rebuild `all`, `classes` (aliases `interfaces`, `inheritance`), `attributes`, or `methods`, then restart php-fpm.

## Source
- ../resources/fusor
