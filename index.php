<?php
/** Adds the file's modified time so browsers pick up changes straight away. */
function asset(string $path): string { return "./$path?v=" . filemtime(__DIR__ . "/$path"); }

$config = json_decode((string) @file_get_contents(__DIR__ . "/.config/config.json"), true) ?: [];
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
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700&family=Overpass+Mono:wght@600;700&family=Varela+Round&display=swap">
    <link rel="stylesheet" href="https://api.mapbox.com/mapbox-gl-js/v3.8.0/mapbox-gl.css">
    <link rel="stylesheet" href="<?= asset("assets/css/main.css") ?>">

    <script defer src="https://api.mapbox.com/mapbox-gl-js/v3.8.0/mapbox-gl.js"></script>
    <script>const MAP_TOKEN = <?= json_encode($config["mapbox_token"] ?? "", JSON_HEX_TAG) ?>;</script>
<?php foreach (["format", "charts", "panel", "map", "main"] as $script): ?>
    <script defer src="<?= asset("assets/js/$script.js") ?>"></script>
<?php endforeach ?>
</head>
<body>

<main class="map_area">
    <div id="map" aria-label="Map showing where Philly is"></div>
    <button id="view_toggle" type="button" hidden>Follow plane</button>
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
