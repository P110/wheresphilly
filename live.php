<?php
/**
 * The latest position of the aircraft he's flying, polled by the page every few seconds.
 * Takes no input: it only ever looks up the aircraft the tracker has already chosen.
 */
require __DIR__ . "/src/Http.php";
require __DIR__ . "/src/LiveFeed.php";

ini_set("display_errors", "0");
header("Content-Type: application/json");
header("Cache-Control: no-store");

$data = json_decode((string) @file_get_contents(__DIR__ . "/flight_data.json"), true);
$registration = $data["live_registration"] ?? null;
// If the updater has died, stop asking about an aircraft he's long since left
if (!$registration || time() - $data["lastUpdate"] > 1800) { exit('{"live":null,"trail":[]}'); }

$config = json_decode((string) @file_get_contents(__DIR__ . "/.config/config.json"), true) ?: [];
$feed = (new LiveFeed(__DIR__, $config["adsb_lol_key"] ?? null))->get($registration);
echo json_encode(["registration" => $registration, "checked" => $feed["checked"], "live" => $feed["live"], "trail" => $feed["trail"]]);
