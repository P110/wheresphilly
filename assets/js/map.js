/* Where's Philly Dashboard: the map
 * MAP_TOKEN is set by index.php.
 */

const GAP_S = 180;              // longer than this between readings and the trail is dotted
const GAP_NM = 5;               // same, between the airport and the first reading
const MAX_GLIDE_S = 120;        // how long to keep the plane moving on its last known heading
const TURN_MS = 500;            // how long the plane takes to swing round to a new heading
const FLYING_KTS = 50;          // slower than this it's taxiing, where headings are unreliable
const reducedMotion = matchMedia("(prefers-reduced-motion: reduce)").matches;

let map = null;
let mapReady = false;
let following = false;
let framedView = null;          // which situation the map was last framed for
let planeMarker = null;
let phillyMarker = null;
let airportMarkers = [];
let shownPosition = null;       // where the plane is drawn, which eases towards where it is
let shownHeading = null;        // which way it's drawn pointing, likewise
let motion = "smooth";          // "held" while catching up after being in the background, then "snap"
let turn = null;                // the swing to a new heading in progress: {from, by, to, start}

const located = (place) => Boolean(place) && place.lat !== undefined;
const lineString = (coordinates, properties = {}) => ({type: "Feature", properties, geometry: {type: "LineString", coordinates}});
const collection = (features) => ({type: "FeatureCollection", features});

function initialiseMap() {
    try {
        map = new mapboxgl.Map({
            container: "map",
            style: "mapbox://styles/mapbox/dark-v11",
            projection: "mercator",
            bounds: [[-11, 35], [20, 60]],
            accessToken: MAP_TOKEN,
            // Both ask to be credited wherever their positions are shown
            customAttribution: ['<a href="https://adsb.fi">adsb.fi</a>', '<a href="https://www.adsb.lol">adsb.lol</a>'],
            dragRotate: false,
            pitchWithRotate: false,
        });
    } catch (error) {
        console.error("Map unavailable:", error); // the panel still works without it
        return;
    }
    map.touchZoomRotate.disableRotation();
    watchGestures();
    map.on("load", () => {
        const layout = {"line-join": "round", "line-cap": "round"};
        // One hue, brighter with height, so climbs and descents show on the trail
        const byAltitude = ["interpolate", ["linear"], ["get", "altitude"], 0, "#9c4a10", 15000, "#ff7a1a", 38000, "#ffd2ab"];
        const dotted = {"line-color": "#a9b4c8", "line-width": 2, "line-dasharray": [1, 3]};
        ["route", "gaps", "waypoints", "track", "track_tip"].forEach((id) => (
            // The trail is lots of short pieces, which Mapbox would drop when zoomed out if it simplified them
            map.addSource(id, {type: "geojson", data: collection([]), tolerance: 0})));
        map.addLayer({id: "route", type: "line", source: "route", layout, paint: dotted});
        map.addLayer({id: "gaps", type: "line", source: "gaps", layout, paint: dotted});
        map.addLayer({id: "track", type: "line", source: "track", layout, paint: {"line-color": byAltitude, "line-width": 3}});
        map.addLayer({id: "track_tip", type: "line", source: "track_tip", layout, paint: {"line-color": byAltitude, "line-width": 3}});
        map.addLayer({id: "waypoints", type: "circle", source: "waypoints", minzoom: 5, paint: {"circle-radius": 3, "circle-color": "#a9b4c8"}});
        map.addLayer({
            id: "waypoint_names", type: "symbol", source: "waypoints", minzoom: 6,
            layout: {"text-field": ["get", "name"], "text-size": 12, "text-offset": [0, 0.8], "text-anchor": "top"},
            paint: {"text-color": "#a9b4c8", "text-halo-color": "#101a2c", "text-halo-width": 1},
        });
        mapReady = true;
        if (data) { drawMap(); }
        requestAnimationFrame(glide);
    });
}

