<?php

namespace App\Import\WordPress;

use RuntimeException;

/**
 * The file can't be read as a WordPress export. The message is for the
 * person who chose the file.
 */
final class WxrException extends RuntimeException {}
