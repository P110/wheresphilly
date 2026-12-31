/* Where's Philly Dashboard: fetching data and keeping the page moving
 *
 *   flight_data.json  the roster and flight details, written every minute by get_flight_data.php
 *   live.php          the aircraft's position, no more than a few seconds old
 */

const REFRESH_MS = 15000;
const LIVE_MS = 5000;
const HEARTBEAT_MS = 30000;
const CATCH_UP_MS = 3000;       // the longest to hold the map still for fresh positions on coming back

let data = null;
let live = null;                // the latest full reading from live.php
let liveTrail = [];
let received = null;            // the last flight_data.json, to tell when it changes
let lastLive = 0;
let liveChecked = 0;            // when the server last looked for the aircraft
let waking = false;             // the server is looking things up because we've just arrived

const featuredSector = () => data.sectors.find((sector) => sector.key === data.featured) || null;

async function readJson(request) {
    const response = await request;
    if (!response.ok) { throw new Error(`HTTP ${response.status}`); }
    syncClock(response);
    return response.json();
}
const get = (url) => fetch(url, {cache: "no-store"});

/** Takes in a copy of flight_data.json and redraws if anything in it is new. */
function receive(latest) {
    if (latest.version !== 3) { throw new Error("flight_data.json is from another version"); }
    const text = JSON.stringify(latest);
    if (text === received) { return; }
    received = text;
    const switched = !data || latest.live_registration !== data.live_registration;
    data = latest;
    if (switched) { live = null; liveTrail = []; }
    applySighting();
    drawPanel();
    drawMap();
    if (switched && data.live_registration) { refreshLive(); }
}

async function refresh() {
    try {
        receive(await readJson(get(`./flight_data.json?t=${Date.now()}`)));
    } catch (error) {
        console.error("Could not refresh flight data:", error);
        if (data === null) {
            $("answer").textContent = "Lost him for a moment";
            $("answer_detail").textContent = "The flight data isn't loading. Trying again shortly.";
        }
    }
}

/**
 * Tells the server someone's here. If nobody was, it looks everything up there and then, saving
 * each part as it arrives, so keep picking up what's ready until it finishes.
 */
async function wake(request = get("./get_flight_data.php")) {
    if (waking) { return; }
    waking = true;
    const poll = setInterval(refresh, 700);
    try { await request; } catch (error) { console.error("Could not ask for an update:", error); }
    clearInterval(poll);
    await refresh();
    waking = false;
    if (data) { drawLive(); }
}

async function refreshLive(request = null) {
    if (!data || document.hidden) { return; }
    // With no aircraft to follow, this only needs to say that someone's still watching
    if (!request && !data.live_registration && Date.now() - lastLive < HEARTBEAT_MS) { return; }
    lastLive = Date.now();
    try {
        const latest = await readJson(request ?? get("./live.php"));
        if (!latest.watching) { wake(); }
        // It may have moved on to his next aircraft before flight_data.json has been re-read
        if (!latest.registration || latest.registration !== data.live_registration) { return; }
        if (latest.live) { live = latest.live; }
        liveTrail = latest.trail;
        liveChecked = latest.checked;
        applySighting();
        drawPanel();
        drawMap();
        lookDown().then(drawLive);
    } catch (error) {
        console.error("Could not refresh the live position:", error);
    }
}

/** Nothing is fetched in the background, so on coming back get up to date before moving anything. */
async function catchUp() {
    wake();
    if (motion === "held") { return; }
    holdStill();
    const giveUp = Date.now() + CATCH_UP_MS;
    const updates = async () => {
        await Promise.all([refresh(), refreshLive()]);
        // While the server is busy with another request, it answers with an older position
        while (data?.live_registration && now() - liveChecked > 10 && Date.now() < giveUp) {
            await new Promise((resolve) => setTimeout(resolve, 400));
            await refreshLive();
        }
    };
    await Promise.race([updates(), new Promise((resolve) => setTimeout(resolve, CATCH_UP_MS))]);
    snapIntoPlace();
}

/** The newest position from either source. Only live.php's has the full set of instruments. */
function latestPosition() {
    const sector = featuredSector();
    const point = sector && sector.track[sector.track.length - 1];
    if (live && (!point || live.time >= point[5])) { return live; }
    return point ? {lon: point[0], lat: point[1], altitude: point[2], speed: point[3], heading: point[4], time: point[5]} : null;
}

/**
 * Takeoff and touchdown show up in the live feed up to a minute before flight_data.json has them, so
 * bring the flight up to date with what's been seen.
 */
function applySighting() {
    const sector = data.sectors.find((s) => s.key === data.active);
    if (!live || !sector) { return; }
    if (sector.phase === "taxiing" && !live.ground && live.time > sector.dep.actual) {
        sector.phase = "airborne";
        sector.off = {...sector.off, actual: changedAt()};
    } else if (sector.phase === "airborne" && live.ground && live.time > sector.off.actual + 600) {
        sector.phase = "landed";
        sector.on = {...sector.on, actual: changedAt()};
    }
}

/** When he left the ground or touched down: the first reading to match the latest. As Flight::changedAt(). */
function changedAt() {
    let since = live.time;
    for (const point of [...liveTrail].reverse()) {
        if (live.time - point[5] > 180) { break; }
        if ((point[2] === 0) !== live.ground) { return since; }
        since = Math.min(since, point[5]);
    }
    return live.time;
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
document.addEventListener("visibilitychange", () => {
    if (!document.hidden) { catchUp(); }
});
setInterval(refresh, REFRESH_MS);
setInterval(() => refreshLive(), LIVE_MS);
setInterval(() => { if (data) { drawFreshness(featuredSector()); } }, 1000);
clockOffset = EARLY.time - Date.now() / 1000;
waking = true;                  // so the first drawing knows more is on its way
if (EARLY.data?.version === 3) { receive(EARLY.data); }
waking = false;
refreshLive(EARLY.live);
wake(EARLY.wake);
// index.php calls initialiseMap() once the map library has loaded