/** Redraws everything except the plane's moment-to-moment movement. */
function drawMap() {
    if (!mapReady || motion === "held") { return; }
    const sector = featuredSector();
    const active = data.active !== null;
    const point = latestPosition();
    const ends = active ? [sector.origin, sector.destination].filter(located) : [];

    drawTrail(active ? fullTrail(sector) : [], sector);

    // The plane, or his face at the airport until its position is known. When he isn't flying the
    // map is only a backdrop, behind the frosted card.
    const showPlane = Boolean(active && point);
    const resting = active && !point ? sector.origin : null;
    // Labels at each end, except under his face
    airportMarkers.forEach((marker) => marker.remove());
    airportMarkers = ends.filter((place) => !resting || place.code !== resting.code).map((place) => {
        const element = document.createElement("div");
        element.className = "airport_marker";
        element.textContent = place.code;
        return new mapboxgl.Marker({element, anchor: "top", offset: [0, 8]}).setLngLat([place.lon, place.lat]).addTo(map);
    });

    if (!showPlane) { shownPosition = shownHeading = turn = null; map.getSource("track_tip").setData(collection([])); }
    planeMarker = placeMarker(planeMarker, "plane_marker", showPlane ? shownPosition ?? [point.lon, point.lat] : null);
    phillyMarker = placeMarker(phillyMarker, "philly_marker", located(resting) ? [resting.lon, resting.lat] : null);
    if (planeMarker && point.heading != null) { turnTo(point.heading); }
    $("view_toggle").hidden = !showPlane;
    drawRoute();

    // Only re-frame when the situation changes, so it never fights someone exploring the map
    const view = `${data.active}|${showPlane}|${data.last_seen ? data.last_seen.code : ""}`;
    if (view !== framedView) {
        framedView = view;
        frameMap();
    }
}

/** Where he's been: solid where he was tracked, dotted across anything that was missed. */
function drawTrail(trail, sector) {
    const tracked = [], gaps = [];
    const place = ([lon, lat]) => ({lon, lat});
    if (trail.length && located(sector.origin) && distanceNm(sector.origin, place(trail[0])) > GAP_NM) {
        gaps.push(lineString(greatCircle(sector.origin, place(trail[0]))));
    }
    trail.slice(1).forEach((point, i) => {
        const previous = trail[i];
        if (point[5] - previous[5] > GAP_S) { gaps.push(lineString(greatCircle(place(previous), place(point)))); }
        else { tracked.push(lineString(curve(previous, point), {altitude: point[2]})); }
    });
    map.getSource("track").setData(collection(tracked));
    map.getSource("gaps").setData(collection(gaps.filter((gap) => gap.geometry.coordinates.length)));
}

/** The dotted line ahead of him: the whole route until he takes off, then only what's left of it. */
function drawRoute() {
    const sector = featuredSector();
    const phase = data.active === null ? null : livePhase(sector);
    const point = latestPosition();
    let start = null, waypoints = [];
    if (phase !== null && !["landed", "arrived"].includes(phase)) {
        start = sector.origin;
        waypoints = sector.waypoints;
        if (phase === "airborne" && point && located(sector.destination)) {
            const [lon, lat] = shownPosition ?? estimatedPosition(point);
            start = {lon, lat};
            const left = distanceNm(start, sector.destination);
            waypoints = waypoints.filter(([lon, lat]) => distanceNm({lon, lat}, sector.destination) < left);
        }
    }

    // The filed route when there is one, otherwise the shortest path
    const ends = start ? [start, sector.destination].filter(located) : [];
    let line = ends.length === 2 ? greatCircle(...ends) : [];
    if (waypoints.length && line.length) {
        line = [line[0], ...waypoints.map(([lon, lat]) => [lon, lat]), line[line.length - 1]];
    }
    // Drawn from the far end, so the dots stay put as the plane reaches them
    map.getSource("route").setData(line.length ? lineString(line.reverse()) : collection([]));
    map.getSource("waypoints").setData(collection(waypoints.map(([lon, lat, name]) => (
        {type: "Feature", properties: {name}, geometry: {type: "Point", coordinates: [lon, lat]}}))));
}

function placeMarker(marker, className, position) {
    if (!position) { marker?.remove(); return null; }
    if (marker) { return marker.setLngLat(position); }
    const element = document.createElement("div");
    element.className = className;
    return new mapboxgl.Marker({element, rotationAlignment: className === "plane_marker" ? "map" : "auto"})
        .setLngLat(position).addTo(map);
}

function frameMap() {
    const sector = featuredSector();
    const point = data.active ? latestPosition() : null;
    const animation = reducedMotion || motion === "snap" ? {duration: 0} : {duration: 1500};
    const places = data.active ? [sector.origin, sector.destination].filter(located) : [data.last_seen].filter(located);
    if (point) { places.push(point); }

    if (following && point) {
        map.easeTo({center: estimatedPosition(point), zoom: 9, ...animation});
    } else if (places.length > 1) {
        const bounds = new mapboxgl.LngLatBounds();
        places.forEach((place) => bounds.extend([place.lon, place.lat]));
        map.fitBounds(bounds, {padding: {top: 90, bottom: 60, left: 60, right: 60}, maxZoom: 10, ...animation});
    } else if (places.length) {
        map.easeTo({center: [places[0].lon, places[0].lat], zoom: 6, ...animation});
    }
}

function setFollowing(value) {
    following = value;
    $("view_toggle").textContent = following ? "Show whole route" : "Follow plane";
    // While following, zoom towards the plane instead of the cursor or fingers. The option is only
    // read when a handler is switched on, so turn each one off first.
    const options = following ? {around: "center"} : undefined;
    [map.scrollZoom, map.touchZoomRotate].forEach((handler) => { handler.disable(); handler.enable(options); });
    map.touchZoomRotate.disableRotation();
}

