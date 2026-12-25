<?php

namespace App\Import\WordPress;

use RuntimeException;

/**
 * A file that was not fetched from the old site. The message goes into the
 * report.
 */
final class MediaRefused extends RuntimeException {}
