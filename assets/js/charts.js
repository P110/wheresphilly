/* Where's Philly Dashboard: altitude and speed over the flight
 * Two charts sharing one time axis, because the measures have different scales.
 */

const CHART = {height: 92, top: 14, bottom: 6};

/** @param points [lon, lat, altitude, speed, heading, time][] */
function drawCharts(container, points) {
    const width = container.clientWidth;
    const start = points[0][5];
    const end = points[points.length - 1][5];
    const last = points[points.length - 1];
    const x = (time) => (time - start) / Math.max(1, end - start) * width;

    const series = [
        {id: "altitude", title: "Altitude", unit: "ft", step: 10000, value: (p) => p[2]},
        {id: "speed", title: "Ground speed", unit: "kts", step: 200, value: (p) => p[3]},
    ];
    container.innerHTML = series.map((s) => {
        const highest = Math.max(...points.map(s.value));
        const max = Math.max(s.step, highest) * 1.05;
        s.y = (value) => CHART.top + (1 - value / max) * (CHART.height - CHART.top - CHART.bottom);
        const line = points.map((p) => `${x(p[5]).toFixed(1)},${s.y(s.value(p)).toFixed(1)}`).join(" L");
        const grid = Array.from({length: Math.floor(max / s.step)}, (_, i) => (i + 1) * s.step).map((value) => `
            <line class="grid" x1="0" x2="${width}" y1="${s.y(value)}" y2="${s.y(value)}"/>
            <text x="0" y="${s.y(value) - 3}">${number(value)}</text>`).join("");
        return `
            <figure class="chart">
                <figcaption><span>${s.title}</span><output id="read_${s.id}"></output></figcaption>
                <svg width="${width}" height="${CHART.height}" role="img" aria-label="${s.title} so far, highest ${number(highest)} ${s.unit}">
                    <path class="area" d="M0,${s.y(0)} L${line} L${width},${s.y(0)} Z"/>
                    ${grid}
                    <line class="axis" x1="0" x2="${width}" y1="${s.y(0)}" y2="${s.y(0)}"/>
                    <path class="line" d="M${line}"/>
                    <line class="cursor" y1="0" y2="${CHART.height}" hidden/>
                    <circle class="dot" r="4"/>
                </svg>
            </figure>`;
    }).join("") + `<div class="chart_times"><span>${clock(start)}</span><span>${clock(end)}</span></div>`;

    const show = (point, pinned) => series.forEach((s) => {
        const output = $(`read_${s.id}`);
        const figure = output.closest("figure");
        output.textContent = `${number(s.value(point))} ${s.unit}${pinned ? ` at ${clock(point[5])}` : ""}`;
        const cursor = figure.querySelector(".cursor");
        cursor.toggleAttribute("hidden", !pinned);
        cursor.setAttribute("x1", x(point[5]));
        cursor.setAttribute("x2", x(point[5]));
        const dot = figure.querySelector(".dot");
        dot.setAttribute("cx", Math.min(width - 4, Math.max(4, x(point[5]))));
        dot.setAttribute("cy", s.y(s.value(point)));
    });
    show(last, false);

    // Assigned rather than added, so redrawing doesn't stack up listeners
    container.onpointermove = (event) => {
        const time = start + (event.clientX - container.getBoundingClientRect().left) / width * (end - start);
        show(points.reduce((a, b) => Math.abs(b[5] - time) < Math.abs(a[5] - time) ? b : a), true);
    };
    container.onpointerleave = () => show(last, false);
}
