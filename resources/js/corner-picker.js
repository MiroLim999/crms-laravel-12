/**
 * "4 corners": a table's four corners clicked on a page, then fine-tuned.
 *
 * Used by the Template Builder; it behaves as the scan workspace's Align step
 * ("4 corners" → Set scan area) does: a click puts the next corner (until
 * there are four), a dot is dragged to move it, and with all four down a
 * double-click on the page adds a dot to the outline where the page curls (a
 * double-click on an added dot takes it away). The dot last put or pressed is
 * the selected one: removeSelected() (Delete) takes it away. A corner taken
 * away is asked for again by name (`missing`).
 *
 * Points are page fractions (0..1) of the overlay the picker covers.
 */

const SVG_NS = 'http://www.w3.org/2000/svg';

// Two presses within this long, and this close (px): a double-click. (Counted
// from the presses: a drag's pointer capture keeps the browser's dblclick away.)
const DOUBLE_PRESS_MS = 400;
const DOUBLE_PRESS_PX = 6;
// A dot only moves once the pointer has gone this far (px) with the button
// held: a click, and the hand's tremble during it, leave it where it was put.
const DOT_DRAG_PX = 4;

/** Four corners in table order (top-left, top-right, bottom-right, bottom-left), whatever order they were clicked in. */
export function cornersInOrder(points) {
    if (points.length !== 4) return points;
    const byHeight = [...points].sort((a, b) => a[1] - b[1]);
    const top = byHeight.slice(0, 2).sort((a, b) => a[0] - b[0]);
    const bottom = byHeight.slice(2).sort((a, b) => b[0] - a[0]);
    return [...top, ...bottom];
}

/**
 * The outline's four sides as polylines, each from its corner to the next
 * (top: top-left to top-right, then right, bottom right to left, left bottom
 * to top), through the extra dots nearest it. `ordered`: the corners in table
 * order. `aspect`: the page's width over its height, so distances are as seen.
 */
export function outlineSides(ordered, extras, aspect = 1) {
    const sides = [[], [], [], []];
    extras.forEach((point) => {
        let best = null;
        ordered.forEach((a, side) => {
            const b = ordered[(side + 1) % 4];
            const dx = (b[0] - a[0]) * aspect;
            const dy = b[1] - a[1];
            const px = (point[0] - a[0]) * aspect;
            const py = point[1] - a[1];
            const length = dx * dx + dy * dy;
            const t = length > 0 ? Math.min(1, Math.max(0, (px * dx + py * dy) / length)) : 0;
            const distance = Math.hypot(px - t * dx, py - t * dy);
            if (best === null || distance < best.distance) best = { side, t, distance };
        });
        sides[best.side].push({ point, t: best.t });
    });
    return ordered.map((corner, side) => [corner,
        ...sides[side].sort((a, b) => a.t - b.t).map(({ point }) => point), ordered[(side + 1) % 4]]);
}

/** The outline through the corners and the extra dots, in order round the table. */
export function cornerOutline(points, extras, aspect = 1) {
    const ordered = cornersInOrder(points);
    if (ordered.length !== 4 || extras.length === 0) return ordered;
    return outlineSides(ordered, extras, aspect).flatMap((side) => side.slice(0, -1));
}

/** The point `share` (0..1) of the way along a polyline, by its length as seen. */
export function alongPolyline(polyline, share, aspect = 1) {
    const lengths = polyline.slice(1).map((point, k) => Math.hypot(
        (point[0] - polyline[k][0]) * aspect, point[1] - polyline[k][1]));
    let left = share * lengths.reduce((sum, length) => sum + length, 0);
    for (let k = 0; k < lengths.length; k += 1) {
        if (left <= lengths[k] || k === lengths.length - 1) {
            const t = lengths[k] > 0 ? Math.min(1, left / lengths[k]) : 0;
            const [a, b] = [polyline[k], polyline[k + 1]];
            return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t];
        }
        left -= lengths[k];
    }
    return polyline[0];
}

/**
 * A grid inside the outline (corners and dots): `rows` row lines across and a
 * line down each of `edges` (shares 0..1 of the width), each following the
 * outline's sides, blended from one side to the opposite one, as the server
 * starts the grid. Lines are lists of {x, y} page fractions (snap-wave.js).
 */
