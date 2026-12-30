/* Where's Philly Dashboard: turning numbers into words */

const $ = (id) => document.getElementById(id);

// Visitors' clocks can be minutes out, which matters for "12 s ago", so follow the server's
let clockOffset = 0;
const now = () => Date.now() / 1000 + clockOffset;
function syncClock(response) {
    const server = Date.parse(response.headers.get("Date"));
    if (server) { clockOffset = (server - Date.now()) / 1000; }
}

const escapeHtml = (value) => String(value ?? "").replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
const number = (value) => Math.round(value).toLocaleString("en-GB");
const clock = (ts, timeZone = "Europe/London") => new Date(ts * 1000).toLocaleTimeString("en-GB", {hour: "2-digit", minute: "2-digit", timeZone});
const day = (date) => new Date(`${date}T12:00:00Z`).toLocaleDateString("en-GB", {weekday: "long", day: "numeric", month: "long"});
const bearing = (degrees) => `${String(Math.round(degrees)).padStart(3, "0")}°`;
const compass = (degrees) => ["N", "NE", "E", "SE", "S", "SW", "W", "NW"][Math.round(degrees / 45) % 8];
const best = (event) => event ? event.actual ?? event.estimated ?? event.scheduled : null;
const times = (count) => count === 1 ? "once" : count === 2 ? "twice" : `${number(count)} times`;
const ordinal = (n) => `${number(n)}${n % 100 >= 11 && n % 100 <= 13 ? "th" : ["th", "st", "nd", "rd"][n % 10] ?? "th"}`;

function duration(seconds) {
    const minutes = Math.max(0, Math.round(seconds / 60));
    const hours = Math.floor(minutes / 60);
    if (hours === 0) { return `${minutes} min`; }
    return minutes % 60 ? `${hours} h ${minutes % 60} min` : `${hours} h`;
}

const ago = (seconds) => seconds < 90 ? `${Math.max(0, Math.round(seconds))} s ago` : `${duration(seconds)} ago`;

function delay(event) {
    if (!event || !event.scheduled) { return ""; }
    const minutes = Math.round((best(event) - event.scheduled) / 60);
    if (minutes >= 1) { return `<span class="${minutes >= 30 ? "very_late" : "late"}">${duration(minutes * 60)} late</span>`; }
    if (minutes <= -1) { return `<span class="early">${duration(minutes * -60)} early</span>`; }
    return `<span class="early">On time</span>`;
}

/** Local time at an airport, only when it differs from the UK time shown everywhere else. */
function localTime(ts, timeZone) {
    if (!timeZone || !ts || clock(ts, timeZone) === clock(ts)) { return ""; }
    return `${clock(ts, timeZone)} local`;
}

/** Great-circle distance in nautical miles between {lat, lon} points. */
function distanceNm(a, b) {
    const rad = Math.PI / 180;
    const h = Math.sin((b.lat - a.lat) * rad / 2) ** 2
        + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin((b.lon - a.lon) * rad / 2) ** 2;
    return 2 * 3440.065 * Math.asin(Math.min(1, Math.sqrt(h)));
}

const miles = (nm) => `${number(nm * 1.15078)} mi`;

/** A METAR as [short description, supporting details]. */
function describeWeather(report) {
    const codes = {TS: "thunderstorms", SN: "snow", RA: "rain", DZ: "drizzle", FG: "fog", BR: "mist", HZ: "haze", GR: "hail", PL: "ice pellets", DU: "dust", SA: "sand"};
    const cover = {CAVOK: "clear", CLR: "clear", SKC: "clear", NSC: "clear", NCD: "clear", FEW: "mostly clear", SCT: "partly cloudy", BKN: "mostly cloudy", OVC: "overcast", OVX: "sky obscured"};
    const conditions = report.conditions || "";
    const found = Object.keys(codes).filter((code) => conditions.includes(code)).map((code) => codes[code]);
    const strength = conditions.startsWith("-") ? "light " : conditions.startsWith("+") ? "heavy " : "";
    const summary = found.length ? `${strength}${found.join(" and ")}` : cover[report.cover] ?? "";

    const details = [];
    if (report.wind_speed === 0) { details.push("Calm"); }
    else if (report.wind_speed != null) {
        const from = typeof report.wind_from === "number" ? `from the ${compass(report.wind_from)}` : "variable";
        details.push(`Wind ${report.wind_speed} kts ${from}${report.wind_gust ? `, gusting ${report.wind_gust}` : ""}`);
    }
    if (report.visibility) {
        const km = parseFloat(report.visibility) * 1.609;
        details.push(`Visibility ${report.visibility.includes("+") ? "10 km or more" : `${km < 5 ? km.toFixed(1) : Math.round(km)} km`}`);
    }
    if (report.cloud_base) { details.push(`Cloud from ${number(report.cloud_base)} ft`); }
    if (report.pressure) { details.push(`${Math.round(report.pressure)} hPa`); }
    return [summary, details];
}
