# resources/classes/fusor_dispatcher.php

## Summary
- Classes/Interfaces/Traits: fusor_dispatcher (namespace: Frytimo\Fusor\resources\classes)
- Functions/Methods: 11

## Classes
- fusor_dispatcher

## Functions and Methods
- register_listener — Register a callable listener for a named event with optional priority.
- get_listener_key — (private) Build a stable key for deduplication of listener storage.
- clear_listeners — Remove all registered listeners.
- has_listeners — Check if any listeners are registered for an event name (supports wildcards).
- register_discovered_listeners — Auto-register `#[on]` attributed static methods (`on_method` and `runtime_function` are handled by `fusor_uopz`).
- dispatch — Dispatch a fusor_event to all matching listeners (exact and wildcard) in one priority order, highest first.
- dispatch_on_output — Capture page output once and dispatch the given events with `html` at shutdown.
- flush_output — (internal) Shutdown handler for `dispatch_on_output`.
- dispatch_render_events — Dispatch `before_render_{page}` and register `after_render_{page}`.
- get_matching_listeners — (private)
- event_matches — (private) fnmatch-based pattern matching with directory wildcard support.

## Bootstrap
- Called from `resources/bootstrap/110-discovery.php`, `resources/bootstrap/120-dispatch.php`, and `http_route_hook_dispatcher`.

## Source
- ../resources/classes/fusor_dispatcher.php
