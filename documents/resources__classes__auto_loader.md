# resources/classes/auto_loader.php

## Summary
- Classes/Interfaces/Traits: auto_loader
- Functions/Methods: 34

## Classes
- auto_loader

## Public API
- __construct
- load_cache / update_cache / is_cache_expired / clear_cache (static)
- update — Rebuild class and attribute maps and write the cache.
- rebuild_classes_cache
- rebuild_attributes_cache
- reload_classes
- get_attributes — Map of `class`, `interface`, `trait`, `function`, and `method` attributes.
- get_class_list
- get_interface_list
- get_interfaces
- loader
- debug / info / notice / warning / error (static logging helpers)

## Internal Methods
- is_apcu_available, get_cache_file, reset_maps, get_scan_files
- scan_file — One tokenizer pass per file that records class/interface/trait/enum declarations and attributes.
- add_declaration, add_attributes, consume_attribute_group, next_significant_index, extract_method_modifiers
- default_attribute_map, get_child_interfaces, log_threshold, log

## Runtime behavior note
Classes, interfaces, inheritance, and attributes are stored in one cache payload (version 8):
- APCu key `autoloader_cache` when APCu is available.
- Otherwise the file `autoloader_cache.php` in `$_ENV['auto_loader_cache_path']` (default `sys_get_temp_dir()/fusionpbx_cache`).

Logging goes through `fusor_logger` once it is loaded; before that it falls back to `syslog`.

## Source
- ../resources/classes/auto_loader.php
