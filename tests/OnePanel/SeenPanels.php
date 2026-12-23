<?php

declare(strict_types=1);

namespace Sunrice\Tests\OnePanel;

use Sunrice\Admin\Panel;

/** Which panel `app(Panel::class)` was at each place that asked, in order. */
final class SeenPanels
{
    /** @var array<string, Panel> */
    public static array $seen = [];

    public static function see(string $where): void
    {
        self::$seen[$where] = app(Panel::class);
    }
}
