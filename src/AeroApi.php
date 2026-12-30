<?php

class BudgetReached extends RuntimeException {}

/**
 * FlightAware's official API. Every call is billed, so spend is counted in the tracker's state and
 * calls stop for the rest of the month once the budget would be exceeded.
 */
class AeroApi
{
    const BASE = "https://aeroapi.flightaware.com/aeroapi";
    // USD per result set: https://www.flightaware.com/commercial/aeroapi/
    const COST_FLIGHTS = 0.005;
    const COST_TRACK = 0.012;
    const COST_ROUTE = 0.010;

    private $key;
    private $budget;
    private $spend;

    /** @param array $spend reference to {month, usd, calls} in the persisted state */
    public function __construct(string $key, float $budget, array &$spend)
    {
        $this->key = $key;
        $this->budget = $budget;
        $this->spend = &$spend;

        $month = gmdate("Y-m");
        if (($spend["month"] ?? null) !== $month) {
            $spend = ["month" => $month, "usd" => 0.0, "calls" => 0];
        }
    }

    /**
     * Finds the flights for rostered sectors, all at the same time.
     * @param array[] $duties
     * @return array<string, array|null|Throwable> by duty key: the flight, null if FlightAware
     *         doesn't list it, or what went wrong
     */
    public function flights(array $duties): array
    {
        $results = [];
        $urls = [];
        foreach ($duties as $duty) {
            $from = strtotime("{$duty['date']} 00:00");
            $query = http_build_query([
                "start" => gmdate("Y-m-d\TH:i:s\Z", $from),
                "end" => gmdate("Y-m-d\TH:i:s\Z", $from + 30 * 3600),
                "max_pages" => 1,
            ]);
            try {
                $this->charge(self::COST_FLIGHTS);
                $urls[$duty["key"]] = self::BASE . "/flights/{$duty['code']}?$query";
            } catch (BudgetReached $e) {
                $results[$duty["key"]] = $e;
            }
        }

        $responses = Http::getAll($urls, $this->headers());
        foreach ($duties as $duty) {
            $key = $duty["key"];
            if (!isset($urls[$key])) { continue; }
            try {
                $results[$key] = self::pick(Http::decode($urls[$key], $responses[$key])["flights"] ?? [], $duty);
            } catch (RuntimeException $e) {
                $results[$key] = $e;
            }
        }
        return $results;
    }

    public static function pick(array $flights, array $duty): ?array
    {
        $best = null;
        $bestScore = 0;
        foreach ($flights as $flight) {
            $out = self::ts($flight["scheduled_out"] ?? $flight["scheduled_off"] ?? null);
            if ($out === null || date("Y-m-d", $out) !== $duty["date"]) { continue; }
            $score = 1;
            if (($flight["origin"]["code_iata"] ?? null) === $duty["origin"]["code"]) { $score += 4; }
            if (empty($flight["cancelled"])) { $score += 2; }
            if ($score > $bestScore) { $best = $flight; $bestScore = $score; }
        }
        return $best === null ? null : self::normalise($best);
    }

    private static function normalise(array $f): array
    {
        return [
            "id" => $f["fa_flight_id"],
            "registration" => $f["registration"] ?? null,
            "aircraft_type" => $f["aircraft_type"] ?? null,
            "cancelled" => !empty($f["cancelled"]),
            "diverted" => !empty($f["diverted"]),
            "out" => self::times($f, "out"),
            "off" => self::times($f, "off"),
            "on" => self::times($f, "on"),
            "in" => self::times($f, "in"),
            "progress" => $f["progress_percent"] ?? null,
            "callsign" => $f["atc_ident"] ?? null,
            "from" => self::airport($f, "origin", "off"),
            "to" => self::airport($f, "destination", "on") + ["baggage" => $f["baggage_claim"] ?? null],
            "route" => $f["route"] ?? null,
            "filed_altitude" => isset($f["filed_altitude"]) ? $f["filed_altitude"] * 100 : null,
            "filed_speed" => $f["filed_airspeed"] ?? null,
            "filed_duration" => $f["filed_ete"] ?? null,
        ];
    }