export function outlineGrid(points, extras, rows, edges, aspect = 1) {
    const ordered = cornersInOrder(points);
    if (ordered.length !== 4 || !(rows >= 1)) return null;
    const [top, right, bottomBack, leftBack] = outlineSides(ordered, extras, aspect);
    const bottom = [...bottomBack].reverse();
    const left = [...leftBack].reverse();
    const [topLeft, topRight, bottomRight, bottomLeft] = ordered;
    const at = (u, v) => {
        const [tx, ty] = alongPolyline(top, u, aspect);
        const [bx, by] = alongPolyline(bottom, u, aspect);
        const [lx, ly] = alongPolyline(left, v, aspect);
        const [rx, ry] = alongPolyline(right, v, aspect);
        const corner = (k) => (1 - u) * (1 - v) * topLeft[k] + u * (1 - v) * topRight[k]
            + u * v * bottomRight[k] + (1 - u) * v * bottomLeft[k];
        return {
            x: (1 - v) * tx + v * bx + (1 - u) * lx + u * rx - corner(0),
            y: (1 - v) * ty + v * by + (1 - u) * ly + u * ry - corner(1),
        };
    };
    const samples = Array.from({ length: 25 }, (_, k) => k / 24);
    return [
        ...Array.from({ length: rows + 1 }, (_, k) => samples.map((u) => at(u, k / rows))),
        ...edges.map((u) => samples.map((v) => at(u, v))),
    ];
}

/**
 * How many printed rules lie strictly between `low` and `high` (page
 * fractions, more than `reach` inside), two found within `reach` of each
 * other counting once (one thick rule).
 */
export function rulesBetween(lines, low, high, reach) {
    if (!Array.isArray(lines) || !(high > low)) return 0;
    const inside = lines.map(Number).filter((value) => value > low + reach && value < high - reach)
        .sort((a, b) => a - b);
    return inside.filter((value, index) => index === 0 || value - inside[index - 1] > reach).length;
}

/** The rows the printed horizontal rules between the top and bottom corners suggest, or null. */
export function suggestedRows(horizontal, points, most = 200) {
    if (points.length !== 4) return null;
    const [topLeft, topRight, bottomRight, bottomLeft] = cornersInOrder(points);
    const top = (topLeft[1] + topRight[1]) / 2;
    const bottom = (bottomRight[1] + bottomLeft[1]) / 2;
    const rules = rulesBetween(horizontal, top, bottom, Math.max(0.004, (bottom - top) * 0.01));
    return rules >= 1 && rules < most ? rules + 1 : null;
}

/** The columns the printed vertical rules between the left and right corners suggest, or null. */
export function suggestedColumns(vertical, points, most = 60) {
    if (points.length !== 4) return null;
    const [topLeft, topRight, bottomRight, bottomLeft] = cornersInOrder(points);
    const left = (topLeft[0] + bottomLeft[0]) / 2;
    const right = (topRight[0] + bottomRight[0]) / 2;
    const columns = rulesBetween(vertical, left, right, Math.max(0.005, (right - left) * 0.02)) + 1;
    return columns >= 2 && columns <= most ? columns : null;
}

