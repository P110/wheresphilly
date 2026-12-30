/* Where's Philly Dashboard: everything beside the map
 *
 * The panel is built from flight_data.json when the facts change. Numbers that move every few
 * seconds are written into [data-live] slots, so they update without redrawing around the reader.
 */

const POSITION_OLD_S = 300;     // after this, say when he was last seen
const DATA_STALE_S = 600;       // the updater runs every minute, so this long means it has stopped
const ROSTER_STALE_S = 12 * 3600;
const INSTRUMENTS = ["Altitude", "Climb rate", "Ground speed", "Heading", "Airspeed", "Mach", "Wind",
    "Outside air", "Autopilot altitude", "GPS altitude", "Squawk", "Position"];

let drawnFacts = null;

function drawPanel() {
    // Track, progress and timestamps change constantly without changing what needs building
    const moving = ["track", "progress", "lastUpdate", "rosterUpdate", "checked", "status_due"];
    const facts = JSON.stringify(data, (key, value) => moving.includes(key) ? undefined : value);
    if (facts !== drawnFacts) {
        drawnFacts = facts;
        drawFlight(featuredSector());
        drawLists();
    }
    drawLive();
}

/* ================
 * Headline and status
 * ================ */

/** The answer to the question in the page title, as [headline, detail]. */
function answer() {
    const place = data.last_seen ? data.last_seen.name : null;
    const sector = featuredSector();
    const duty = data.others[0];

    switch (data.mode) {
        case "flying": {
            const to = sector.destination.name;
            const arrival = best(sector.arr);
            const phase = livePhase(sector);
            if (phase === "taxiing") { return [`Taxiing out at ${sector.origin.name}`, `Heading to ${to}`]; }
            if (phase === "landed") { return [`Just landed at ${to}`, "Taxiing to the gate"]; }
            const landing = arrival > now() ? `arriving in ${duration(arrival - now())}` : "arriving any minute";
            return [`Flying to ${to}`, overhead ? `Over ${overhead}, ${landing}` : landing.replace("a", "A")];
        }
        case "waiting": {
            const departs = best(sector.dep);
            const time = departs ? clock(departs) : sector.start;
            const verb = departs && departs < now() ? "was due to leave at" : "leaves at";
            return [`At ${sector.origin.name}`, time ? `Next flight, to ${sector.destination.name}, ${verb} ${time}` : `Flying to ${sector.destination.name} next`];
        }
        case "finished":
            return [place ? `Finished for today at ${place}` : "Finished for today", ""];
        case "standby":
            return [duty.label, [place, duty.start && duty.end ? `${duty.start} to ${duty.end}` : ""].filter(Boolean).join(", ")];
        case "other":
            return [duty.label, duty.start && duty.end ? `${duty.start} to ${duty.end}` : ""];
        default:
            return ["Not flying today", place ? `Last seen at ${place}` : ""];
    }
}

/** The frosted card shown over the map whenever he isn't on a flight. */
function drawIdle(headline, detail) {
    const idle = data.active === null;
    document.body.classList.toggle("idle", idle);
    if (!idle) { return; }

    const next = nextRoster();
    if ($("idle_answer").textContent !== headline) { $("idle_answer").textContent = headline; }
    // While he's waiting to leave, the next roster below already says where to and when
    $("idle_detail").textContent = data.mode === "waiting" && !waking ? "" : detail;
    $("idle_next").innerHTML = next
        ? `<strong>Next roster: ${next.when}</strong>${escapeHtml(next.what)}`
        : "<strong>Nothing else on his roster yet</strong>";
}

/** What he's doing next: the rest of today's flights, or the next day he's working. */
function nextRoster() {
    const position = data.sectors.findIndex((sector) => sector.key === data.upcoming);
    if (position >= 0) {
        const flights = data.sectors.slice(position);
        const time = best(flights[0].dep) ? clock(best(flights[0].dep)) : flights[0].start;
        return {when: `today${time ? ` at ${time}` : ""}`, what: journey(flights)};
    }
    if (!data.next_duty) { return null; }
    const {date, duties} = data.next_duty;
    const [first] = duties;
    const time = !first.start ? "" : first.end ? `, ${first.start} to ${first.end}` : ` at ${first.start}`;
    const flights = duties.filter((duty) => duty.kind === "flight");
    return {when: day(date) + time, what: first.kind === "flight" ? journey(flights) : first.label};
}

