<?php

/**
 * One pass of the tracker. Designed to be run every minute: each source has its own schedule, so
 * most runs make no requests at all. AeroAPI is only used while someone is watching.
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
    private $paid;
    private $today;
    private $airports;
    private $api;
    private $feed;
    private $log = [];

    /**
     * @param bool $paid whether AeroAPI may be used on this run
     * @param bool $force refresh the roster and every flight, due or not
     */
    public function __construct(array $config, array $state, int $now, bool $paid = false, bool $force = false)
    {
        $this->config = $config;
        $this->state = $state + ["roster" => null, "sectors" => [], "aircraft" => [], "weather" => [], "spend" => [], "errors" => []];
        $this->now = $now;
        $this->paid = $paid || $force;
        $this->force = $force;
        $this->today = date("Y-m-d", $now);
        $this->airports = json_decode(file_get_contents(__DIR__ . "/../data/airports.json"), true);
        $this->api = new AeroApi($config["fa_apikey"] ?? "", (float) ($config["monthly_budget_usd"] ?? 5), $this->state["spend"]);
        $this->feed = new LiveFeed(__DIR__ . "/..", $config["adsb_lol_key"] ?? null);
        unset($this->state["photos"], $this->state["adsb"]); // from earlier versions
    }

    /** @param ?callable $progress called when there's something new worth showing before the end */
    public function run(?callable $progress = null): void
    {
        $progress = $progress ?? function () {};
        $this->attempt("roster", function () { $this->refreshRoster(); });

        if ($this->refreshStatuses($this->currentFlights(true))) { $progress(); }
        $duties = $this->currentFlights();
        foreach ($duties as $duty) { $this->refreshPosition($duty); }
        $progress();
        foreach ($duties as $duty) { $this->refreshExtras($duty); }
        $this->attempt("weather", function () use ($duties) { $this->refreshWeather($duties); });

        // Forget old sectors. Yesterday's stay, so a finished one isn't looked up again overnight.
        $this->state["sectors"] = array_filter($this->state["sectors"], function ($key) {
            return substr($key, 0, 10) >= $this->yesterday();
        }, ARRAY_FILTER_USE_KEY);
        $this->state["aircraft"] = array_slice($this->state["aircraft"], -50, null, true);
    }

    private function yesterday(): string { return date("Y-m-d", strtotime("{$this->today} -1 day")); }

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

    /**
     * Today's sectors, plus any from yesterday that were still going at midnight.
     * @param bool $possible include yesterday's that might be, because nobody was watching to check
     */
    private function currentFlights(bool $possible = false): array
    {
        $yesterday = $this->yesterday();
        $possible = $possible && (int) date("G", $this->now) < 6;
        $flights = [];
        foreach ([$yesterday, $this->today] as $date) {
            foreach ($this->state["roster"]["days"][$date] ?? [] as $duty) {
                if ($duty["kind"] !== "flight") { continue; }
                if ($date === $yesterday) {
                    $entry = $this->state["sectors"][$duty["key"]] ?? null;
                    $phase = Flight::phase($entry["flight"] ?? null, $this->now);
                    $unsure = $phase === "unknown" || empty($entry["checked"]);
                    if ($phase !== "scheduled" && !in_array($phase, Flight::ACTIVE) && !($possible && $unsure)) { continue; }
                }
                $flights[] = $duty;
            }
        }
        return $flights;
    }

    private function statusDue(array $duty, bool $urgent = false): bool
    {
        $entry = $this->state["sectors"][$duty["key"]] ?? null;
        if ($this->force || empty($entry["checked"]) || $this->now >= ($entry["retry_at"] ?? PHP_INT_MAX)) { return true; }
        $age = $this->now - $entry["checked"];
        $interval = Flight::statusInterval($entry["flight"], $this->now);
        return ($interval !== null && $age >= $interval) || ($urgent && $age >= self::STATUS_MIN_GAP);
    }

    /** @return bool whether anything was looked up */
    private function refreshStatuses(array $duties, bool $urgent = false): bool
    {
        $due = array_filter($duties, function ($duty) use ($urgent) { return $this->statusDue($duty, $urgent); });
        if (!$this->paid || !$due) { return false; }

        $flights = $this->api->flights($due);
        foreach ($due as $duty) {
            $entry = $this->state["sectors"][$duty["key"]] ?? ["flight" => null, "track" => []];
            $entry["checked"] = $this->now;
            unset($entry["retry_at"]);
            $this->attempt("status", function () use ($duty, $flights, &$entry) {
                $flight = $flights[$duty["key"]];
                if ($flight instanceof Throwable) {
                    $entry["retry_at"] = $this->now + self::STATUS_RETRY;
                    throw $flight;
                }
                // Keep the last known details if the flight briefly vanishes from the listing
                $entry["flight"] = $flight ?? $entry["flight"];
                $entry = $this->refine($entry, $duty);
                unset($this->state["errors"]["status"]);
                $this->log[] = "{$duty['code']} status: " . Flight::phase($entry["flight"], $this->now);
            });
            $this->state["sectors"][$duty["key"]] = $entry;
        }
        return true;
    }

    private function refreshPosition(array $duty): void
    {
        $entry = &$this->state["sectors"][$duty["key"]];
        if (!Flight::wantsPosition($entry["flight"] ?? null, $this->now)) { return; }

        $registration = $entry["flight"]["registration"];
        $feed = $this->feed->get($registration);
        $live = $feed["live"];

        // Seeing him take off or land is a better cue for a paid status check than any timer
        $phase = Flight::phase($entry["flight"], $this->now);
        $origin = $this->place($duty["origin"]);
        $left = $live !== null && Flight::hasLeft($live, $entry["flight"], $origin, $this->now);
        $landed = $live !== null && Flight::hasLanded($live, $entry["flight"], $this->now);
        if (($entry["seen"]["registration"] ?? null) !== $registration) { $entry["seen"] = ["registration" => $registration]; }
        if ($left || $landed) { $entry["seen"][$left ? "off" : "on"] = Flight::changedAt($live, $feed["trail"]); }
        if ($left || $landed || ($live !== null && Flight::contradicts($live, $phase, $origin))) {
            $this->refreshStatuses([$duty], true);
            // FlightAware can be minutes behind, or not asked at all if nobody's watching
            $entry = $this->refine($entry, $duty);
            $phase = Flight::phase($entry["flight"], $this->now);
        }
        if (!in_array($phase, Flight::ACTIVE)) { return; }

        // The feed's trail can reach back to the aircraft's previous flight
        $start = $entry["flight"]["out"]["actual"] ?? $entry["flight"]["off"]["actual"] ?? $this->now;
        $trail = array_filter($feed["trail"], function ($point) use ($start) { return $point[5] >= $start; });
        $entry["track"] = self::merge($entry["track"], $trail);
        $parked = Flight::parkedSince($entry["track"], $entry["flight"], $this->now);
        if ($parked) { $entry["seen"]["in"] = $parked; }

        // Fill the start of the trail, and any stretch where adsb.lol has no receivers, from AeroAPI
        $last = end($entry["track"]) ?: null;
        $gap = empty($entry["backfilled"]) || $last === null || $this->now - $last[5] > self::POSITION_STALE;
        $trackAge = $this->now - ($entry["track_checked"] ?? 0);
        if ($this->paid && $phase === "airborne" && $gap && $trackAge >= self::TRACK_INTERVAL) {
            $entry["track_checked"] = $this->now;
            $this->attempt("track", function () use (&$entry) {
                $points = $this->api->track($entry["flight"]["id"]);
                $entry["track"] = self::merge($entry["track"], $points);
                $entry["backfilled"] = count($points) > 0;
                $this->log[] = "track filled with " . count($points) . " points";
            });
        }
        $entry = $this->refine($entry, $duty);
    }

    /** Corrects FlightAware's version of a flight with what's been seen of the aircraft itself. */
    private function refine(array $entry, array $duty): array
    {
        $entry["flight"] = Flight::withSighting($entry["flight"], $entry["seen"] ?? null);
        $point = end($entry["track"]) ?: null;
        $to = $this->place($duty["destination"]);
        if ($point !== null && $this->now - $point[5] <= self::POSITION_STALE && isset($to["lat"])
            && Flight::phase($entry["flight"], $this->now) === "airborne" && !$entry["flight"]["diverted"]) {
            $entry["flight"] = Flight::correctArrival($entry["flight"], $point, $to);
        }
        return $entry;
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

        if (!$this->paid) { return; }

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

    /** Combines two sets of track points in time order, dropping any closer than 20 seconds unless he's taxiing. */
    public static function merge(array $a, array $b): array
    {
        $points = array_merge($a, $b);
        usort($points, function ($x, $y) { return $x[5] <=> $y[5]; });
        $merged = [];
        foreach ($points as $point) {
            $last = end($merged);
            if ($last === false || $point[5] - $last[5] >= (LiveFeed::taxiing($point) ? LiveFeed::TAXI_GAP : 20)) { $merged[] = $point; }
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
            "status_due" => (bool) array_filter($this->currentFlights(true), function ($duty) { return $this->statusDue($duty); }),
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
        $flight = isset($entry["flight"]) ? Flight::withoutPassed($entry["flight"], $this->now) : null;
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
            "checked" => $entry["checked"] ?? null,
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
