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
                // Keep asking until FlightAware has caught up with a takeoff the live feed saw first
                return !empty($flight["sighted"]) || self::landing($flight) - $now <= 20 * 60 ? 5 * 60 : 15 * 60;
            case "taxiing":
            case "landed":
                return 5 * 60;
        }
        $wait = self::departure($flight) - $now;
        if ($wait > 3 * 3600) {
            // Sleep until three hours before departure, but no more than four hours at a time
            return min(4 * 3600, max(1800, $wait - 3 * 3600));
        }
        if ($wait > 40 * 60) { return 40 * 60; }
        return $wait > 0 ? 10 * 60 : 5 * 60;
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

    /**
     * Whether the live feed shows this flight, and not the aircraft's previous one, in the air. The
     * callsign settles it. Without one, he must be climbing away at about the right time.
     */
    public static function hasLeft(array $live, array $flight, array $from, int $now): bool
    {
        if ($live["ground"]) { return false; }
        $phase = self::phase($flight, $now);
        if ($phase === "taxiing") { return true; }
        if ($phase !== "scheduled") { return false; }
        if (!empty($flight["callsign"]) && !empty($live["callsign"])) { return $flight["callsign"] === $live["callsign"]; }
        return $now >= self::departure($flight) - 15 * 60 && self::contradicts($live, $phase, $from);
    }

    /** Whether the live feed shows him down. Not just after takeoff, when a stray reading is likelier. */
    public static function hasLanded(array $live, array $flight, int $now): bool
    {
        return $live["ground"] && self::phase($flight, $now) === "airborne" && $live["time"] > $flight["off"]["actual"] + 10 * 60;
    }

    /**
     * When he left the ground or touched down: the first reading in the live trail to match the
     * latest. Only looks back a few minutes, as the trail can include the aircraft's previous flight.
     */
    public static function changedAt(array $live, array $trail): int
    {
        $since = $live["time"];
        foreach (array_reverse($trail) as $point) {
            if ($live["time"] - $point[5] > 3 * 60) { break; }
            if (($point[2] === 0) !== $live["ground"]) { return $since; }
            $since = min($since, $point[5]);
        }
        return $live["time"];
    }

    /**
     * When he stopped at the gate, or null if he hasn't. Crews switch the transponder off there, so
     * stopping and going quiet means parked. Still transmitting could just be a queue on the
     * taxiway, so that takes longer to be sure of.
     */
    public static function parkedSince(array $track, array $flight, int $now): ?int
    {
        if (self::phase($flight, $now) !== "landed") { return null; }
        $since = $last = null;
        foreach ($track as $point) {
            if ($point[5] <= $flight["on"]["actual"]) { continue; }
            $since = $point[2] === 0 && $point[3] <= 1 ? $since ?? $point[5] : null;
            $last = $point[5];
        }
        return $since !== null && ($now - $last >= 2 * 60 || $now - $since >= 5 * 60) ? $since : null;
    }

    /**
     * Fills in what's been seen on the live feed until FlightAware reports its own times.
     * @param ?array $seen the registration, and when it was seen "off" the ground, "on" it and "in" at the gate
     */
    public static function withSighting(?array $flight, ?array $seen): ?array
    {
        if (!$flight || !$seen || $flight["registration"] !== $seen["registration"]) { return $flight; }
        foreach (["off", "on", "in"] as $event) {
            if ($flight[$event]["actual"] || empty($seen[$event])) { continue; }
            $flight[$event]["actual"] = $seen[$event];
            $flight["sighted"] = true;
        }
        return $flight;
    }

    /** Moves on any estimate that has passed without happening: he can't be about to land a minute ago. */
    public static function withoutPassed(array $flight, int $now): array
    {
        if (!in_array(self::phase($flight, $now), self::ACTIVE)) { return $flight; }
        $earliest = (int) ceil($now / 60) * 60;
        foreach (["off", "on", "in"] as $event) {
            if ($flight[$event]["actual"] || !$flight[$event]["estimated"]) { continue; }
            $flight[$event]["estimated"] = max($flight[$event]["estimated"], $earliest);
            if ($event === "on") { $earliest = $flight["on"]["estimated"] + 3 * 60; } // the least it takes to reach the gate
        }
        return $flight;
    }

    /**
     * Replaces an arrival estimate that doesn't fit where the aircraft is. Only for the last 300 nm:
     * further out, FlightAware knows more about the winds and route than distance and speed can say.
     * @param array $point the latest track point
     */
    public static function correctArrival(array $flight, array $point, array $to): array
    {
        $left = self::distance($point[1], $point[0], $to["lat"], $to["lon"]);
        if ($left > 300) { return $flight; }

        // The last 100 nm average about 270 kts with the descent and approach, plus a little for the turns
        $seconds = 120 + 3600 * (min($left, 100) / 270 + max(0, $left - 100) / max(350, $point[3]));
        // Lined up with the airport and close in, there's only the final approach to go
        $bearing = rad2deg(atan2(($to["lon"] - $point[0]) * cos(deg2rad($to["lat"])), $to["lat"] - $point[1]));
        $linedUp = $point[4] !== null && cos(deg2rad($bearing - $point[4])) > cos(deg2rad(30));
        if ($left < 15 && $linedUp) { $seconds = 3600 * $left / min(160, max(100, $point[3])); }
        $expected = (int) round($point[5] + $seconds);

        $on = $flight["on"]["estimated"];
        $in = $flight["in"]["estimated"];
        $taxi = $on && $in ? min(15 * 60, max(3 * 60, $in - $on)) : 5 * 60;
        $wrong = !$on || abs($on - $expected) > 30 + 0.1 * $seconds;
        if ($wrong) { $on = $flight["on"]["estimated"] = $expected; }
        if ($wrong || !$in || $in < $on + 60) { $flight["in"]["estimated"] = $on + $taxi; }
        return $flight;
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
