<?php
/**
 * Updates flight_data.json. Run every minute from cron; it decides for itself what needs fetching.
 * The page also requests it on opening, which is what allows paid AeroAPI calls for as long as
 * someone keeps watching.
 *   php get_flight_data.php           normal run
 *   php get_flight_data.php --force   refresh the roster and every flight now (costs AeroAPI credit)
 */
require __DIR__ . "/vendor/autoload.php";
foreach (["Http", "Roster", "AeroApi", "FreeSources", "LiveFeed", "Flight", "Tracker", "Viewers"] as $class) {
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

$visitor = PHP_SAPI !== "cli";
if ($visitor) {
    header("Content-Type: text/plain");
    header("Cache-Control: no-store");
    $watched = Viewers::present();
    Viewers::mark();
    // With someone already watching, everything is as current as it's going to be
    if ($watched) { exit("OK\n"); }
}

// Overlapping runs would double up on paid requests. Cron can skip a turn, but a visitor is waiting
// for this, so give a run that's in progress a few seconds to finish.
$lock = fopen(__DIR__ . "/tracker.lock", "c");
$giveUp = microtime(true) + ($visitor ? 15 : 0);
while (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    if (!$lock || microtime(true) >= $giveUp) { exit("Already running\n"); }
    usleep(50000);
}

$config = json_decode((string) file_get_contents(__DIR__ . "/.config/config.json"), true);
if (!is_array($config)) { http_response_code(500); exit("Missing or invalid .config/config.json\n"); }
$state = is_file(STATE_FILE) ? json_decode(substr((string) file_get_contents(STATE_FILE), strlen(STATE_GUARD)), true) : null;

$force = !$visitor && in_array("--force", $argv, true);
$tracker = new Tracker($config, is_array($state) ? $state : [], time(), Viewers::present(), $force);
$save = function () use ($tracker) {
    write_json(STATE_FILE, $tracker->state(), STATE_GUARD);
    write_json(OUTPUT_FILE, $tracker->output());
};
$tracker->run($save);
$save();

foreach ($tracker->log() as $line) { error_log("wheresphilly: $line"); }
if (!$visitor) {
    $spend = $tracker->state()["spend"];
    printf("OK. AeroAPI spend for %s: $%.3f over %d calls\n", $spend["month"], $spend["usd"], $spend["calls"]);
} else {
    echo "OK\n";
}