/* ================
 * Gestures
 * Dragging away stops following. Zooming doesn't, including a pinch, which Mapbox also reports as
 * a drag. Moving the map cancels any gesture in progress, so nothing may do that mid-touch.
 * ================ */

const DRAG_AWAY_PX = 25;        // further than a finger slips while the second one is landing
let holding = false;            // a finger or mouse button is down on the map
let pinched = false;            // this touch has had two fingers down at some point
let holdStart = null;

function watchGestures() {
    const surface = map.getCanvasContainer();
    const begin = (point) => { holding = true; holdStart = [point.clientX, point.clientY]; };
    const moved = (point) => {
        if (!following || !holding || pinched) { return; }
        if (Math.hypot(point.clientX - holdStart[0], point.clientY - holdStart[1]) > DRAG_AWAY_PX) { setFollowing(false); }
    };

    surface.addEventListener("touchstart", (event) => {
        if (event.touches.length === 1) { pinched = false; begin(event.touches[0]); } else { pinched = true; }
    }, {passive: true});
    surface.addEventListener("touchmove", (event) => {
        if (event.touches.length > 1) { pinched = true; }
        moved(event.touches[0]);
    }, {passive: true});
    ["touchend", "touchcancel"].forEach((type) => surface.addEventListener(type, (event) => {
        if (event.touches.length === 0) { holding = false; }
    }));

    surface.addEventListener("mousedown", (event) => { pinched = false; begin(event); });
    window.addEventListener("mousemove", (event) => { if (event.buttons) { moved(event); } });
    window.addEventListener("mouseup", () => { holding = false; });
    window.addEventListener("blur", () => { holding = false; });
}

/** Keeps the plane in the middle at whatever zoom has been chosen, without cutting a gesture short. */
function keepCentred() {
    if (!following || holding || map.isMoving()) { return; }
    const middle = map.project(map.getCenter());
    const drift = map.project(shownPosition).dist(middle);
    // Glide back after a pinch has nudged the map; otherwise just track the plane
    if (drift > 10 && !reducedMotion && motion !== "snap") { map.easeTo({center: shownPosition, duration: 300}); }
    else { map.setCenter(shownPosition); }
}

/* ================
 * Movement
 * ================ */

/** Positions arrive every few seconds, so carry the plane along its heading in between. */
function estimatedPosition(point) {
    const elapsed = Math.min(Math.max(0, now() - point.time), MAX_GLIDE_S);
    if (point.heading == null || point.ground || point.altitude === 0) { return [point.lon, point.lat]; }
    const degrees = point.speed * elapsed / 3600 / 60; // knots to degrees of latitude
    const heading = point.heading * Math.PI / 180;
    return [
        point.lon + degrees * Math.sin(heading) / Math.cos(point.lat * Math.PI / 180),
        point.lat + degrees * Math.cos(heading),
    ];
}

function movePlane() {
    const point = latestPosition();
    if (!point || !planeMarker || motion === "held") { return; }
    const target = estimatedPosition(point);
    // Ease small corrections; jump if the plane has really moved
    const jump = !shownPosition || Math.hypot(target[0] - shownPosition[0], target[1] - shownPosition[1]) > 0.3;
    shownPosition = jump || reducedMotion ? target : shownPosition.map((value, axis) => value + (target[axis] - value) * 0.2);

    planeMarker.setLngLat(shownPosition);
    const last = fullTrail(featuredSector()).pop();
    const tip = [...shownPosition, point.altitude, point.speed, shownHeading];
    map.getSource("track_tip").setData(last ? lineString(curve(last, tip), {altitude: point.altitude}) : collection([]));
    drawRoute();
    keepCentred();
}

/** Starts swinging the plane round to a new heading, whichever way is shorter. */
function turnTo(heading) {
    if (heading === (turn ? turn.to : shownHeading)) { return; }
    if (shownHeading === null || reducedMotion) {
        shownHeading = heading;
        planeMarker.setRotation(heading);
        return;
    }
    turn = {from: shownHeading, by: angleBetween(shownHeading, heading), to: heading, start: performance.now()};
}

function turnPlane(time) {
    if (!turn || !planeMarker) { return; }
    const done = Math.min(1, Math.max(0, time - turn.start) / TURN_MS);
    const eased = done * done * (3 - 2 * done);
    shownHeading = done === 1 ? turn.to : turn.from + turn.by * eased;
    planeMarker.setRotation(shownHeading);
    if (done === 1) { turn = null; }
}

/** Leaves everything where it is until snapIntoPlace(), rather than animate from out-of-date positions. */
function holdStill() {
    motion = "held";
    turn = null;
}

