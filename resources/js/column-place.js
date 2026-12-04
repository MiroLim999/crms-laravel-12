/**
 * A column placed by hand (Align and the Template Builder): its four corners
 * are clicked on the page as for Manual outline, and more dots double-clicked
 * onto its left and right lines where the printed rule bends. The dots become
 * the same sideways edge moves the row lines' squares make (ledger-grid.js
 * fitBends), so the scan cuts the new column's cells along them.
 *
 * placeColumn(), columnLines() and edgeAt() are pure and unit-tested;
 * ColumnDots is the dots drawn over the page.
 */

import { CornerPicker, cornersInOrder } from './corner-picker.js';
import { MIN_COLUMN_WIDTH, fitBends, gridTilt, isColumn, refitBends, rowLineY, typicalGap } from './ledger-grid.js';

/** A new column's line this close to another column's edge is that edge (page fraction). */
export const JOIN_REACH = 0.012;
/** The most dots double-clicked onto the two lines. */
export const MAX_EXTRA_DOTS = 40;
/** An edge this close to a straight one is straight: the scan then finds the printed rule itself. */
const STRAIGHT = 0.002;

const round = (value) => Math.round(value * 100000) / 100000;
const clamp01 = (value) => Math.min(1, Math.max(0, value));

/** x of the line through `dots` ([[x, y], ...], any order) at height y, held level past its ends. */
export function edgeAt(dots, y) {
    const sorted = [...dots].sort((a, b) => a[1] - b[1]);
    if (y <= sorted[0][1]) return sorted[0][0];
    for (let k = 1; k < sorted.length; k += 1) {
        const [x0, y0] = sorted[k - 1];
        const [x1, y1] = sorted[k];
        if (y <= y1) return y1 > y0 ? x0 + (x1 - x0) * (y - y0) / (y1 - y0) : x1;
    }
    return sorted[sorted.length - 1][0];
}

const columnsInOrder = (boxes) => boxes.filter(isColumn).sort((a, b) => a.x - b.x);

/**
 * The new column's two lines from its dots, each top to bottom: its corners,
 * and every extra dot on whichever of the two it is nearer.
 *
 * @param {number[][]} points  The four corners, in any order.
 * @param {number[][]} extras  Dots double-clicked where a line bends.
 * @param {number} aspect      The page's width over its height.
 * @returns {[number[][], number[][]]|null} [left, right]; null without four corners
 */
export function columnLines(points, extras = [], aspect = 1) {
    if (points.length !== 4) return null;
    const [topLeft, topRight, bottomRight, bottomLeft] = cornersInOrder(points);
    const lines = [[topLeft, bottomLeft], [topRight, bottomRight]];
    const away = ([x, y], line) => Math.abs(x - edgeAt(line, y)) * aspect;
    const added = [[], []];
    extras.forEach((point) => added[away(point, lines[0]) <= away(point, lines[1]) ? 0 : 1].push(point));
    return lines.map((line, side) => [...line, ...added[side]].sort((a, b) => a[1] - b[1]));
}

/**
 * A new column between two lines drawn as dots, among the markers. It covers
 * the rows between its top and bottom dots only. Columns it covers are
 * narrowed to meet it, and every row line keeps its curve.
 *
 * @param {object} input  boxes (every marker), column (its own name, kind and
 *        columnIndex), left and right (each line's dots), rows, tilts, spans,
 *        bends (per line, per column left to right) and aspect.
 * @returns {{error: string}|{boxes: object[], bends: Array, spans: Array, index: number, narrowed: string[],
 *          rows: {from: number, to: number, total: number}}}  rows: those the column is read in, from 1
 */
