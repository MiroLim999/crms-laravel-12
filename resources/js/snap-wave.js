/**
 * The light that runs over the grid while Snap to table works (Align step).
 *
 * A copy of the grid's lines, as they are drawn on the page (bent and tilted
 * ones too), rests in a quiet tint, and a band of the full colour sweeps
 * across it like a loading skeleton. The band moves one way and the lines
 * inside it the other, so the lines stay put and only the light moves: two
 * transforms, which the browser animates off the main thread, smooth while
 * the page is being sent. When the grid has snapped, its new lines show once
 * in full and fade. Nothing is left on the page, or runs, between snaps.
 *
 * The lines are only looked at: the layer never takes the pointer.
 */

const SVG_NS = 'http://www.w3.org/2000/svg';

/** The soft edge and the line itself: a glow without a blur, which would be costly on a big page. */
const STROKES = ['edge', 'core'];

/** The finishing fade's length, a little over its CSS (the layer is then taken out). */
const FADE_MS = 600;

const round = (value) => Math.round(value * 10) / 10;

/** A marker's four corners, turned about its centre, on a page `width` by `height`. */
export function boxCorners(box, width, height) {
    const cx = (box.x + box.w / 2) * width;
    const cy = (box.y + box.h / 2) * height;
    const radians = (Number(box.angle) || 0) * Math.PI / 180;
    const cos = Math.cos(radians);
    const sin = Math.sin(radians);
    const halfW = (box.w * width) / 2;
    const halfH = (box.h * height) / 2;
    return [[-halfW, -halfH], [halfW, -halfH], [halfW, halfH], [-halfW, halfH]]
        .map(([dx, dy]) => [cx + dx * cos - dy * sin, cy + dx * sin + dy * cos]);
}

/**
 * The grid as one SVG path: every row line and every marker's frame. A ledger
 * column gives its two sides only, as the row lines are its top and bottom
 * (unless there are none).
 *
 * @param {{lines?: {x: number, y: number}[][], boxes?: object[]}} grid  In page fractions.
 * @param {number} width   The page's width, in the path's units.
 * @param {number} height  The page's height.
 */
export function gridPath({ lines = [], boxes = [] } = {}, width, height) {
    const open = (points) => `M${points.map(([x, y]) => `${round(x)} ${round(y)}`).join('L')}`;
    const rows = lines
        .filter((line) => line.length > 1)
        .map((line) => open(line.map(({ x, y }) => [x * width, y * height])));
    const frames = boxes.map((box) => {
        const [topLeft, topRight, bottomRight, bottomLeft] = boxCorners(box, width, height);
        return box.kind === 'column' && rows.length > 0
            ? open([topLeft, bottomLeft]) + open([topRight, bottomRight])
            : `${open([topLeft, topRight, bottomRight, bottomLeft])}Z`;
    });
    return [...rows, ...frames].join('');
}

export class SnapWave {
    /**
     * @param {object} options
     * @param {HTMLElement} options.overlay  The markers' overlay, the size of the page.
     * @param {() => {lines: {x: number, y: number}[][], boxes: object[], width: number, height: number}} options.grid
     *   The grid as it stands (page fractions), and the page's size in pixels.
     */
    constructor({ overlay, grid }) {
        this.overlay = overlay;
        this.grid = grid;
        this.layer = null;
        this.fadeTimer = 0;
        // What is drawn now: drawn again only when the grid has changed.
        this.drawn = null;
    }

    /** Light the grid up and keep the waves running until stop(). */
    start() {
        this.remove();
        this.layer = document.createElement('div');
        this.layer.className = 'snap-wave';
        this.layer.setAttribute('aria-hidden', 'true');
        // The whole grid: its resting tint, and the finishing light.
        const whole = createLines();
        whole.classList.add('snap-wave__whole');
        const band = document.createElement('div');
        band.className = 'snap-wave__band';
        const still = document.createElement('div');
        still.className = 'snap-wave__still';
        still.appendChild(createLines());
        band.appendChild(still);
        this.layer.append(whole, band);

        this.refresh();
        this.overlay.appendChild(this.layer);
        this.overlay.classList.add('is-snapping');
    }

    /** Follow the grid: its lines changed while the waves run. */
    refresh() {
        if (!this.layer) return;
        const { width, height, ...grid } = this.grid();
        const d = width > 0 && height > 0 ? gridPath(grid, width, height) : '';
        const viewBox = `0 0 ${Math.max(1, width)} ${Math.max(1, height)}`;
        if (this.drawn === viewBox + d) return;
        this.drawn = viewBox + d;
        this.layer.querySelectorAll('svg').forEach((svg) => {
            svg.setAttribute('viewBox', viewBox);
            svg.querySelectorAll('path').forEach((path) => path.setAttribute('d', d));
        });
    }

    /**
     * The work is over. `snapped`: the grid has its new lines, which light up
     * once; else the waves just fade.
     */
    stop({ snapped = false } = {}) {
        this.overlay.classList.remove('is-snapping');
        if (!this.layer) return;
        this.refresh();
        this.layer.classList.add(snapped ? 'is-snapped' : 'is-stopped');
        window.clearTimeout(this.fadeTimer);
        this.fadeTimer = window.setTimeout(() => this.remove(), FADE_MS);
    }

    remove() {
        window.clearTimeout(this.fadeTimer);
        this.overlay.classList.remove('is-snapping');
        this.layer?.remove();
        this.layer = null;
        this.drawn = null;
    }
}

function createLines() {
    const svg = document.createElementNS(SVG_NS, 'svg');
    // The page's pixels, stretched to the size it is shown at: right at every zoom.
    svg.setAttribute('preserveAspectRatio', 'none');
    STROKES.forEach((name) => {
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('class', `snap-wave__${name}`);
        svg.appendChild(path);
    });
    return svg;
}