/** A day's flights as one line: Liverpool → Jersey → Liverpool. */
const journey = (flights) => [flights[0].origin.name, ...flights.map((flight) => flight.destination.name)].join(" → ");

/** A flight that should have left but hasn't is late, whatever the last estimate said. */
const overdue = (sector) => sector.phase === "scheduled" && now() - best(sector.dep) >= 5 * 60;

function pill(sector) {
    const late = sector.dep && (overdue(sector) ? now() : best(sector.dep)) - sector.dep.scheduled >= 15 * 60;
    const [style, text] = sector.diverted ? ["problem", "Diverted"] : {
        scheduled: late ? ["problem", "Delayed"] : ["", "Scheduled"],
        taxiing: ["moving", "Taxiing"],
        airborne: ["moving", "In the air"],
        landed: ["moving", "Landed"],
        arrived: ["done", "Arrived"],
        cancelled: ["problem", "Cancelled"],
        unlisted: ["", "Rostered"],
        unknown: ["", "No recent data"],
    }[livePhase(sector)];
    return `<span class="status ${style}">${text}</span>`;
}

/* ================
 * Flight in full
 * ================ */

const section = (title, body) => body ? `<section class="block"><h2>${title}</h2>${body}</section>` : "";

function facts(rows) {
    const shown = rows.filter(([, value]) => value);
    return shown.length ? `<dl class="facts">${shown.map(([name, value]) => `<div><dt>${name}</dt><dd>${value}</dd></div>`).join("")}</dl>` : "";
}

function drawFlight(sector) {
    $("flight").hidden = !sector;
    if (!sector) { $("flight").innerHTML = ""; return; }

    const photo = sector.aircraft?.photo;
    const figure = photo ? `
        <figure>
            <img src="${escapeHtml(photo.url)}" alt="Philly's aircraft, ${escapeHtml(sector.registration)}" onerror="this.parentNode.remove()">
            <figcaption><a href="${escapeHtml(photo.link)}">Photo: airport-data.com</a></figcaption>
        </figure>` : "";

    $("flight").innerHTML = `
        <div class="card">
            ${figure}
            <div class="card_body">
                <div class="flight_title">
                    <strong>${escapeHtml(sector.code)}</strong>
                    <span class="quiet">${[sector.registration, sector.aircraft?.type].filter(Boolean).map(escapeHtml).join(", ")}</span>
                    <span class="flight_status" data-live="pill"></span>
                </div>
                <div class="route">
                    <b>${escapeHtml(sector.origin.code)}</b>
                    <div class="progress" role="progressbar" aria-label="Journey progress" aria-valuemin="0" aria-valuemax="100">
                        <i></i><img src="./assets/img/aircraft.png" alt="">
                    </div>
                    <b>${escapeHtml(sector.destination.code)}</b>
                </div>
                <div class="ends">${flightEnd(sector.origin, sector.from, sector.dep)}${flightEnd(sector.destination, sector.to, sector.arr)}</div>
                <p class="remaining quiet" data-live="remaining"></p>
            </div>
        </div>
        <section class="block" id="live_block" hidden>
            <h2>Live <small data-live="age"></small></h2>
            <dl class="instruments">${INSTRUMENTS.map((name) => `<div data-stat="${name}"><dt>${name}</dt><dd></dd></div>`).join("")}</dl>
        </section>
        <section class="block" id="charts_block" hidden><h2>Flight profile</h2><div id="charts"></div></section>
        ${section("Timeline", timeline(sector))}
        ${section("Weather", weather(sector.origin, sector.from) + weather(sector.destination, sector.to))}
        ${section("Aircraft", aircraft(sector))}
        ${section("Flight plan", flightPlan(sector))}
        ${section("Philly's logbook", logbook(sector))}`;
}

