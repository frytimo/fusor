# resources/classes/fusor_uopz.php

## Summary
- Classes/Interfaces/Traits: fusor_uopz
- Functions/Methods: 14

## Classes
- fusor_uopz

## Functions and Methods
- register_discovered_hooks
- get_handlers — Reflect each discovered handler once.
- install_hook — Install an entry hook or a return wrapper.
- apply_runtime_function — Add or remove a runtime function only when needed.
- resolve_target
- build_context
- invoke_handler
- invoke_original_target
- unset_return_wrapper
- restore_return_wrapper
- call_uopz
- target_name
- callable_key
- log_once

## Key Responsibilities
- Discover uopz-backed attributes from the Fusor registry
- Install entry hooks and exit wrappers
- Register or remove runtime helper functions
- Fail open and log errors through `fusor_logger` when uopz is missing or incomplete

## Bootstrap integration

This class is called from `resources/bootstrap/130-hooks.php` after the normal discovery stage.

## Verified demo example

```bash
php /var/www/fusionpbx/tests/fusor_uopz_smoke.php
```

Current verified behaviors in this workspace:

- exit hook decoration is active
- runtime function registration is active
- syslog logging is active

## Related example classes

- `app/fusor_example/resources/classes/fusor_uopz_demo.php`
- `app/fusor/resources/attributes/on_method.php`
- `app/fusor/resources/attributes/runtime_function.php`

## Source
- ../resources/classes/fusor_uopz.php