export class CornerPicker {
    /**
     * @param {object} options
     * @param {HTMLElement} options.overlay  The element the size of the page; the picker covers it.
     * @param {() => number} [options.aspect]  The page's width over its height.
     * @param {number} [options.maxExtras]  At most this many extra dots on the outline.
     * @param {() => void} [options.onChange]  After every change, once the dots are drawn.
     * @param {(most: number) => void} [options.onLimit]  An extra dot refused: there are `most` already.
     */
    constructor({ overlay, aspect = () => 1, maxExtras = 40, onChange = () => {}, onLimit = () => {} }) {
        this.overlay = overlay;
        this.aspect = aspect;
        this.maxExtras = maxExtras;
        this.onChange = onChange;
        this.onLimit = onLimit;
        // points: the four corners; extras: dots double-clicked onto the outline;
        // selected: the dot Delete removes; missing: which corner was removed (0-3).
        this.points = [];
        this.extras = [];
        this.selected = null;
        this.missing = null;
        this.drag = null;
        this.lastPress = null;
        this.busy = false;
        // What Ctrl+Z takes back, newest last: the dots as they were before a
        // change, and (added by the page) each grid fitted from them.
        this.steps = [];

        this.element = document.createElement('div');
        this.element.className = 'corner-picker corner-picker--movable';
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('class', 'corner-picker__area');
        svg.setAttribute('viewBox', '0 0 100 100');
        svg.setAttribute('preserveAspectRatio', 'none');
        svg.setAttribute('aria-hidden', 'true');
        this.polygon = document.createElementNS(SVG_NS, 'polygon');
        this.polygon.setAttribute('vector-effect', 'non-scaling-stroke');
        svg.appendChild(this.polygon);
        this.element.appendChild(svg);

        this.handleDown = (event) => this.pointerDown(event);
        this.handleMove = (event) => this.pointerMove(event);
        this.handleUp = () => this.pointerUp();
        this.element.addEventListener('pointerdown', this.handleDown);
        this.element.addEventListener('pointermove', this.handleMove);
        this.element.addEventListener('pointerup', this.handleUp);
        this.element.addEventListener('pointercancel', this.handleUp);
        overlay.appendChild(this.element);
        this.draw();
    }

    /** All four corners are down. */
    get complete() {
        return this.points.length === 4;
    }

    /** The corners in table order (top-left, top-right, bottom-right, bottom-left). */
    ordered() {
        return cornersInOrder(this.points);
    }

    /** The dots and the lit-up area between them, as the corners now stand. */
    draw() {
        this.element.querySelectorAll('.corner-picker__dot').forEach((dot) => dot.remove());
        const addDot = ([x, y], kind, index) => {
            const dot = document.createElement('span');
            dot.className = kind === 'extra' ? 'corner-picker__dot corner-picker__dot--extra' : 'corner-picker__dot';
            if (this.selected?.kind === kind && this.selected.index === index) dot.classList.add('is-selected');
            dot.dataset.kind = kind;
            dot.dataset.index = String(index);
            dot.style.left = `${x * 100}%`;
            dot.style.top = `${y * 100}%`;
            dot.title = kind === 'extra'
                ? 'Drag onto the table’s edge where the page curves · double-click or Delete to remove'
                : 'Drag to move this corner · Delete to remove it';
            if (kind === 'corner') {
                dot.append(Object.assign(document.createElement('span'), { textContent: String(index + 1) }));
            }
            this.element.appendChild(dot);
        };
        this.points.forEach((point, index) => addDot(point, 'corner', index));
        this.extras.forEach((point, index) => addDot(point, 'extra', index));
        this.polygon.setAttribute('points', this.outline().map(([x, y]) => `${x * 100},${y * 100}`).join(' '));
        this.element.classList.toggle('is-closed', this.complete);
        this.onChange();
    }

    /** The lit-up area, in order round it. */
    outline() {
        return cornerOutline(this.points, this.complete ? this.extras : [], this.aspect());
    }

    /** Where the pointer is on the page, as page fractions (kept on the page). */
    at(event) {
        const box = this.overlay.getBoundingClientRect();
        return [
            Math.min(1, Math.max(0, (event.clientX - box.left) / Math.max(1, box.width))),
            Math.min(1, Math.max(0, (event.clientY - box.top) / Math.max(1, box.height))),
        ];
    }

    /** Keep the dots as they are now, before they are changed. */
    remember() {
        this.steps.push({
            points: this.points.map((point) => [...point]),
            extras: this.extras.map((point) => [...point]),
            missing: this.missing,
        });
        if (this.steps.length > 100) this.steps.shift();
    }

    /** The dots as a remembered step had them. */
    restore({ points, extras, missing }) {
        this.points = points.map((point) => [...point]);
        this.extras = extras.map((point) => [...point]);
        this.missing = missing;
        this.selected = null;
        this.drag = null;
        this.lastPress = null;
        this.draw();
    }

    list(kind) {
        return kind === 'extra' ? this.extras : this.points;
    }

