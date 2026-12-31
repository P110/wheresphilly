<?php
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
// php tests/run.php   (no network access, no API credit)
require __DIR__ . "/../vendor/autoload.php";
foreach (["Http", "Roster", "AeroApi", "FreeSources", "LiveFeed", "Flight", "Tracker", "Viewers"] as $class) { require __DIR__ . "/../src/$class.php"; }
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set("Europe/London");

$failures = 0;
function check(string $name, $actual, $expected): void
{
    global $failures;
    if ($actual === $expected) { echo "ok    $name\n"; return; }
    $failures++;
    echo "FAIL  $name\n      expected " . json_encode($expected) . "\n      actual   " . json_encode($actual) . "\n";
}

// ---- Roster: the workbook's layout and quirks, with made-up duties, newest first
$day = function (string $date) { return PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new DateTime("$date UTC")); };
$rows = [
    ["Sector count", "Date", "Start time", "Origin", "Airport Code", "Destination", "Airport Code", "Outbound flight code", "Plane", "", "", ""],
    [1512, null, null, "Liverpool", "LPL", null, null, null, null, null, null, null],
    [1510, $day("2029-02-21"), null, "Liverpool", "LPL", null, "standby", null, null, "0615-14:15", null, null],
    [null, $day("2029-02-11"), null, "Liverpool", "LPL", null, "On line learning", null, null, "07:00-15:00", null, null],
    [1503, $day("2029-02-05"), null, "Bristol", "BRS", "Liverpool ", "LPL", 1003, null, null, null, null],
    [1502, $day("2029-02-05"), null, "Nice", "NCE", "Bristol", "BRS", 1002, null, null, null, null],
    [1501, $day("2029-02-05"), 0.25, "Liverpool", "LPL", "Nice", "NCE", 1001, null, null, null, null],
    [1432, $day("2028-12-30"), 0.76736111, "Sharm el-Sheikh", "SSH", "Liverpool", "LPL", 3468, "G-UZLC", null, null, null],
    [null, $day("2028-12-29"), null, "Sharm el-Sheikh", "SSH", null, "Hotel standby", null, null, "12:30-20:30", null, null],
    [1430, $day("2028-12-28"), null, "Liverpool", "LPL", "Sharm el-Sheikh", "SSH", 3467, "G-UZLC", null, null, null],
    [1428, $day("2028-12-27"), null, "Liverpool", "LPL", "Belfast City", "BHD", 531, null, null, 532, null],
];
$roster = Roster::parse($rows, "2028-12-30");
$codes = function ($date) use ($roster) { return array_column($roster["days"][$date], "code"); };
check("ignores headers, undated rows and old days", array_keys($roster["days"]), ["2028-12-29", "2028-12-30", "2029-02-05", "2029-02-11", "2029-02-21"]);
check("one-way sector has no phantom return", $codes("2028-12-30"), ["EZY3468"]);
check("multi-sector day is in flying order", $codes("2029-02-05"), ["EZY1001", "EZY1002", "EZY1003"]);
check("start time", $roster["days"]["2028-12-30"][0]["start"], "18:25");
check("hotel standby", [$roster["days"]["2028-12-29"][0]["kind"], $roster["days"]["2028-12-29"][0]["end"]], ["standby", "20:30"]);
check("sloppy standby hours", $roster["days"]["2029-02-21"][0]["start"], "06:15");
check("training is not a standby", [$roster["days"]["2029-02-11"][0]["kind"], $roster["days"]["2029-02-11"][0]["label"]], ["other", "On line learning"]);
check("last seen where his latest flight ended", $roster["last_seen"]["code"], "SSH");
$return = Roster::parse($rows, "2028-12-27")["days"]["2028-12-27"];
check("out-and-back becomes two sectors", [$return[1]["code"], $return[1]["origin"]["code"], $return[1]["destination"]["code"]], ["EZY532", "BHD", "LPL"]);