    private static function airport(array $f, string $end, string $runway): array
    {
        return [
            "name" => $f[$end]["name"] ?? null,
            "icao" => $f[$end]["code_icao"] ?? null,
            "timezone" => $f[$end]["timezone"] ?? null,
            "terminal" => $f["terminal_$end"] ?? null,
            "gate" => $f["gate_$end"] ?? null,
            "runway" => $f["actual_runway_$runway"] ?? null,
        ];
    }

    private static function times(array $f, string $event): array
    {
        $scheduled = self::ts($f["scheduled_$event"] ?? null);
        return [
            "scheduled" => $scheduled,
            "estimated" => self::ts($f["estimated_$event"] ?? null) ?? $scheduled,
            "actual" => self::ts($f["actual_$event"] ?? null),
        ];
    }

    /** @return array[] points as [lon, lat, altitude ft, ground speed kts, heading, timestamp] */
    public function track(string $flightId): array
    {
        $data = $this->call("/flights/" . rawurlencode($flightId) . "/track", self::COST_TRACK);
        return array_map(function ($p) {
            return [
                round($p["longitude"], 4), round($p["latitude"], 4), (int) $p["altitude"] * 100,
                $p["groundspeed"], $p["heading"], self::ts($p["timestamp"]),
            ];
        }, $data["positions"] ?? []);
    }

    /** @return array[] filed waypoints as [lon, lat, name], or empty if no route was published */
    public function route(string $flightId): array
    {
        try {
            $data = $this->call("/flights/" . rawurlencode($flightId) . "/route", self::COST_ROUTE);
        } catch (BudgetReached $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return []; // FlightAware answers 404 when there's no route, which is common
        }
        $fixes = array_filter($data["fixes"] ?? [], function ($fix) { return isset($fix["latitude"], $fix["longitude"]); });
        return array_values(array_map(function ($fix) {
            return [round($fix["longitude"], 4), round($fix["latitude"], 4), $fix["name"] ?? ""];
        }, $fixes));
    }

    /** @return array[] what this airframe has been doing on the given date, earliest first */
    public function aircraftDay(string $registration, string $date): array
    {
        $data = $this->call("/flights/" . rawurlencode($registration) . "?max_pages=1", self::COST_FLIGHTS);
        $legs = [];
        foreach ($data["flights"] ?? [] as $f) {
            $out = self::times($f, "out");
            if (!$out["scheduled"] || date("Y-m-d", $out["scheduled"]) !== $date || !empty($f["cancelled"])) { continue; }
            $legs[] = [
                "code" => $f["ident"],
                "origin" => $f["origin"]["code_iata"] ?? null,
                "destination" => $f["destination"]["code_iata"] ?? null,
                "out" => $out,
                "in" => self::times($f, "in"),
            ];
        }
        usort($legs, function ($a, $b) { return $a["out"]["scheduled"] <=> $b["out"]["scheduled"]; });
        return $legs;
    }

    private function call(string $path, float $cost): array
    {
        $this->charge($cost);
        return Http::json(self::BASE . $path, $this->headers());
    }

    /** Counted before each request, so failures can never lead to unbounded spending. */
    private function charge(float $cost): void
    {
        if ($this->spend["usd"] + $cost > $this->budget) {
            throw new BudgetReached(sprintf("AeroAPI budget of $%.2f reached for %s", $this->budget, $this->spend["month"]));
        }
        $this->spend["usd"] = round($this->spend["usd"] + $cost, 4);
        $this->spend["calls"]++;
    }

    private function headers(): array { return ["Accept: application/json", "x-apikey: {$this->key}"]; }

    private static function ts(?string $value): ?int
    {
        return $value === null ? null : (strtotime($value) ?: null);
    }
}