/** Redraws it all where it should be by now, as though the page had been running all along. */
function snapIntoPlace() {
    motion = "snap";
    shownPosition = shownHeading = turn = null;
    drawMap();
    if (mapReady) { movePlane(); }
    motion = "smooth";
}

let lastMove = 0;
function glide(time) {
    turnPlane(time); // every frame, as a quick turn would look jerky at ten a second
    // Ten steps a second is smooth at these speeds without keeping phones busy
    if (data && time - lastMove > (reducedMotion ? 5000 : 100)) {
        lastMove = time;
        movePlane();
    }
    requestAnimationFrame(glide);
}

/* ================
 * Geography
 * ================ */

let overhead = null;            // the country he's over, or null over the sea
let overheadChecked = 0;

/** Looks up the country below him, about once a minute while he's in the air. */
async function lookDown() {
    const sector = featuredSector();
    const point = latestPosition();
    if (!sector || !point || livePhase(sector) !== "airborne") { overhead = null; return; }
    if (Date.now() - overheadChecked < 60000) { return; }
    overheadChecked = Date.now();
    try {
        const query = `longitude=${point.lon}&latitude=${point.lat}&types=country&language=en&access_token=${MAP_TOKEN}`;
        const result = await (await fetch(`https://api.mapbox.com/search/geocode/v6/reverse?${query}`)).json();
        overhead = result.features?.[0]?.properties.name ?? null;
    } catch (error) {
        overhead = null;
    }
}

/** Degrees to turn from one heading to another the short way round: negative is left. */
const angleBetween = (from, to) => ((to - from) % 360 + 540) % 360 - 180;

/**
 * The path between two trail points, bent to match the way he was heading at each. It's the arc of a
 * steady turn, which is how airliners fly them.
 */
function curve(from, to) {
    const ends = [[from[0], from[1]], [to[0], to[1]]];
    const squash = Math.cos((from[1] + to[1]) / 2 * Math.PI / 180); // a degree of longitude against one of latitude
    const across = (to[0] - from[0]) * squash, up = to[1] - from[1];
    const length = Math.hypot(across, up);
    if (length === 0 || Math.min(from[3], to[3]) < FLYING_KTS) { return ends; }

    // How far each heading is off the straight line. A wild one is a bad reading, so go straight there.
    const straight = Math.atan2(across, up) * 180 / Math.PI;
    const [leaving, arriving] = [from[4], to[4]].map((heading) => {
        const off = heading == null ? 0 : angleBetween(straight, heading);
        return Math.abs(off) > 120 ? 0 : off;
    });
    const steps = Math.min(30, Math.ceil((Math.abs(leaving) + Math.abs(arriving)) / 5));
    if (steps < 2) { return ends; }

    // A cubic Bezier whose handles are the length that best fits a circle through this much of a turn
    const bend = Math.min(180, Math.abs(arriving - leaving)) * Math.PI / 180;
    const handle = length / (3 * Math.cos(bend / 4) ** 2);
    const reach = (off) => {
        const angle = (straight + off) * Math.PI / 180;
        return [handle * Math.sin(angle) / squash, handle * Math.cos(angle)];
    };
    const out = reach(leaving), into = reach(arriving);
    const controls = [ends[0], ends[0].map((v, axis) => v + out[axis]), ends[1].map((v, axis) => v - into[axis]), ends[1]];
    return Array.from({length: steps + 1}, (_, i) => {
        const t = i / steps, u = 1 - t;
        const weights = [u ** 3, 3 * u * u * t, 3 * u * t * t, t ** 3];
        return [0, 1].map((axis) => weights.reduce((sum, weight, n) => sum + weight * controls[n][axis], 0));
    });
}

/** Points along the shortest path between two airports, for the dashed line. */
function greatCircle(from, to, steps = 64) {
    const radians = Math.PI / 180;
    const vector = ({lat, lon}) => [
        Math.cos(lat * radians) * Math.cos(lon * radians),
        Math.cos(lat * radians) * Math.sin(lon * radians),
        Math.sin(lat * radians),
    ];
    const a = vector(from), b = vector(to);
    const angle = Math.acos(Math.min(1, a[0] * b[0] + a[1] * b[1] + a[2] * b[2]));
    if (angle === 0) { return []; }
    return Array.from({length: steps + 1}, (_, i) => {
        const p = Math.sin((1 - i / steps) * angle) / Math.sin(angle);
        const q = Math.sin(i / steps * angle) / Math.sin(angle);
        const [x, y, z] = [0, 1, 2].map((axis) => p * a[axis] + q * b[axis]);
        return [Math.atan2(y, x) / radians, Math.atan2(z, Math.hypot(x, y)) / radians];
    });
}