// ---- Flight stages and check frequency
$t = strtotime("2028-12-30 18:25");
$times = function ($base, $actual = null) { return ["scheduled" => $base, "estimated" => $base, "actual" => $actual]; };
$flight = function (array $actual = []) use ($t, $times) {
    return ["id" => "x", "registration" => "G-UZLC", "aircraft_type" => "A20N", "cancelled" => false, "diverted" => false, "progress" => 0,
        "out" => $times($t, $actual["out"] ?? null), "off" => $times($t + 600, $actual["off"] ?? null),
        "on" => $times($t + 21600, $actual["on"] ?? null), "in" => $times($t + 22000, $actual["in"] ?? null)];
};
$airborne = ["out" => $t, "off" => $t + 600];
check("scheduled", Flight::phase($flight(), $t), "scheduled");
check("taxiing", Flight::phase($flight(["out" => $t]), $t + 60), "taxiing");
check("airborne", Flight::phase($flight($airborne), $t + 3600), "airborne");
check("landed", Flight::phase($flight($airborne + ["on" => $t + 21600]), $t + 21700), "landed");
check("missing gate arrival still completes", Flight::phase($flight($airborne + ["on" => $t + 21600]), $t + 25000), "arrived");
check("lost flight stops being active", Flight::phase($flight($airborne), $t + 40000), "unknown");
check("cancelled", Flight::phase(["cancelled" => true] + $flight(), $t), "cancelled");
check("finished flights cost nothing more", Flight::statusInterval($flight($airborne + ["on" => 1, "in" => 1]), $t), null);
check("quiet long before departure", Flight::statusInterval($flight(), $t - 6 * 3600), 3 * 3600);
check("frequent around departure", Flight::statusInterval($flight(), $t - 600), 600);
check("relaxed in the cruise", Flight::statusInterval($flight($airborne), $t + 7200), 900);
check("frequent on approach", Flight::statusInterval($flight($airborne), $t + 21000), 300);
$lpl = ["lat" => 53.33, "lon" => -2.85]; $ssh = ["lat" => 27.98, "lon" => 34.39];
check("SSH-LPL distance is sensible", abs(Flight::distance(27.98, 34.39, 53.33, -2.85) - 2230) < 60, true);
check("progress at each end", [Flight::progress([34.39, 27.98], $ssh, $lpl), Flight::progress([-2.85, 53.33], $ssh, $lpl)], [0, 100]);

// ---- Live feed
$sample = ["now" => 1798656520000, "ac" => [["flight" => "EZY76BZ ", "alt_baro" => 32425, "gs" => 427.5, "track" => 141.17, "baro_rate" => -1536, "lat" => 52.5, "lon" => -2.3, "seen_pos" => 4.4, "mach" => 0.744]]];
$live = LiveFeed::parse($sample, "adsb.fi");
check("live position", [$live["altitude"], $live["callsign"], $live["climb"], $live["time"], $live["squawk"]], [32425, "EZY76BZ", -1536, 1798656516, null]);
$sample["ac"][0]["alt_baro"] = "ground";
check("on the ground", [LiveFeed::parse($sample, "x")["ground"], LiveFeed::parse($sample, "x")["altitude"]], [true, 0]);
check("aircraft out of range", LiveFeed::parse(["ac" => []], "x"), null);
$at = function ($ground, $climb, $lat) { return ["ground" => $ground, "climb" => $climb, "lat" => $lat, "lon" => 34.39]; };
check("climbing away means he's left", Flight::contradicts($at(false, 2000, 28.1), "scheduled", $ssh), true);
check("aircraft flying in isn't him leaving", Flight::contradicts($at(false, -1200, 28.1), "scheduled", $ssh), false);
check("aircraft elsewhere isn't him leaving", Flight::contradicts($at(false, 2000, 45.0), "scheduled", $ssh), false);
check("touchdown", Flight::contradicts($at(true, 0, 53.3), "airborne", $ssh), true);

