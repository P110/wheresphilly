<?php

/**
 * One pass of the tracker. Designed to be run every minute: each source has its own schedule, so
 * most runs make no requests at all.
 */
class Tracker
{
    const ROSTER_INTERVAL = 30 * 60;
    const ROSTER_RETRY = 5 * 60;
    const STATUS_MIN_GAP = 3 * 60;
    const STATUS_RETRY = 10 * 60;
    const TRACK_INTERVAL = 10 * 60;
    const POSITION_STALE = 5 * 60;
    const ROUTE_ATTEMPTS = 2;
    const ROUTE_INTERVAL = 30 * 60;
    const WEATHER_INTERVAL = 15 * 60;

    private $config;
    private $state;
    private $now;
    private $force;
    private $today;
    private $airports;
    private $api;
    private $feed;
    private $log = [];

    public function __construct(array $config, array $state, int $now, bool $force = false)
    {
        $this->config = $config;
        $this->state = $state + ["roster" => null, "sectors" => [], "aircraft" => [], "weather" => [], "spend" => [], "errors" => []];
        $this->now = $now;
        $this->force = $force;
        $this->today = date("Y-m-d", $now);
        $this->airports = json_decode(file_get_contents(__DIR__ . "/../data/airports.json"), true);
        $this->api = new AeroApi($config["fa_apikey"] ?? "", (float) ($config["monthly_budget_usd"] ?? 5), $this->state["spend"]);
        $this->feed = new LiveFeed(__DIR__ . "/..", $config["adsb_lol_key"] ?? null);
        unset($this->state["photos"], $this->state["adsb"]); // from earlier versions
    }

    public function run(): void
    {
        $this->attempt("roster", function () { $this->refreshRoster(); });

        $duties = $this->currentFlights();
        foreach ($duties as $duty) {
            $this->attempt("status", function () use ($duty) { $this->refreshStatus($duty); });
        }
        foreach ($duties as $duty) {
            $this->refreshPosition($duty);
            $this->refreshExtras($duty);
        }
        $this->attempt("weather", function () use ($duties) { $this->refreshWeather($duties); });

        // Forget sectors that have rolled off the board
        $keys = array_column($duties, "key");
        $this->state["sectors"] = array_intersect_key($this->state["sectors"], array_flip($keys));
        $this->state["aircraft"] = array_slice($this->state["aircraft"], -50, null, true);
    }

    public function state(): array { return $this->state; }

    public function log(): array { return $this->log; }

