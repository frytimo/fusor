# resources/classes/fusor_discovery.php

## Summary
- Classes/Interfaces/Traits: fusor_discovery
- Functions/Methods: 10

## Classes
- fusor_discovery

## Functions and Methods
- discover_attributes — Build the registry from the auto_loader attribute map (memoized per request).
- get_registry
- get_attributes
- get_by_target_type
- get_methods
- clear_cache — Reset the in-request registry.
- filter_by_name
- normalize_entry
- reflect_arguments — Read positional and named attribute arguments with `ReflectionAttribute::getArguments()`.
- get_short_name

## Runtime behavior note
The registry is derived from the auto_loader attribute cache, so it has no cache of its own. Pass `force_refresh` to rebuild it.

## Source
- ../resources/classes/fusor_discovery.php
