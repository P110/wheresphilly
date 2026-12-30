<?php
/** Adds the file's modified time so browsers pick up changes straight away. */
function asset(string $path): string { return "./$path?v=" . filemtime(__DIR__ . "/$path"); }

$config = json_decode((string) @file_get_contents(__DIR__ . "/.config/config.json"), true) ?: [];

// Written with JSON_HEX_TAG, so it's safe inside a script element
$data = (string) @file_get_contents(__DIR__ . "/flight_data.json");
if (json_decode($data) === null) { $data = "null"; }
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <title>Where's Philly?</title>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#101a2c">
    <meta name="description" content="Follow Philly around Europe, one sector at a time.">
    <link rel="icon" type="image/png" href="./assets/img/philly_square.png">
    <link rel="apple-touch-icon" href="./assets/img/philly_square.png">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <!-- media="print" until loaded, so a slow font or map stylesheet can't hold up the page -->
    <link rel="stylesheet" media="print" onload="this.media='all'" href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700&family=Overpass+Mono:wght@600;700&family=Varela+Round&display=swap">
    <link rel="stylesheet" href="https://api.mapbox.com/mapbox-gl-js/v3.8.0/mapbox-gl.css" media="print" onload="this.media='all'">
    <link rel="stylesheet" href="<?= asset("assets/css/main.css") ?>">

    <script>const MAP_TOKEN = <?= json_encode($config["mapbox_token"] ?? "", JSON_HEX_TAG) ?>;</script>
    <script>
        // The last known details, so there's something to show at once, and the first two requests,
        // so they're already under way while the scripts below load
        const EARLY = {
            time: <?= time() ?>,
            data: <?= $data ?>,
            live: fetch("./live.php", {cache: "no-store"}),
            wake: fetch("./get_flight_data.php", {cache: "no-store"}),
        };
    </script>
<?php foreach (["format", "charts", "panel", "map", "main"] as $script): ?>
    <script defer src="<?= asset("assets/js/$script.js") ?>"></script>
<?php endforeach ?>
    <!-- Last, because it's by far the biggest: the details shouldn't have to wait for the map -->
    <script defer src="https://api.mapbox.com/mapbox-gl-js/v3.8.0/mapbox-gl.js" onload="initialiseMap()"></script>
</head>
<body>

<main class="map_area">
    <div id="map" aria-label="Map showing where Philly is"></div>
    <button id="view_toggle" type="button" hidden>Follow plane</button>
    <div id="not_flying">
        <img src="./assets/img/philly_square.png" alt="">
        <h1>Where's Philly?</h1>
        <p id="idle_answer" aria-live="polite"></p>
        <p id="idle_detail"></p>
        <p id="idle_next"></p>
    </div>
</main>

<aside class="panel">
    <header class="masthead">
        <img src="./assets/img/philly_square.png" alt="" width="84" height="84">
        <div>
            <h1>Where's Philly?</h1>
            <p id="answer" aria-live="polite">Looking for him…</p>
            <p id="answer_detail"></p>
        </div>
    </header>

    <p id="stale" class="stale" role="status" hidden></p>
    <div id="flight" hidden></div>
    <section id="today" hidden></section>
    <section id="next_duty" hidden></section>

    <footer>
        <p id="updated"></p>
        <p>All times are UK time. Flight data from <a href="https://www.flightaware.com">FlightAware</a>,
            live positions from <a href="https://adsb.fi">adsb.fi</a> and
            <a href="https://www.adsb.lol">adsb.lol</a>
            (<a href="https://opendatacommons.org/licenses/odbl/1-0/">ODbL</a>),
            weather from <a href="https://aviationweather.gov">aviationweather.gov</a>.</p>
    </footer>
</aside>

</body>
</html>
