<?php

namespace App\AiApps\SignIn;

use RuntimeException;

/**
 * An app asked to connect in a way that can't be answered by sending the
 * browser back to it, because where "back" is isn't known to be right. The
 * message is for the person, on the page they are on.
 */
final class ConnectRefused extends RuntimeException {}
