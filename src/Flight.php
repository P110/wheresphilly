<?php

/** Pure decisions about a flight: what stage it's at, and when it's worth paying to look again. */
class Flight
{
    const ACTIVE = ["taxiing", "airborne", "landed"];
    const DONE = ["arrived", "cancelled"];

    public static function phase(?array $flight, int $now): string
    {
        if ($flight === null) { return "unlisted"; }
        if ($flight["cancelled"]) { return "cancelled"; }
        if ($flight["in"]["actual"]) { return "arrived"; }
        // The gate-arrival time sometimes never turns up, so don't leave him taxiing forever
        if ($flight["on"]["actual"]) { return $now - $flight["on"]["actual"] > 45 * 60 ? "arrived" : "landed"; }
        if ($flight["off"]["actual"]) { return $now > self::landing($flight) + 3 * 3600 ? "unknown" : "airborne"; }
        if ($flight["out"]["actual"]) { return $now - $flight["out"]["actual"] > 3 * 3600 ? "unknown" : "taxiing"; }
        return $now > self::departure($flight) + 4 * 3600 ? "unknown" : "scheduled";
    }

    /** Seconds to wait between AeroAPI status checks, or null if there's nothing more to learn. */
    public static function statusInterval(?array $flight, int $now): ?int
    {
        switch (self::phase($flight, $now)) {
            case "arrived":
            case "cancelled":
                return null;
            case "unlisted":
                return 2 * 3600;
            case "unknown":
                return $now < self::departure($flight) + 12 * 3600 ? 3600 : null;
            case "airborne":
                return self::landing($flight) - $now <= 20 * 60 ? 5 * 60 : 15 * 60;
            case "taxiing":
            case "landed":
                return 5 * 60;
        }
        $wait = self::departure($flight) - $now;
        if ($wait > 3 * 3600) {
            // Sleep until three hours before departure, but no more than four hours at a time
            return min(4 * 3600, max(1800, $wait - 3 * 3600));
        }
        return $wait > 40 * 60 ? 40 * 60 : 10 * 60;
    }

    /** Whether live positions are useful: while moving, and as the aircraft gets ready beforehand. */
    public static function wantsPosition(?array $flight, int $now): bool
    {
        if ($flight === null || !$flight["registration"]) { return false; }
        $phase = self::phase($flight, $now);
        return in_array($phase, self::ACTIVE) || ($phase === "scheduled" && self::isSoon($flight, $now));
    }

    /** Within the couple of hours before departure, when the details start to matter. */
    public static function isSoon(array $flight, int $now): bool
    {
        return self::departure($flight) - $now < 2 * 3600;
    }

    /**
     * Whether the live feed contradicts the last status, which is worth paying to clear up. Before
     * departure the aircraft may still be flying in, so only climbing away from the airport counts.
     */
    public static function contradicts(array $live, string $phase, array $from): bool
    {
        switch ($phase) {
            case "airborne":
                return $live["ground"];
            case "taxiing":
                return !$live["ground"];
            case "scheduled":
                return !$live["ground"] && ($live["climb"] ?? 0) > 300 && isset($from["lat"])
                    && self::distance($live["lat"], $live["lon"], $from["lat"], $from["lon"]) < 60;
        }
        return false;
    }

    public static function departure(array $flight): int
    {
        return $flight["out"]["estimated"] ?? $flight["off"]["estimated"] ?? 0;
    }

    private static function landing(array $flight): int
    {
        return $flight["on"]["estimated"] ?? $flight["in"]["estimated"] ?? $flight["off"]["actual"] + 5 * 3600;
    }

    /** Share of the route covered, 0-100, from great-circle distances to each end. */
    public static function progress(array $point, array $from, array $to): int
    {
        $flown = self::distance($from["lat"], $from["lon"], $point[1], $point[0]);
        $left = self::distance($point[1], $point[0], $to["lat"], $to["lon"]);
        return $flown + $left > 0 ? (int) round(100 * $flown / ($flown + $left)) : 0;
    }

    /** Great-circle distance in nautical miles. */
    public static function distance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;
        return 2 * 3440.065 * asin(min(1, sqrt($a)));
    }
}
