<?php

declare(strict_types=1);

namespace Sunrice\Admin\Ai;

use RuntimeException;

/**
 * A code backup couldn't be written or restored. When writing one fails,
 * the change it was for must not happen. The message is for the agent.
 *
 * @api
 */
final class CodeBackupFailed extends RuntimeException {}
