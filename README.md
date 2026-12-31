# Where's Philly?

Shows where Philly is, using his roster spreadsheet and live flight data.

`get_flight_data.php` writes `flight_data.json`: the roster, flight details and trail. Run it every minute:

```
* * * * * sudo -u www-data php /path/to/wheresphilly/get_flight_data.php >/dev/null 2>&1
```

Run it as the web server's user: it shares its position cache with `live.php`, so both must be able to
write to this folder and its files.

Between those runs the page polls `live.php` every 5 seconds for the aircraft's position. The answer
is cached and shared, so the number of visitors doesn't change the number of upstream requests.

AeroAPI is the only paid source, and it's only used while someone has the page open. Opening the page
requests `get_flight_data.php`, which checks his flights there and then if nobody else was watching.

FlightAware can lag, so the live position overrules it: a takeoff, landing or stop at the gate counts once it's seen, and an
arrival estimate that doesn't fit where the aircraft is gets replaced over the last 300 nm.

Most runs fetch nothing: each source has its own schedule. Use `--force` to refresh everything now.

| Source | Used for | Cost |
|---|---|---|
| OneDrive workbook | Roster, every 30 minutes | Free |
| FlightAware AeroAPI | Times, gates, runways, the aircraft's day, filed route, gaps in the trail | $0.005 to $0.012 a call; first $5 a month is free |
| adsb.fi | Live position and instruments | Free for personal use, 1 request a second, must be credited |
| adsb.lol | Live position when adsb.fi has none | Free, 500 requests a day |
| adsbdb | Aircraft details and photo | Free |
| aviationweather.gov | Airport weather | Free |
| Mapbox | Map, and the country he's over | Free tier |

## Configuration

`.config/config.json` (not in Git, and must not be readable from the web):

| Key | |
|---|---|
| `onedrive_link` | Sharing link for the roster |
| `fa_apikey` | AeroAPI key |
| `mapbox_token` | Mapbox public token (`pk.`), which the page sends to browsers |
| `monthly_budget_usd` | Optional. Paid calls stop for the month at this amount. Default 5 |
| `adsb_lol_key` | Optional |

## Tests

`php tests/run.php` runs offline and spends nothing.
