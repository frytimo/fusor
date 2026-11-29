<?php

/**
 * Dispatches before_render_{page} now and after_render_{page} with the page html
 * once the page has finished. See fusor_dispatcher::dispatch_render_events().
 */
\Frytimo\Fusor\resources\classes\fusor_dispatcher::dispatch_render_events((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
