<?php

// Global Namespace for Fusor

// Replace the FusionPBX auto_loader with Fusor's version, which also indexes attributes.
// FusionPBX's resources/require.php skips its own loader when the class already exists.
require_once FUSOR_DIR . '/resources/classes/auto_loader.php';

global $autoload;
$autoload = new auto_loader($_ENV['cache'] ?? true);
