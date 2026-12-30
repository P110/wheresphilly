/* Where's Philly Dashboard: fetching data and keeping the page moving
 *
 *   flight_data.json  the roster and flight details, written every minute by get_flight_data.php
 *   live.php          the aircraft's position, no more than a few seconds old
 */

const REFRESH_MS = 15000;
const LIVE_MS = 5000;

let data = null;
let live = null;                // the latest full reading from live.php
let liveTrail = [];

const featuredSector = () => data.sectors.find((sector) => sector.key === data.featured) || null;

async function fetchJson(url) {
    const response = await fetch(url, {cache: "no-store"});
    if (!response.ok) { throw new Error(`HTTP ${response.status}`); }
    syncClock(response);
    return response.json();
}

async function refresh() {
    try {
        const latest = await fetchJson(`./flight_data.json?t=${Date.now()}`);
        if (latest.version !== 3) { throw new Error("flight_data.json is from another version"); }
        const changed = data === null || latest.lastUpdate !== data.lastUpdate;
        const switched = data !== null && latest.live_registration !== data.live_registration;
        data = latest;
        if (switched || !data.live_registration) { live = null; liveTrail = []; }
        if (changed) { drawPanel(); drawMap(); }
    } catch (error) {
        console.error("Could not refresh flight data:", error);
        if (data === null) {
            $("answer").textContent = "Lost him for a moment";
            $("answer_detail").textContent = "The flight data isn't loading. Trying again shortly.";
        }
    }
}

async function refreshLive() {
    if (!data || !data.live_registration || document.hidden) { return; }
    try {
        const latest = await fetchJson("./live.php");
        // It may have moved on to his next aircraft before flight_data.json has been re-read
        if (latest.registration !== data.live_registration) { return; }
        if (latest.live) { live = latest.live; }
        liveTrail = latest.trail;
        await lookDown();
        drawLive();
        drawMap();
    } catch (error) {
        console.error("Could not refresh the live position:", error);
    }
}

/** The newest position from either source. Only live.php's has the full set of instruments. */
function latestPosition() {
    const sector = featuredSector();
    const point = sector && sector.track[sector.track.length - 1];
    if (live && (!point || live.time >= point[5])) { return live; }
    return point ? {lon: point[0], lat: point[1], altitude: point[2], speed: point[3], heading: point[4], time: point[5]} : null;
}

/** Takeoff and touchdown show up in the live feed before the flight's official status changes. */
function livePhase(sector) {
    if (!live || sector.key !== data.active) { return sector.phase; }
    if (sector.phase === "taxiing" && !live.ground) { return "airborne"; }
    if (sector.phase === "airborne" && live.ground && live.time > sector.off.actual + 600) { return "landed"; }
    return sector.phase;
}

/** The recorded trail plus anything newer from the live feed. */
function fullTrail(sector) {
    if (sector.key !== data.active) { return []; }
    const last = sector.track[sector.track.length - 1];
    const since = last ? last[5] : best(sector.dep);
    return [...sector.track, ...liveTrail.filter((point) => point[5] > since)];
}

/* ================
 * Start
 * ================ */

$("view_toggle").addEventListener("click", () => { setFollowing(!following); frameMap(); });
document.addEventListener("visibilitychange", async () => {
    if (!document.hidden) { await refresh(); refreshLive(); }
});
setInterval(refresh, REFRESH_MS);
setInterval(refreshLive, LIVE_MS);
setInterval(() => { if (data) { drawFreshness(featuredSector()); } }, 1000);
initialiseMap();
refresh().then(refreshLive);