    /** Runs one source without letting its failure take down the others. */
    private function attempt(string $source, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $this->state["errors"][$source] = ["at" => $this->now, "message" => $e->getMessage()];
            $this->log[] = "$source: {$e->getMessage()}";
        }
    }

    // ---------------------------------------------------------------- Fetching

    private function refreshRoster(): void
    {
        $roster = $this->state["roster"];
        if (!$this->force && $roster !== null && $this->now < $roster["next_check"] && $roster["parsed_for"] === $this->today) {
            return;
        }
        // Set the retry first so a failure waits its turn and keeps showing the last good roster
        if ($roster !== null) {
            $this->state["roster"]["next_check"] = $this->now + self::ROSTER_RETRY;
            $this->state["roster"]["parsed_for"] = $this->today;
        }
        $parsed = Roster::parse(Roster::rows(Roster::download($this->config["onedrive_link"])), $this->today);
        $this->state["roster"] = $parsed + [
            "fetched" => $this->now,
            "next_check" => $this->now + self::ROSTER_INTERVAL,
            "parsed_for" => $this->today,
        ];
        unset($this->state["errors"]["roster"]);
        $this->log[] = "roster updated";
    }

    /** Today's sectors, plus any from yesterday that were still going at midnight. */
    private function currentFlights(): array
    {
        $yesterday = date("Y-m-d", strtotime("{$this->today} -1 day"));
        $flights = [];
        foreach ([$yesterday, $this->today] as $date) {
            foreach ($this->state["roster"]["days"][$date] ?? [] as $duty) {
                if ($duty["kind"] !== "flight") { continue; }
                if ($date === $yesterday) {
                    $flight = $this->state["sectors"][$duty["key"]]["flight"] ?? null;
                    $phase = Flight::phase($flight, $this->now);
                    if ($phase !== "scheduled" && !in_array($phase, Flight::ACTIVE)) { continue; }
                }
                $flights[] = $duty;
            }
        }
        return $flights;
    }

    private function refreshStatus(array $duty, bool $urgent = false): void
    {
        $entry = $this->state["sectors"][$duty["key"]] ?? ["flight" => null, "checked" => 0, "track" => []];
        $age = $this->now - $entry["checked"];
        $interval = $entry["checked"] === 0 ? 0 : Flight::statusInterval($entry["flight"], $this->now);
        $due = $this->force || $this->now >= ($entry["retry_at"] ?? PHP_INT_MAX) || ($interval !== null && $age >= $interval) || ($urgent && $age >= self::STATUS_MIN_GAP);
        if (!$due) { return; }

        // Saved up front: if the call below throws, this is what schedules the next attempt
        $entry["checked"] = $this->now;
        $this->state["sectors"][$duty["key"]] = ["retry_at" => $this->now + self::STATUS_RETRY] + $entry;
        unset($entry["retry_at"]);
        // Keep the last known details if the flight briefly vanishes from the listing
        $entry["flight"] = $this->api->flight($duty) ?? $entry["flight"];
        $this->state["sectors"][$duty["key"]] = $entry;
        unset($this->state["errors"]["status"]);
        $this->log[] = "{$duty['code']} status: " . Flight::phase($entry["flight"], $this->now);
    }

    private function refreshPosition(array $duty): void
    {
        $entry = &$this->state["sectors"][$duty["key"]];
        if (!Flight::wantsPosition($entry["flight"] ?? null, $this->now)) { return; }

        $feed = $this->feed->get($entry["flight"]["registration"]);

        // Seeing him take off or land is a better cue for a paid status check than any timer
        $phase = Flight::phase($entry["flight"], $this->now);
        if ($feed["live"] !== null && Flight::contradicts($feed["live"], $phase, $this->place($duty["origin"]))) {
            $this->attempt("status", function () use ($duty) { $this->refreshStatus($duty, true); });
            $phase = Flight::phase($entry["flight"], $this->now);
        }
        if (!in_array($phase, Flight::ACTIVE)) { return; }

        // The feed's trail can reach back to the aircraft's previous flight
        $start = $entry["flight"]["out"]["actual"] ?? $entry["flight"]["off"]["actual"] ?? $this->now;
        $trail = array_filter($feed["trail"], function ($point) use ($start) { return $point[5] >= $start; });
        $entry["track"] = self::merge($entry["track"], $trail);

        // Fill the start of the trail, and any stretch where adsb.lol has no receivers, from AeroAPI
        $last = end($entry["track"]) ?: null;
        $gap = empty($entry["backfilled"]) || $last === null || $this->now - $last[5] > self::POSITION_STALE;
        $trackAge = $this->now - ($entry["track_checked"] ?? 0);
        if ($phase === "airborne" && $gap && $trackAge >= self::TRACK_INTERVAL) {
            $entry["track_checked"] = $this->now;
            $this->attempt("track", function () use (&$entry) {
                $points = $this->api->track($entry["flight"]["id"]);
                $entry["track"] = self::merge($entry["track"], $points);
                $entry["backfilled"] = count($points) > 0;
                $this->log[] = "track filled with " . count($points) . " points";
            });
        }
    }

    /** Details that only need fetching once or twice per flight. */
    private function refreshExtras(array $duty): void
    {
        $entry = &$this->state["sectors"][$duty["key"]];
        $flight = $entry["flight"] ?? null;
        $phase = Flight::phase($flight, $this->now);
        $registration = $flight["registration"] ?? null;

        if ($registration && !array_key_exists($registration, $this->state["aircraft"])) {
            $this->attempt("aircraft", function () use ($registration) {
                $this->state["aircraft"][$registration] = FreeSources::aircraft($registration);
            });
        }
        if (!in_array($phase, Flight::ACTIVE) && !($phase === "scheduled" && Flight::isSoon($flight, $this->now))) { return; }

        // Marked before the call, so a failure isn't retried (and paid for) every minute
        if ($registration && ($entry["day_for"] ?? null) !== $registration) {
            $entry["day_for"] = $registration;
            $this->attempt("aircraft day", function () use (&$entry, $registration, $duty) {
                $entry["aircraft_day"] = $this->api->aircraftDay($registration, $duty["date"]);
            });
        }

        $attempts = $entry["route_attempts"] ?? 0;
        $routeAge = $this->now - ($entry["route_checked"] ?? 0);
        if ($phase === "airborne" && empty($entry["route"]) && $attempts < self::ROUTE_ATTEMPTS && $routeAge >= self::ROUTE_INTERVAL) {
            $entry["route_attempts"] = $attempts + 1;
            $entry["route_checked"] = $this->now;
            $this->attempt("route", function () use (&$entry, $flight) { $entry["route"] = $this->api->route($flight["id"]); });
        }
    }

    private function refreshWeather(array $duties): void
    {
        $airports = [];
        foreach ($duties as $duty) {
            $flight = $this->state["sectors"][$duty["key"]]["flight"] ?? null;
            $phase = Flight::phase($flight, $this->now);
            if (in_array($phase, Flight::ACTIVE) || ($phase === "scheduled" && Flight::isSoon($flight, $this->now))) {
                array_push($airports, $flight["from"]["icao"] ?? null, $flight["to"]["icao"] ?? null);
            }
        }
        $airports = array_values(array_unique(array_filter($airports)));
        $missing = array_diff($airports, $this->state["weather"]["airports"] ?? []);
        if (!$airports || (!$missing && $this->now - $this->state["weather"]["checked"] < self::WEATHER_INTERVAL)) { return; }

        $this->state["weather"] = ["airports" => $airports, "checked" => $this->now] + $this->state["weather"];
        $this->state["weather"]["reports"] = FreeSources::weather($airports) + ($this->state["weather"]["reports"] ?? []);
        $this->state["weather"]["reports"] = array_intersect_key($this->state["weather"]["reports"], array_flip($airports));
    }

    /** Combines two sets of track points in time order, dropping any closer than 20 seconds. */
    public static function merge(array $a, array $b): array
    {
        $points = array_merge($a, $b);
        usort($points, function ($x, $y) { return $x[5] <=> $y[5]; });
        $merged = [];
        foreach ($points as $point) {
            $last = end($merged);
            if ($last === false || $point[5] - $last[5] >= 20) { $merged[] = $point; }
        }
        return $merged;
    }

    // ---------------------------------------------------------------- Output

    /** Everything the page needs, and nothing about duties beyond the next one. */
    public function output(): array
    {
        $sectors = [];
        foreach ($this->currentFlights() as $duty) { $sectors[] = $this->sector($duty); }
        usort($sectors, function ($a, $b) {
            return ($a["dep"]["scheduled"] ?? 0) && ($b["dep"]["scheduled"] ?? 0)
                ? $a["dep"]["scheduled"] <=> $b["dep"]["scheduled"] : 0;
        });

        $others = array_values(array_filter($this->state["roster"]["days"][$this->today] ?? [], function ($duty) {
            return $duty["kind"] !== "flight";
        }));

        $active = null;
        $upcoming = null;
        $lastSeen = $this->state["roster"]["last_seen"] ?? null;
        foreach ($sectors as $sector) {
            if (in_array($sector["phase"], Flight::ACTIVE)) { $active = $sector["key"]; $upcoming = null; }
            elseif ($sector["phase"] === "arrived") { $lastSeen = $sector["destination"]; $upcoming = null; }
            elseif (in_array($sector["phase"], ["scheduled", "unlisted"]) && $upcoming === null) { $upcoming = $sector; }
        }

        if ($active) { $mode = "flying"; }
        elseif ($upcoming) { $mode = "waiting"; $lastSeen = $upcoming["origin"]; }
        elseif ($sectors) { $mode = "finished"; }
        elseif ($others) { $mode = $others[0]["kind"]; $lastSeen = $others[0]["origin"]; }
        else { $mode = "off"; }

        $next = null;
        foreach ($this->state["roster"]["days"] ?? [] as $date => $duties) {
            if ($date > $this->today && $duties) { $next = ["date" => $date, "duties" => array_map([$this, "summary"], $duties)]; break; }
        }

        // The one flight worth showing in full, and the aircraft the page should watch
        $featured = $active ?? $upcoming["key"] ?? null;
        $flight = $this->state["sectors"][$featured]["flight"] ?? null;

        return [
            "version" => 3,
            "lastUpdate" => $this->now,
            "rosterUpdate" => $this->state["roster"]["fetched"] ?? null,
            "today" => $this->today,
            "mode" => $mode,
            "active" => $active,
            "featured" => $featured,
            "live_registration" => Flight::wantsPosition($flight, $this->now) ? $flight["registration"] : null,
            "upcoming" => $upcoming["key"] ?? null,
            "last_seen" => $lastSeen && $lastSeen["code"] !== "" ? $this->place($lastSeen) : null,
            "sectors" => $sectors,
            "others" => array_map([$this, "summary"], $others),
            "next_duty" => $next,
            "logbook" => [
                "sectors" => $this->state["roster"]["logbook"]["sectors"] ?? 0,
                "airports" => $this->state["roster"]["logbook"]["airports"] ?? 0,
            ],
        ];
    }

    private function sector(array $duty): array
    {
        $entry = $this->state["sectors"][$duty["key"]] ?? [];
        $flight = $entry["flight"] ?? null;
        $phase = Flight::phase($flight, $this->now);
        $active = in_array($phase, Flight::ACTIVE);
        $origin = $this->place($duty["origin"]);
        $destination = $this->place($duty["destination"]);

        $registration = $flight["registration"] ?? null;
        $logbook = $this->state["roster"]["logbook"] ?? [];

        $progress = $flight["progress"] ?? 0;
        $last = $active && !empty($entry["track"]) ? end($entry["track"]) : null;
        if ($phase === "arrived" || $phase === "landed") { $progress = 100; }
        elseif ($phase !== "airborne") { $progress = 0; }
        elseif ($last && isset($origin["lat"], $destination["lat"])) { $progress = Flight::progress($last, $origin, $destination); }

        return [
            "key" => $duty["key"],
            "code" => $duty["code"],
            "origin" => $origin,
            "destination" => $destination,
            "start" => $duty["start"],
            "phase" => $phase,
            "diverted" => $flight["diverted"] ?? false,
            "dep" => $flight["out"] ?? null,
            "off" => $flight["off"] ?? null,
            "on" => $flight["on"] ?? null,
            "arr" => $flight["in"] ?? null,
            "from" => $this->end($flight["from"] ?? []),
            "to" => $this->end($flight["to"] ?? []),
            "callsign" => $flight["callsign"] ?? null,
            "registration" => $registration,
            "aircraft" => $this->state["aircraft"][$registration ?? ""] ?? null,
            "aircraft_day" => $entry["aircraft_day"] ?? [],
            "filed" => [
                "route" => $flight["route"] ?? null,
                "altitude" => $flight["filed_altitude"] ?? null,
                "speed" => $flight["filed_speed"] ?? null,
                "duration" => $flight["filed_duration"] ?? null,
            ],
            "waypoints" => $active ? ($entry["route"] ?? []) : [],
            "distance" => isset($origin["lat"], $destination["lat"])
                ? (int) round(Flight::distance($origin["lat"], $origin["lon"], $destination["lat"], $destination["lon"])) : null,
            "flown_before" => [
                "route" => $logbook["routes"][Roster::routeKey($duty)] ?? 0,
                "aircraft" => $logbook["aircraft"][$registration ?? ""] ?? 0,
            ],
            "progress" => $progress,
            "track" => $active ? ($entry["track"] ?? []) : [],
        ];
    }

    /** Airport details for one end of the flight, with its current weather. */
    private function end(array $airport): array
    {
        return $airport + ["weather" => $this->state["weather"]["reports"][$airport["icao"] ?? ""] ?? null];
    }

    private function summary(array $duty): array
    {
        unset($duty["key"], $duty["date"]);
        return $duty;
    }

    private function place(array $airport): array
    {
        $position = $this->airports[$airport["code"]] ?? null;
        return $airport + ($position ? ["lat" => $position[0], "lon" => $position[1]] : []);
    }
}
