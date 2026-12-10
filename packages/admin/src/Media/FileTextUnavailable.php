<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use RuntimeException;

/**
 * A file's text can't be read; the message says why, for the agent.
 *
 * @internal
 */
final class FileTextUnavailable extends RuntimeException {}