function flightEnd(place, airport, event) {
    const where = [airport.terminal && `Terminal ${airport.terminal}`, airport.gate && `Gate ${airport.gate}`, airport.baggage && `Bags ${airport.baggage}`].filter(Boolean);
    const time = best(event);
    return `
        <div>
            <span>${escapeHtml(place.name)}</span>
            <strong>${time ? clock(time) : "–"}</strong>
            ${delay(event)}
            <span>${localTime(time, airport.timezone)}</span>
            <span>${where.map(escapeHtml).join(", ")}</span>
        </div>`;
}

function timeline(sector) {
    if (!sector.dep) { return ""; }
    const runway = (airport) => airport.runway ? `Runway ${escapeHtml(airport.runway)}` : "";
    const rows = [
        ["Leaves the gate", "Left the gate", sector.dep, ""],
        ["Takes off", "Took off", sector.off, runway(sector.from)],
        ["Lands", "Landed", sector.on, runway(sector.to)],
        ["Reaches the gate", "Reached the gate", sector.arr, ""],
    ].filter(([, , event]) => best(event));
    return `<ol class="timeline">${rows.map(([before, after, event, note]) => `
        <li class="${event.actual ? "past" : ""}">
            <time>${clock(best(event))}</time>
            <span>${event.actual ? after : before}${note ? `<small>${note}</small>` : ""}</span>
            <small>${event.scheduled && clock(event.scheduled) !== clock(best(event)) ? `Planned ${clock(event.scheduled)}` : ""}</small>
        </li>`).join("")}</ol>`;
}

function weather(place, airport) {
    const report = airport.weather;
    if (!report) { return ""; }
    const [summary, details] = describeWeather(report);
    return `
        <div class="weather">
            <b>${report.temperature == null ? "–" : `${Math.round(report.temperature)}°C`}</b>
            <div>
                <p>${escapeHtml(place.name)}${summary ? `: ${escapeHtml(summary)}` : ""}</p>
                <p class="quiet">${details.map(escapeHtml).join(". ")}</p>
                <details><summary>Report from ${clock(report.time)}</summary><code>${escapeHtml(report.raw)}</code></details>
            </div>
        </div>`;
}

function aircraft(sector) {
    const mine = (leg) => data.sectors.some((s) => s.code === leg.code);
    const legs = sector.aircraft_day.length > 1 ? `
        <h3>${escapeHtml(sector.registration)}'s day</h3>
        <ul class="legs">${sector.aircraft_day.map((leg) => `
            <li class="${mine(leg) ? "mine" : ""}">
                <time>${clock(best(leg.out))}</time>
                <span>${escapeHtml(leg.origin)} to ${escapeHtml(leg.destination)}${mine(leg) ? " with Philly" : ""}</span>
                <span class="code">${escapeHtml(leg.code)}</span>
            </li>`).join("")}</ul>` : "";
    return facts([
        ["Type", escapeHtml(sector.aircraft?.type ?? sector.aircraft_type)],
        ["Registration", escapeHtml(sector.registration)],
        ["Operator", escapeHtml(sector.aircraft?.owner)],
        ["Radio callsign", escapeHtml(sector.callsign ?? live?.callsign)],
        ["Transponder address", escapeHtml(sector.aircraft?.hex)],
    ]) + legs;
}

function flightPlan(sector) {
    const plan = sector.filed;
    const route = plan.route ? `<details><summary>Filed route</summary><code>${escapeHtml(plan.route)}</code></details>` : "";
    return facts([
        ["Direct distance", sector.distance && `${miles(sector.distance)} (${number(sector.distance)} nm)`],
        ["Planned flight time", plan.duration && duration(plan.duration)],
        ["Planned cruise", plan.altitude && `${number(plan.altitude)} ft`],
        ["Planned airspeed", plan.speed && `${number(plan.speed)} kts`],
    ]) + route;
}

