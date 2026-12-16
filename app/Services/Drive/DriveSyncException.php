<?php

namespace App\Services\Drive;

use RuntimeException;

/**
 * A Drive sync failure with an operator-visible, exact message.
 * Messages must never contain credentials, tokens or file contents.
 */
class DriveSyncException extends RuntimeException {}
