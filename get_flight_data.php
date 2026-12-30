<?php
/**
 * Updates flight_data.json. Run every minute from cron; it decides for itself what needs fetching.
 *   php get_flight_data.php           normal run
 *   php get_flight_data.php --force   refresh the roster and every flight now (costs AeroAPI credit)
 */
require __DIR__ . "/vendor/autoload.php";
foreach (["Http", "Roster", "AeroApi", "FreeSources", "LiveFeed", "Flight", "Tracker"] as $class) {
    require __DIR__ . "/src/$class.php";
}

// The page may call this over HTTP, so errors go to the log and never to the visitor
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set("display_errors", PHP_SAPI === "cli" ? "1" : "0");
date_default_timezone_set("Europe/London"); // the roster is written in UK time
set_time_limit(120);

// Holds the full roster, so it's a PHP file that exits immediately if anyone requests it
const STATE_FILE = __DIR__ . "/tracker_state.php";
const STATE_GUARD = "<?php http_response_code(404); exit; ?>\n";
const OUTPUT_FILE = __DIR__ . "/flight_data.json";

/** Writes via a temporary file so the page never reads a half-written update. */
function write_json(string $file, array $data, string $prefix = ""): void
{
    // Keeps the extension, so the guarded state file is never served as plain text
    $temporary = dirname($file) . "/tmp_" . basename($file);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
    if (file_put_contents($temporary, $prefix . $json) === false || !rename($temporary, $file)) {
        throw new RuntimeException("Could not write $file");
    }
}

// Overlapping runs would double up on paid requests
$lock = fopen(__DIR__ . "/tracker.lock", "c");
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { exit("Already running\n"); }

$config = json_decode((string) file_get_contents(__DIR__ . "/.config/config.json"), true);
if (!is_array($config)) { http_response_code(500); exit("Missing or invalid .config/config.json\n"); }
$state = is_file(STATE_FILE) ? json_decode(substr((string) file_get_contents(STATE_FILE), strlen(STATE_GUARD)), true) : null;

$force = PHP_SAPI === "cli" && in_array("--force", $argv, true);
$tracker = new Tracker($config, is_array($state) ? $state : [], time(), $force);
$tracker->run();
write_json(STATE_FILE, $tracker->state(), STATE_GUARD);
write_json(OUTPUT_FILE, $tracker->output());

foreach ($tracker->log() as $line) { error_log("wheresphilly: $line"); }
if (PHP_SAPI === "cli") {
    $spend = $tracker->state()["spend"];
    printf("OK. AeroAPI spend for %s: $%.3f over %d calls\n", $spend["month"], $spend["usd"], $spend["calls"]);
} else {
    header("Content-Type: text/plain");
    echo "OK\n";
}
