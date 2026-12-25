<?php

namespace App\Net;

use RuntimeException;

/**
 * An address that was not fetched, or whose answer was not accepted. The
 * message is a sentence for the person or program that gave the address.
 */
final class FetchRefused extends RuntimeException {}