// ---- Trusting the live feed over FlightAware
$called = ["callsign" => "EZY72LD"] + $flight();
$sighting = function ($callsign, $ground = false) use ($at) { return ["callsign" => $callsign] + $at($ground, 2000, 28.1); };
check("own callsign in the air means he's left", Flight::hasLeft($sighting("EZY72LD"), $called, $ssh, $t), true);
check("aircraft leaving on its previous flight isn't him", Flight::hasLeft($sighting("EZY11AB"), $called, $ssh, $t), false);
check("still on the ground", Flight::hasLeft($sighting("EZY72LD", true), $called, $ssh, $t), false);
check("no callsign, about the right time", Flight::hasLeft($sighting(null), $called, $ssh, $t), true);
check("no callsign, far too early", Flight::hasLeft($sighting(null), $called, $ssh, $t - 3600), false);
$seen = ["registration" => "G-UZLC", "off" => $t + 300];
check("a sighting puts him in the air", Flight::phase(Flight::withSighting($flight(), $seen), $t + 400), "airborne");
check("FlightAware's own takeoff time wins", Flight::withSighting($flight($airborne), $seen)["off"]["actual"], $t + 600);
check("a sighting of a swapped aircraft is ignored", Flight::withSighting($flight(), ["registration" => "G-EZWZ"] + $seen), $flight());
$near = [-2.85, 51.88, 20000, 400, 0, $t + 21600]; // 87 nm (100 miles) south of Liverpool, when he was due to land
$corrected = Flight::correctArrival($flight($airborne), $near, $lpl);
$wait = ($corrected["on"]["estimated"] - $near[5]) / 60;
check("100 miles out isn't arriving now", [$wait > 18 && $wait < 25, $corrected["in"]["estimated"] > $corrected["on"]["estimated"]], [true, true]);
$due = [5 => $t + 21600 - 21 * 60] + $near;
$final = [-2.7868, 53.3365, 1125, 125, 266, $t + 21600]; // Liverpool, 31 December 2026: two miles out, a minute from landing
$down = Flight::correctArrival($flight($airborne), $final, ["lat" => 53.3349, "lon" => -2.8496])["on"]["estimated"] - $final[5];
check("two miles out is about a minute", $down > 40 && $down < 90, true);
$touchdown = ["time" => $t + 21660] + $at(true, 0, 53.3);
check("seen on the ground, so he's landed", Flight::hasLanded($touchdown, $flight($airborne), $t + 21700), true);
check("a stray ground reading at takeoff isn't a landing", Flight::hasLanded(["time" => $t + 700] + $touchdown, $flight($airborne), $t + 700), false);
$heightAt = function ($altitude, $time) { return [-2.8, 53.3, $altitude, 100, 270, $time]; };
$descent = [$heightAt(0, $t + 20000), $heightAt(500, $t + 21630), $heightAt(0, $t + 21642), $heightAt(0, $t + 21650), $heightAt(0, $t + 21660)];
check("touchdown is the first reading on the ground, not the latest", Flight::changedAt($touchdown, $descent), $t + 21642);
check("without seeing him in the air, the latest reading has to do", Flight::changedAt($touchdown, array_slice($descent, 2)), $t + 21660);
check("landing seen before FlightAware says so", Flight::phase(Flight::withSighting($flight($airborne), ["on" => $t + 21660] + $seen), $t + 21700), "landed");
$landed = $flight($airborne + ["on" => $t + 21600]);
$ground = function ($after, $speed) use ($t) { return [-2.8545, 53.3367, 0, $speed, 354, $t + 21600 + $after]; };
$stand = [$ground(100, 12), $ground(200, 0)];
check("stopped and gone quiet means he's at the gate", Flight::parkedSince($stand, $landed, $t + 21600 + 320), $t + 21800);
check("only just stopped", Flight::parkedSince($stand, $landed, $t + 21600 + 260), null);
$queue = [$ground(100, 12), $ground(200, 0), $ground(300, 0), $ground(400, 0)];
check("stopped but still transmitting may be a queue", Flight::parkedSince($queue, $landed, $t + 21600 + 410), null);
check("moving again after a queue", Flight::parkedSince(array_merge($queue, [$ground(420, 8)]), $landed, $t + 21600 + 600), null);
check("stopped before takeoff isn't the gate", Flight::parkedSince([$ground(-21500, 0)], $landed, $t + 21700), null);
check("parked counts as arrived", Flight::phase(Flight::withSighting($landed, ["in" => $t + 21800] + $seen), $t + 22000), "arrived");
$late = Flight::withoutPassed($flight($airborne), $t + 23000);
check("still flying, so landing isn't in the past", [$late["on"]["estimated"] >= $t + 23000, $late["in"]["estimated"] > $late["on"]["estimated"]], [true, true]);
check("what has happened keeps its time", $late["off"]["actual"], $t + 600);
check("a sensible estimate is left alone", Flight::correctArrival($flight($airborne), $due, $lpl), $flight($airborne));
check("as is one far from landing", Flight::correctArrival($flight($airborne), [34.0, 28.5, 36000, 440, 310, $t + 21000], $lpl), $flight($airborne));

// ---- Logbook
check("logbook counts only the past", [$roster["logbook"]["sectors"], $roster["logbook"]["airports"], $roster["logbook"]["aircraft"]], [1430, 3, ["G-UZLC" => 1]]);

