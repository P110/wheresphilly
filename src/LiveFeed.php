<?php

/**
 * Where an aircraft is this second. The answer is cached on disk and shared between cron and every
 * visitor, so the upstream sees at most one request per MAX_AGE however many people are watching.
 *
 * adsb.fi (1 request a second) is asked first; adsb.lol (500 a day) fills in when it sees nothing.
 */
class LiveFeed
{
    const MAX_AGE = 5;
    const KEEP_FOR = 60;
    const FALLBACK_GAP = 60;
    const FALLBACK_DAILY = 450;
    const TRAIL_GAP = 10;
    const TAXI_GAP = 4; // corners come up quickly on the ground, so keep every reading there
    const TRAIL_LENGTH = 180;

    private $directory;
    private $lolKey;

    public function __construct(string $directory, ?string $lolKey = null)
    {
        $this->directory = $directory;
        $this->lolKey = $lolKey;
    }

    /** @return array{registration: string, checked: int, live: ?array, trail: array[]} */
    public function get(string $registration): array
    {
        $cache = $this->read($registration);
        if (time() - $cache["checked"] < self::MAX_AGE) { return $cache; }

        // Whoever gets the lock refreshes it; everyone else is happy with an answer seconds old
        $lock = fopen("{$this->directory}/live.lock", "c");
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { return $cache; }
        $cache = $this->read($registration);
        if (time() - $cache["checked"] < self::MAX_AGE) { return $cache; }

        $cache["checked"] = time();
        $live = $this->fromFi($registration) ?? $this->fromLol($registration, $cache);
        // Ride out the odd missed reading rather than blinking off the map
        $recent = $cache["live"] !== null && time() - $cache["live"]["time"] < self::KEEP_FOR;
        $cache["live"] = $live ?? ($recent ? $cache["live"] : null);
        if ($live !== null) {
            $last = end($cache["trail"]) ?: null;
            $point = self::point($live);
            if ($last === null || $live["time"] - $last[5] >= (self::taxiing($point) ? self::TAXI_GAP : self::TRAIL_GAP)) {
                $cache["trail"][] = $point;
                $cache["trail"] = array_slice($cache["trail"], -self::TRAIL_LENGTH);
            }
        }

        $temporary = "{$this->directory}/tmp_live.json";
        file_put_contents($temporary, json_encode($cache));
        rename($temporary, "{$this->directory}/live.json");
        return $cache;
    }

    private function read(string $registration): array
    {
        $cache = json_decode((string) @file_get_contents("{$this->directory}/live.json"), true) ?: [];
        $fallback = $cache["fallback"] ?? ["day" => "", "calls" => 0, "last" => 0];
        if (($cache["registration"] ?? null) !== $registration) {
            $cache = ["registration" => $registration, "checked" => 0, "live" => null, "trail" => []];
        }
        return ["fallback" => $fallback] + $cache;
    }

    private function fromFi(string $registration): ?array
    {
        return $this->fetch("https://opendata.adsb.fi/api/v2/registration/", $registration, [], "adsb.fi");
    }

    private function fromLol(string $registration, array &$cache): ?array
    {
        $usage = $cache["fallback"];
        $day = gmdate("Y-m-d");
        if ($usage["day"] !== $day) { $usage = ["day" => $day, "calls" => 0, "last" => 0]; }
        if ($usage["calls"] >= self::FALLBACK_DAILY || time() - $usage["last"] < self::FALLBACK_GAP) { return null; }

        $cache["fallback"] = ["day" => $day, "calls" => $usage["calls"] + 1, "last" => time()];
        $headers = $this->lolKey ? ["x-api-key: {$this->lolKey}"] : [];
        return $this->fetch("https://api.adsb.lol/v2/reg/", $registration, $headers, "adsb.lol");
    }

    private function fetch(string $url, string $registration, array $headers, string $source): ?array
    {
        $response = Http::get($url . rawurlencode($registration), $headers, [CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4]);
        if ($response["status"] !== 200) {
            error_log("wheresphilly: $source returned HTTP {$response['status']}");
            return null;
        }
        return self::parse(json_decode($response["body"], true) ?: [], $source);
    }

    public static function parse(array $data, string $source): ?array
    {
        $a = $data["ac"][0] ?? null;
        if ($a === null || !isset($a["lat"], $a["lon"])) { return null; }

        $ground = ($a["alt_baro"] ?? null) === "ground";
        $whole = function ($key) use ($a) { return isset($a[$key]) && is_numeric($a[$key]) ? (int) round($a[$key]) : null; };
        return [
            "lon" => round($a["lon"], 5),
            "lat" => round($a["lat"], 5),
            "time" => (int) round(($data["now"] ?? time() * 1000) / 1000 - ($a["seen_pos"] ?? 0)),
            "ground" => $ground,
            "altitude" => $ground ? 0 : ($whole("alt_baro") ?? $whole("alt_geom") ?? 0),
            "speed" => $whole("gs") ?? 0,
            "heading" => $whole("track") ?? $whole("true_heading"),
            "climb" => $ground ? 0 : ($whole("baro_rate") ?? $whole("geom_rate")),
            "gps_altitude" => $whole("alt_geom"),
            "selected_altitude" => $whole("nav_altitude_mcp"),
            "airspeed" => $whole("tas"),
            "mach" => isset($a["mach"]) ? round($a["mach"], 2) : null,
            "wind_from" => $whole("wd"),
            "wind_speed" => $whole("ws"),
            "temperature" => $whole("oat"),
            "callsign" => trim($a["flight"] ?? "") ?: null,
            "squawk" => $a["squawk"] ?? null,
            "source" => $source,
        ];
    }

    /** The compact form used for trails: [lon, lat, altitude ft, ground speed kts, heading, timestamp] */
    public static function point(array $live): array
    {
        return [$live["lon"], $live["lat"], $live["altitude"], $live["speed"], $live["heading"], $live["time"]];
    }

    /** Whether a trail point is on the ground and moving. */
    public static function taxiing(array $point): bool { return $point[2] === 0 && $point[3] > 0; }
}