    pointerDown(event) {
        if (event.button !== 0 || this.busy) return;
        // Ctrl/⌘ + drag still moves the page.
        if (event.ctrlKey || event.metaKey) return;
        // Every other press is the outline's alone: nothing under it selects or moves.
        event.preventDefault();
        event.stopPropagation();
        // Enter then fits the grid, not the button clicked last.
        if (document.activeElement instanceof HTMLButtonElement) document.activeElement.blur();
        const last = this.lastPress;
        const double = last !== null && event.timeStamp - last.time < DOUBLE_PRESS_MS
            && Math.hypot(event.clientX - last.x, event.clientY - last.y) < DOUBLE_PRESS_PX;
        this.lastPress = double ? null : { time: event.timeStamp, x: event.clientX, y: event.clientY };
        const dot = event.target instanceof Element ? event.target.closest('.corner-picker__dot') : null;

        // A corner double-clicked is only dragged: it is removed with Delete.
        if (double && this.complete && dot?.dataset.kind !== 'corner') {
            if (dot) {
                this.remember();
                this.extras.splice(Number(dot.dataset.index), 1);
                this.selected = null;
            } else {
                if (this.extras.length >= this.maxExtras) {
                    this.onLimit(this.maxExtras);
                    return;
                }
                this.remember();
                this.extras.push(this.at(event));
                this.selected = { kind: 'extra', index: this.extras.length - 1 };
            }
            this.draw();
            return;
        }

        let target;
        if (dot) target = { kind: dot.dataset.kind, index: Number(dot.dataset.index) };
        else if (!this.complete) {
            this.remember();
            this.points.push(this.at(event));
            this.missing = null;
            target = { kind: 'corner', index: this.points.length - 1 };
        } else {
            // A press beside the outline lets go of the selected dot.
            this.selected = null;
            this.draw();
            return;
        }
        // Dragged by where it was grabbed, so the dot does not jump to the pointer.
        const pointer = this.at(event);
        const [x, y] = this.list(target.kind)[target.index];
        this.selected = target;
        this.drag = {
            ...target,
            startX: event.clientX,
            startY: event.clientY,
            offset: [x - pointer[0], y - pointer[1]],
            moving: false,
        };
        this.element.setPointerCapture?.(event.pointerId);
        this.draw();
    }

    pointerMove(event) {
        const drag = this.drag;
        if (drag === null) return;
        if (!drag.moving) {
            if (Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY) < DOT_DRAG_PX) return;
            drag.moving = true;
            this.remember();
            this.element.classList.add('is-dragging');
        }
        const [x, y] = this.at(event);
        this.list(drag.kind)[drag.index] = [
            Math.min(1, Math.max(0, x + drag.offset[0])),
            Math.min(1, Math.max(0, y + drag.offset[1])),
        ];
        this.draw();
    }

    pointerUp() {
        this.drag = null;
        this.element.classList.remove('is-dragging');
    }

    /**
     * Delete or Backspace: the selected dot, else the one put last (an extra dot
     * first, then a corner). A corner taken away is clicked again where it belongs.
     */
    removeSelected() {
        if (this.busy) return;
        const target = this.selected
            ?? (this.extras.length > 0 ? { kind: 'extra', index: this.extras.length - 1 }
                : this.points.length > 0 ? { kind: 'corner', index: this.points.length - 1 } : null);
        if (target === null) return;
        this.remember();
        if (target.kind === 'corner') {
            // Which corner it was, so the step asks for that one again.
            this.missing = this.complete ? this.ordered().indexOf(this.points[target.index]) : null;
            this.points.splice(target.index, 1);
        } else {
            this.extras.splice(target.index, 1);
        }
        this.selected = null;
        this.drag = null;
        this.draw();
    }

    /** Start over: every dot taken away. */
    clear() {
        if (this.busy) return;
        if (this.points.length > 0) this.remember();
        this.points = [];
        this.extras = [];
        this.lastPress = null;
        this.selected = null;
        this.missing = null;
        this.drag = null;
        this.draw();
    }

    /** While the grid is fitted: the dots stay put and fade (.is-fitting). */
    setBusy(busy) {
        this.busy = busy;
        this.element.classList.toggle('is-fitting', busy);
        this.draw();
    }

    destroy() {
        this.element.remove();
    }
}
