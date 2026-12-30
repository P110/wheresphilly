<?php

/**
 * Whether anyone has the page open, so paid calls can wait until someone does. Opening the page
 * marks it; live.php keeps it marked while the page is polling.
 */
class Viewers
{
    const FILE = __DIR__ . "/../viewed";
    const LINGER = 90; // longer than the page's slowest poll, and than the gap between cron runs

    public static function present(): bool
    {
        clearstatcache(true, self::FILE);
        return is_file(self::FILE) && time() - filemtime(self::FILE) < self::LINGER;
    }

    public static function mark(): void { touch(self::FILE); }
}