function logbook(sector) {
    if (!data.logbook.sectors) { return ""; }
    const before = sector.flown_before;
    const route = `${escapeHtml(sector.origin.name)} to ${escapeHtml(sector.destination.name)}`;
    const lines = [`This is his ${before.route ? ordinal(before.route + 1) : "first"} time flying ${route}.`];
    if (sector.registration) {
        lines.push(before.aircraft
            ? `He's flown ${escapeHtml(sector.registration)} ${times(before.aircraft)} before.`
            : `It's his first day in ${escapeHtml(sector.registration)}.`);
    }
    lines.push(`Before today he'd flown ${number(data.logbook.sectors)} sectors through ${data.logbook.airports} airports.`);
    return `<p>${lines.join(" ")}</p>`;
}

/* ================
 * Moving numbers
 * ================ */

function slot(name, html) {
    const element = document.querySelector(`[data-live="${name}"]`);
    if (element && element.innerHTML !== html) { element.innerHTML = html; }
}

function drawLive() {
    const sector = featuredSector();
    const [headline, detail] = answer();
    if ($("answer").textContent !== headline) { $("answer").textContent = headline; }
    // What's on screen could be hours old when nobody has been watching
    const checking = waking && data.status_due ? "Checking for the latest…" : "";
    $("answer_detail").textContent = checking || detail;
    drawIdle(headline, checking || detail);
    drawFreshness(sector);
    if (!sector) { return; }

    slot("pill", pill(sector));
    drawProgress(sector);
    drawInstruments(latestPosition());

    const trail = fullTrail(sector);
    $("charts_block").hidden = trail.length < 3;
    if (trail.length >= 3 && !$("charts").matches(":hover")) { drawCharts($("charts"), trail); }
}

function drawProgress(sector) {
    const phase = livePhase(sector);
    const point = latestPosition();
    let progress = ["landed", "arrived"].includes(phase) ? 100 : sector.progress;
    let remaining = "";
    if (phase === "airborne" && point && located(sector.origin) && located(sector.destination)) {
        const flown = distanceNm(sector.origin, point);
        const left = distanceNm(point, sector.destination);
        progress = 100 * flown / (flown + left);
        const since = sector.off.actual ?? sector.dep.actual;
        remaining = `${miles(left)} to go, ${duration(now() - since)} in the air so far`;
    } else if (phase === "scheduled" && live && located(sector.origin)) {
        const away = distanceNm(live, sector.origin);
        remaining = away < 5 ? "His aircraft is at the airport" : `His aircraft is ${miles(away)} from ${escapeHtml(sector.origin.name)}`;
    }
    slot("remaining", remaining);
    const bar = document.querySelector(".progress");
    bar.setAttribute("aria-valuenow", Math.round(progress));
    bar.querySelector("i").style.width = `${progress}%`;
    // Kept inside the bar so it never covers the airport codes
    bar.querySelector("img").style.left = `calc(15px + (100% - 30px) * ${progress / 100})`;
}

function drawInstruments(point) {
    $("live_block").hidden = !point;
    if (!point) { return; }
    const {climb, ground} = point;
    const known = (value, text) => value == null ? "" : text(value);
    const values = {
        "Altitude": ground ? "On the ground" : `${number(point.altitude)} ft`,
        "Climb rate": ground ? "" : known(climb, (v) => Math.abs(v) < 150 ? "Level" : `${v > 0 ? "↑" : "↓"} ${number(Math.abs(v))} ft/min`),
        "Ground speed": `${number(point.speed)} kts`,
        "Heading": known(point.heading, (v) => `${bearing(v)} ${compass(v)}`),
        "Airspeed": known(point.airspeed, (v) => `${number(v)} kts`),
        "Mach": known(point.mach, (v) => v.toFixed(2)),
        "Wind": point.wind_from == null ? "" : known(point.wind_speed, (v) => `${v} kts from ${compass(point.wind_from)}`),
        "Outside air": known(point.temperature, (v) => `${v}°C`.replace("-", "−")),
        "Autopilot altitude": known(point.selected_altitude, (v) => `${number(Math.round(v / 100) * 100)} ft`),
        "GPS altitude": ground ? "" : known(point.gps_altitude, (v) => `${number(v)} ft`),
        "Squawk": known(point.squawk, String),
        "Position": `${Math.abs(point.lat).toFixed(3)}° ${point.lat < 0 ? "S" : "N"}, ${Math.abs(point.lon).toFixed(3)}° ${point.lon < 0 ? "W" : "E"}`,
    };
    document.querySelectorAll("[data-stat]").forEach((element) => {
        const value = values[element.dataset.stat];
        element.hidden = !value;
        element.lastElementChild.textContent = value;
    });
}

