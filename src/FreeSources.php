<?php

/** Unmetered background details: adsbdb for the airframe, aviationweather.gov for airport weather. */
class FreeSources
{
    /** @return ?array {type, hex, owner, photo: ?{url, link}} */
    public static function aircraft(string $registration): ?array
    {
        $response = Http::get("https://api.adsbdb.com/v0/aircraft/" . rawurlencode($registration));
        if ($response["status"] === 404) { return null; }
        $aircraft = json_decode($response["body"], true)["response"]["aircraft"] ?? null;
        if ($response["status"] !== 200 || !is_array($aircraft)) {
            throw new RuntimeException("api.adsbdb.com returned HTTP {$response['status']}");
        }

        $url = $aircraft["url_photo"] ?? "";
        $photo = $url && preg_match("#^https://[\w.-]*airport-data\.com/[\w/.-]*?(\d+)\.jpg$#", $url, $m)
            ? ["url" => $url, "link" => "https://airport-data.com/aircraft/photo/{$m[1]}"] : null;
        return [
            "type" => trim(($aircraft["manufacturer"] ?? "") . " " . ($aircraft["type"] ?? "")) ?: null,
            "hex" => $aircraft["mode_s"] ?? null,
            "owner" => $aircraft["registered_owner"] ?? null,
            "photo" => $photo,
        ];
    }

    /** @param string[] $airports ICAO codes. @return array<string, array> latest report for each */
    public static function weather(array $airports): array
    {
        $reports = Http::json("https://aviationweather.gov/api/data/metar?format=json&ids=" . rawurlencode(implode(",", $airports)));
        $weather = [];
        foreach ($reports as $r) {
            if (!isset($r["icaoId"]) || isset($weather[$r["icaoId"]])) { continue; }
            $weather[$r["icaoId"]] = [
                "time" => $r["obsTime"] ?? null,
                "temperature" => $r["temp"] ?? null,
                "dew_point" => $r["dewp"] ?? null,
                "wind_from" => $r["wdir"] ?? null,
                "wind_speed" => $r["wspd"] ?? null,
                "wind_gust" => $r["wgst"] ?? null,
                "visibility" => isset($r["visib"]) ? (string) $r["visib"] : null,
                "pressure" => $r["altim"] ?? null,
                "conditions" => $r["wxString"] ?? null,
                "cover" => $r["cover"] ?? null,
                "cloud_base" => $r["clouds"][0]["base"] ?? null,
                "raw" => $r["rawOb"] ?? null,
            ];
        }
        return $weather;
    }
}
