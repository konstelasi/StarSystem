<?php

namespace App\Entries;

use RuntimeException;

/**
 * A module's page check threw, so nothing is known about the page. PageChecks
 * has already noted which module and why.
 */
final class PageCheckFailed extends RuntimeException {}