export function placeColumn({ boxes, column, left, right, rows, tilts = [], spans = [], bends = null, aspect = 1 }) {
    const columns = columnsInOrder(boxes);
    if (columns.length === 0 || rows.length < 2) return { error: 'Add the table’s rows and a first column before placing another.' };
    const tilt = gridTilt(columns);
    const slope = Math.tan(tilt * Math.PI / 180);
    const first = rows[0];
    const last = rows[rows.length - 1];

    // Each line's x half way down the table, where a column's box is measured.
    const average = (dots) => dots.reduce((sum, [x]) => sum + x, 0) / dots.length;
    const ordered = average(left) <= average(right) ? [left, right] : [right, left];
    const centre = (average(left) + average(right)) / 2;
    const middle = rowLineY((first + last) / 2, centre, tilt, aspect);
    const [l, r] = ordered.map((dots) => round(clamp01(edgeAt(dots, middle))));
    if (r - l < MIN_COLUMN_WIDTH) return { error: 'Those two lines are too close together to hold a column.' };

    // Make room: a column under the new one keeps its wider side and meets it there.
    const changed = new Map();
    const joined = [];
    const narrowed = [];
    for (const old of columns) {
        const start = old.x;
        const end = old.x + old.w;
        if (end <= l - JOIN_REACH || start >= r + JOIN_REACH) continue;
        const leftRoom = l - start;
        const rightRoom = end - r;
        if (Math.max(leftRoom, rightRoom) < MIN_COLUMN_WIDTH) {
            if (Math.min(end, r) - Math.max(start, l) <= JOIN_REACH) continue;
            return { error: `There is already a column there: “${old.name}”. Delete or narrow it first.` };
        }
        // side: which edge of the old column now is the new column's.
        const side = leftRoom >= rightRoom ? 1 : 0;
        const box = side ? { ...old, w: round(leftRoom) } : { ...old, x: r, w: round(rightRoom) };
        changed.set(old, box);
        joined.push({ box, side });
        if (box.w < old.w - JOIN_REACH) narrowed.push(old.name);
    }

    const angle = Math.round(tilt * 10) / 10;
    // Its top and height follow below, from the rows the dots reach.
    const added = { ...column, kind: 'column', x: l, y: 0, w: round(r - l), h: 0, ...(angle ? { angle } : {}) };
    const next = [...boxes.map((box) => changed.get(box) ?? box), added];

    const nextColumns = columnsInOrder(next);
    const extent = (list) => list.map((box) => ({ l: box.x, r: box.x + box.w }));
    const carried = refitBends(
        Array.from({ length: rows.length }, (_, index) => bends?.[index] ?? null), extent(columns), extent(nextColumns),
    );
    const table = carried.map((bend) => nextColumns.map((_, c) => {
        const entry = bend?.[c] ?? [0, 0];
        return [entry[0], entry[1], [...(entry[2] ?? [])], [...(entry[3] ?? [0, 0])]];
    }));

    const own = nextColumns.indexOf(added);

    // The rows between the top dots and the bottom ones: a row counts when its
    // middle is inside them, give or take a quarter row (as the scan counts it).
    const heights = rows.map((row, index) => rowLineY(
        row + (table[index][own][0] + table[index][own][1]) / 2, centre, tilt + (Number(tilts?.[index]) || 0), aspect,
    ));
    const [outlineTop, outlineBottom] = [0, -1].map((end) => (left.at(end)[1] + right.at(end)[1]) / 2);
    const reach = 0.25 * typicalGap(heights);
    const reached = heights.slice(1).map((below, index) => (heights[index] + below) / 2)
        .flatMap((mid, index) => (mid >= outlineTop - reach && mid <= outlineBottom + reach ? [index] : []));
    if (reached.length === 0) {
        return { error: 'Those corners hold no row of the table. Click them above and below the rows to read.' };
    }
    const [fromLine, toLine] = [reached[0], reached[reached.length - 1] + 1];
    added.y = round(clamp01(heights[fromLine]));
    added.h = round(clamp01(heights[toLine]) - added.y);

    const cy = added.y + added.h / 2;
    [0, 1].forEach((side) => {
        const base = side ? r : l;
        const xs = rows.map((row, index) => {
            const lineAngle = tilt + (Number(tilts?.[index]) || 0);
            const dy = table[index][own][side];
            let x = base;
            let height = 0;
            for (let step = 0; step < 3; step += 1) {
                height = rowLineY(row + dy, x, lineAngle, aspect);
                x = edgeAt(ordered[side], height);
            }
            return { x, straight: base - slope * (height - cy) / aspect };
        });
        // Only the row lines the column reaches are shaped by its dots.
        const within = (index) => index >= fromLine && index <= toLine;
        const straight = xs.every(({ x, straight: wanted }, index) => !within(index) || Math.abs(x - wanted) <= STRAIGHT);
        // The columns that share this edge move with it, so they stay joined.
        const owners = [[own, side], ...joined
            .filter((item) => item.side !== side)
            .map((item) => [nextColumns.indexOf(item.box), item.side])];
        xs.forEach(({ x }, index) => {
            if (!within(index)) return;
            const shift = straight ? 0 : round(x - base);
            owners.forEach(([c, at]) => { table[index][c][3][at] = shift; });
        });
    });

    // Row lines that ran to the table's old edge run on to the new column's.
    const oldLeft = columns[0].x;
    const oldRight = Math.max(...columns.map((box) => box.x + box.w));
    const stretched = Array.from({ length: rows.length }, (_, index) => {
        const span = spans?.[index];
        if (!span) return null;
        return {
            l: span.l <= oldLeft + 0.01 ? Math.min(span.l, l) : span.l,
            r: span.r >= oldRight - 0.01 ? Math.max(span.r, r) : span.r,
        };
    });

    return {
        boxes: next,
        bends: fitBends(table, rows.length, nextColumns.length),
        spans: stretched,
        index: next.length - 1,
        narrowed,
        rows: { from: fromLine + 1, to: toLine, total: rows.length - 1 },
    };
}