// ---- AeroAPI: choosing the right day's flight
$listing = function ($out, $from, $cancelled = false) { return ["fa_flight_id" => "$out$from", "scheduled_out" => $out, "origin" => ["code_iata" => $from], "cancelled" => $cancelled]; };
$duty = ["date" => "2028-12-30", "origin" => ["code" => "SSH"]];
$picked = AeroApi::pick([$listing("2028-12-31T18:25:00Z", "SSH"), $listing("2028-12-30T09:00:00Z", "LPL"), $listing("2028-12-30T18:25:00Z", "SSH")], $duty);
check("matches date and origin", $picked["id"], "2028-12-30T18:25:00ZSSH");
check("prefers the flight that wasn't cancelled", AeroApi::pick([$listing("2028-12-30T08:00:00Z", "SSH", true), $listing("2028-12-30T18:25:00Z", "SSH")], $duty)["id"], "2028-12-30T18:25:00ZSSH");
check("no match", AeroApi::pick([$listing("2028-12-31T18:25:00Z", "SSH")], $duty), null);

// ---- Budget: refuses before making a request
$spend = ["month" => gmdate("Y-m"), "usd" => 4.998, "calls" => 9];
$api = new AeroApi("unused", 5, $spend);
$result = $api->flights([$duty + ["key" => "k", "code" => "EZY1"]])["k"] instanceof BudgetReached ? "refused" : "called";
check("budget stops paid calls", [$result, $spend["usd"]], ["refused", 4.998]);
$spend = ["month" => "2020-01", "usd" => 4.998, "calls" => 9];
new AeroApi("unused", 5, $spend);
check("budget resets each month", $spend["usd"], 0.0);

// ---- Track merging
$p = function ($ts) { return [0, 0, 0, 0, 0, $ts]; };
check("merges in time order without near-duplicates", array_column(Tracker::merge([$p(100), $p(200)], [$p(205), $p(150)]), 5), [100, 150, 200]);
$taxi = function ($ts) { return [0, 0, 0, 12, 0, $ts]; };
check("keeps every reading while taxiing", array_column(Tracker::merge([$taxi(100), $taxi(105)], [$taxi(105), $taxi(110)]), 5), [100, 105, 110]);

// ---- Whole-page output, using a stored roster so nothing is fetched
$page = function (array $sectors, int $now) use ($roster) {
    $tracker = new Tracker([], ["weather" => [], "roster" => $roster, "sectors" => $sectors], $now);
    return $tracker->output();
};
$key = "2028-12-30:EZY3468:SSH";
check("waiting", $page([$key => ["flight" => $flight()]], $t - 3600)["mode"], "waiting");
$out = $page([$key => ["flight" => $flight($airborne), "track" => [[15.0, 42.0, 36000, 440, 310, $t + 9000]]]], $t + 9000);
check("flying", [$out["mode"], $out["active"], $out["sectors"][0]["progress"] > 30], ["flying", $key, true]);
$out = $page([$key => ["flight" => $flight($airborne)]], strtotime("2028-12-31 00:20"));
check("flight past midnight stays on the board", [$out["today"], $out["mode"]], ["2028-12-31", "flying"]);
$out = $page([$key => ["flight" => $flight($airborne + ["on" => $t + 21600, "in" => $t + 22000])]], $t + 22100);
check("arrived before the next day's duties", $out["mode"], "off");
check("day off shows the next duty", $page([], strtotime("2029-02-01 12:00"))["next_duty"]["date"], "2029-02-05");
check("standby", $page([], strtotime("2029-02-21 12:00"))["mode"], "standby");
check("only the next duty is published", strpos(json_encode($page([], $t)), "2029-02-11"), false);

// ---- Paid calls only while someone's watching. A budget of zero stops any real request.
$run = function (bool $paid, int $now, array $sectors = []) use ($roster) {
    $stored = ["next_check" => PHP_INT_MAX, "parsed_for" => date("Y-m-d", $now)] + $roster;
    $tracker = new Tracker(["monthly_budget_usd" => 0], ["roster" => $stored, "sectors" => $sectors], $now, $paid);
    $tracker->run();
    return $tracker;
};
$tried = function ($tracker) { return strpos(implode($tracker->log()), "budget") !== false; };
check("nobody watching, nothing paid for", $tried($run(false, $t)), false);
check("nobody watching, but a check is owed", $run(false, $t)->output()["status_due"], true);
check("someone watching", $tried($run(true, $t)), true);
$night = strtotime("2028-12-31 00:20");
check("arriving after midnight checks last night's flight", $tried($run(true, $night)), true);
check("but not once the morning comes", $tried($run(true, strtotime("2028-12-31 09:00"))), false);
$done = $flight($airborne + ["on" => $t + 100, "in" => $t + 200]);
$tracker = $run(true, $night, [$key => ["flight" => $done, "checked" => $night - 60, "track" => []]]);
check("a finished flight isn't looked up again overnight", [$tried($tracker), isset($tracker->state()["sectors"][$key])], [false, true]);

echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
