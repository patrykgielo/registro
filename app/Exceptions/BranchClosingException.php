<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A step of closing a branch was refused. The message says why, in words for the panel user.
 */
class BranchClosingException extends RuntimeException {}
