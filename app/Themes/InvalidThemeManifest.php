<?php

namespace App\Themes;

use RuntimeException;

/**
 * A theme.json that can't be used. The message is shown to the admin.
 */
class InvalidThemeManifest extends RuntimeException {}