/** What to say once a column is placed, or null: columns narrowed, and rows left out. */
export function placedNote({ narrowed, rows }, name) {
    const notes = [];
    if (rows.from > 1 || rows.to < rows.total) {
        notes.push(`“${name}” is read in ${rows.from === rows.to ? `row ${rows.from}` : `rows ${rows.from} to ${rows.to}`} only.`);
    }
    if (narrowed.length > 0) notes.push(`${narrowed.map((column) => `“${column}”`).join(' and ')} narrowed to make room.`);
    return notes.length > 0 ? `${notes.join(' ')} Ctrl+Z undoes it.` : null;
}

// Each corner of the new column: which one, and where on the table.
const CORNER_STEPS = [
    ['top-left', 'just under the header'],
    ['top-right', 'just under the header'],
    ['bottom-right', 'below the last row'],
    ['bottom-left', 'below the last row'],
];

/** What the bar says while the column's dots are placed. */
export function columnStepText(dots, name) {
    if (dots.complete) {
        return 'Drag a dot to move it. Double-click a side line to add a dot where it bends. Then Add column.';
    }
    const done = dots.points.length;
    // A corner taken away (Delete) is asked for again by name, whichever it was.
    const [corner, where] = CORNER_STEPS[done === 3 && Number.isInteger(dots.missing) ? dots.missing : done];
    return `${done + 1} of 4: Click the ${corner} corner of “${name}”, ${where}.`;
}

/**
 * Esc, Enter, Delete and Ctrl+Z while a column is placed. True when the key was
 * the column's (and is then stopped there); a box being typed in keeps its keys,
 * but for Esc.
 *
 * @param {KeyboardEvent} event
 * @param {ColumnDots} dots
 * @param {{add: () => void, cancel: () => void}} actions
 */
export function columnKey(event, dots, { add, cancel }) {
    const typing = event.target instanceof Element
        && event.target.closest('input:not([type="checkbox"]):not([type="radio"]), textarea, select');
    const undo = (event.ctrlKey || event.metaKey) && !event.shiftKey && !event.altKey
        && event.key.toLocaleLowerCase() === 'z';
    let act = null;
    if (event.key === 'Escape') act = cancel;
    else if (typing) return false;
    else if (undo) act = () => { if (!dots.undo()) cancel(); };
    else if (event.key === 'Enter' && !(event.target instanceof HTMLButtonElement)) act = add;
    else if (event.key === 'Delete' || event.key === 'Backspace') act = () => dots.removeSelected();
    if (!act) return false;
    event.preventDefault();
    event.stopImmediatePropagation();
    act();
    return true;
}

// ------------------------------------------------------------------ the dots

/**
 * The new column's dots on the page: Manual outline's own picker (one dot per
 * click, four corners, double-click for more, Delete, undo), with the extra
 * dots belonging to the left and right lines only.
 */
export class ColumnDots extends CornerPicker {
    /**
     * @param {object} options
     * @param {HTMLElement} options.overlay  The markers' overlay, the size of the page.
     * @param {() => number} [options.aspect]  The page's width over its height.
     * @param {() => void} [options.onChange]
     * @param {(message: string) => void} [options.onNotice]
     */
    constructor({ overlay, aspect = () => 1, onChange = () => {}, onNotice = () => {} }) {
        super({
            overlay,
            aspect,
            maxExtras: MAX_EXTRA_DOTS,
            onChange,
            onLimit: (most) => onNotice(`The column takes at most ${most} extra dots. Drag the ones there instead.`),
        });
        this.element.classList.add('column-picker');
    }

    /** [left, right], each its dots top to bottom; null until the four corners are down. */
    get lines() {
        return columnLines(this.points, this.extras, this.aspect());
    }

    outline() {
        const lines = this.lines;
        // Down the right line and back up the left.
        return lines ? [...lines[1], ...[...lines[0]].reverse()] : this.points;
    }

    pointerDown(event) {
        // Enter then adds the column: the name box typed in lets go too.
        if (event.button === 0 && document.activeElement instanceof HTMLElement) document.activeElement.blur();
        super.pointerDown(event);
    }

    /** The last dot change taken back. False when there is none. */
    undo() {
        const step = this.steps.pop();
        if (!step) return false;
        this.restore(step);
        return true;
    }
}