/** Says plainly when what's on screen might be out of date. Runs every second. */
function drawFreshness(sector) {
    const age = now() - data.lastUpdate;
    const rosterAge = now() - data.rosterUpdate;
    const point = latestPosition();
    const positionAge = point ? now() - point.time : 0;
    const airborne = sector && livePhase(sector) === "airborne";
    if (point) { slot("age", `${ago(positionAge)}${point.source ? ` from ${point.source}` : ""}`); }

    let warning = "";
    if (age > DATA_STALE_S) { warning = `Updates have stopped. This is from ${ago(age)}.`; }
    else if (data.rosterUpdate === null) { warning = "The roster can't be loaded at the moment."; }
    else if (rosterAge > ROSTER_STALE_S) { warning = `The roster hasn't updated for ${duration(rosterAge)}, so changes may be missing.`; }
    else if (waking) { warning = ""; }
    else if (airborne && !point) { warning = "No position yet. He may be out of tracking range."; }
    else if (airborne && positionAge > POSITION_OLD_S) { warning = `Out of tracking range. Last seen ${ago(positionAge)}.`; }

    $("stale").hidden = warning === "";
    if ($("stale").textContent !== warning) { $("stale").textContent = warning; }
    const checked = sector ? sector.checked : data.lastUpdate;
    $("updated").textContent = checked ? `Flight details checked ${ago(now() - checked)}` : "";
}

/* ================
 * Today and next
 * ================ */

function drawLists() {
    const today = [...data.sectors.map(sectorRow), ...data.others.map(dutyRow)];
    // A single sector that's already shown in full above doesn't need repeating
    const redundant = today.length === 1 && data.featured !== null;
    $("today").hidden = today.length === 0 || redundant;
    $("today").innerHTML = `<h2>Today</h2><ul class="sectors">${today.join("")}</ul>`;

    const next = data.next_duty;
    $("next_duty").hidden = !next;
    if (next) {
        $("next_duty").innerHTML = `<h2>Next: ${day(next.date)}</h2><ul class="sectors">${next.duties.map(dutyRow).join("")}</ul>`;
    }
}

function sectorRow(sector) {
    const departs = best(sector.dep);
    let detail = "";
    if (sector.phase === "arrived") { detail = `Arrived ${clock(best(sector.arr))} ${delay(sector.arr)}`; }
    else if (sector.phase === "scheduled") {
        detail = overdue(sector) ? `<span class="late">Not left yet</span>` : `Due in at ${clock(best(sector.arr))} ${delay(sector.dep)}`;
    }
    return `
        <li>
            <time>${departs ? clock(departs) : sector.start ?? ""}</time>
            <span>${escapeHtml(sector.origin.name)} to ${escapeHtml(sector.destination.name)}</span>
            ${pill(sector)}
            <span class="detail"><span class="code">${escapeHtml(sector.code)}</span> ${detail}</span>
        </li>`;
}

function dutyRow(duty) {
    if (duty.kind !== "flight") {
        const until = duty.end ? `Until ${duty.end}` : "";
        return `<li><time>${duty.start ?? ""}</time><span>${escapeHtml(duty.label)}</span><span></span><span class="detail">${until}</span></li>`;
    }
    return `
        <li>
            <time>${duty.start ?? ""}</time>
            <span>${escapeHtml(duty.origin.name)} to ${escapeHtml(duty.destination.name)}</span>
            <span class="code">${escapeHtml(duty.code)}</span>
        </li>`;
}
