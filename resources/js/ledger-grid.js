/**
 * Ledger grid helpers for the Template Builder and the Align step.
 *
 * A ruled register is described by its column markers and the y of every
 * printed row line (page fractions, top to bottom). The Align step starts
 * from the template's row lines and carries them along when the user moves or
 * stretches the columns' band - the median top and bottom of the columns. So a
 * template is only right when its row lines sit where they belong inside
 * that band. These helpers keep the two together while the Template Builder,
 * or Align on one page, edits them.
 *
 * Pure functions, so they are unit-tested without a browser.
 */

/** Smallest gap between two row lines, as a fraction of the page height. */
export const MIN_ROW_GAP = 0.004;

/** Row lines closer than this are one line (fraction of the page height). */
const SAME_LINE = 0.0005;

/** A column's top or bottom this close to a row line sits on it. */
const ATTACHED = 0.0002;

export const isColumn = (box) => box?.kind === 'column';

const clamp01 = (value) => Math.min(1, Math.max(0, value));

export function median(values) {
    if (values.length === 0) return null;
    const sorted = [...values].sort((a, b) => a - b);
    const middle = Math.floor(sorted.length / 2);
    return sorted.length % 2 === 0 ? (sorted[middle - 1] + sorted[middle]) / 2 : sorted[middle];
}

/** The typical row height: the median gap between neighbouring lines. */
export function typicalGap(ys) {
    return median(ys.slice(1).map((y, index) => y - ys[index])) ?? 0;
}

/**
 * The ledger's band as the Align step reads it: the median top and bottom of
 * the column markers. Null without columns.
 */
export function columnBand(columns) {
    if (columns.length === 0) return null;
    return {
        top: median(columns.map((column) => column.y)),
        bottom: median(columns.map((column) => column.y + column.h)),
    };
}

export function sameBand(a, b) {
    return a !== null && b !== null
        && Math.abs(a.top - b.top) < 1e-6 && Math.abs(a.bottom - b.bottom) < 1e-6;
}

/** Top to bottom, on the page, without two lines on top of each other. */
function tidy(ys) {
    const sorted = ys.map(clamp01).sort((a, b) => a - b);
    return sorted.filter((y, index) => index === 0 || y - sorted[index - 1] > SAME_LINE);
}

/**
 * Row lines carried from one band to another, exactly as the Align step
 * carries the template's lines to the aligned columns: moving the whole table
 * moves its lines, stretching it stretches them.
 */
export function remapRuledYs(ys, from, to) {
    const span = from.bottom - from.top;
    const scale = span > 0 ? (to.bottom - to.top) / span : 1;
    return tidy(ys.map((y) => to.top + (y - from.top) * scale));
}

/**
 * Where a dragged row line may go: between its neighbours with at least
 * `minGap` on either side, and on the page.
 */
export function clampRuledY(ys, index, y, minGap = MIN_ROW_GAP) {
    const low = index > 0 ? ys[index - 1] + minGap : 0;
    const high = index < ys.length - 1 ? ys[index + 1] - minGap : 1;
    return low > high ? ys[index] : Math.min(high, Math.max(low, y));
}

/**
 * The ledger's tilt in degrees clockwise: its columns' typical (median) turn.
 * The server straightens a page by the same (grid_tilt in line_markers.py).
 */
export function gridTilt(columns) {
    return median(columns.map((column) => Number(column.angle) || 0)) ?? 0;
}

/**
 * A row line's height at page fraction x. A row line is held as its height
 * across the middle of the page (x = 0.5), where Snap measures the printed
 * rules, and runs at the ledger's tilt. `aspect` is the page's width over its
 * height in pixels: a tilt is an angle in pixels, not in page fractions.
 */
export function rowLineY(y, x, tilt = 0, aspect = 1) {
    return y + Math.tan((Number(tilt) || 0) * Math.PI / 180) * (x - 0.5) * aspect;
}

/**
 * The ledger's columns turned together by `degrees` clockwise, as one table:
 * each turns about its own centre, and the centres go round the middle of the
 * page's width at the height of the table's middle. The row lines, held at the
 * middle of the page's width, stay on the columns without changing. Fields
 * are left alone. Returns the same array when nothing turns.
 */
export function tiltColumns(boxes, degrees, aspect = 1) {
    const turn = Number(degrees) || 0;
    const columns = boxes.filter(isColumn);
    if (turn === 0 || columns.length === 0) return boxes;

    const band = columnBand(columns);
    const middle = (band.top + band.bottom) / 2;
    const radians = turn * Math.PI / 180;
    const cos = Math.cos(radians);
    const sin = Math.sin(radians);

    return boxes.map((box) => {
        if (!isColumn(box)) return box;
        // Measured on a page `aspect` wide and 1 high, where a turn is a turn.
        const dx = (box.x + box.w / 2 - 0.5) * aspect;
        const dy = box.y + box.h / 2 - middle;
        const cx = 0.5 + (dx * cos - dy * sin) / aspect;
        const cy = middle + dx * sin + dy * cos;
        return {
            ...box,
            x: Math.min(1 - box.w, Math.max(0, cx - box.w / 2)),
            y: Math.min(1 - box.h, Math.max(0, cy - box.h / 2)),
            angle: (Number(box.angle) || 0) + turn,
        };
    });
}

// ------------------------------------------------------- one row line's tilt
// Each row line may be turned a little more or less than the table (paper is
// curved, and no two printed rules run quite alike): `tilts[i]` is how many
// degrees line i is turned beyond the table's own tilt (gridTilt). The line
// still passes through its held height at the middle of the page.

const toTenths = (value) => Math.round(value * 10) / 10;

/**
 * The most a row line may be turned to (degrees clockwise, in tenths) before
 * it touches its neighbours or leaves the page, anywhere across the table
 * (from `left` to `right`, page fractions). `angles` are every line's total
 * angle (the table's tilt and its own). Returns `wanted` when it fits, else
 * the nearest angle that does, or the line's current one when none does.
 */
export function clampRowAngle(ys, angles, index, wanted, { left = 0, right = 1, aspect = 1, minGap = MIN_ROW_GAP } = {}) {
    const current = Number(angles[index]) || 0;
    // Rise per page width, in page heights: what a line's angle means in page fractions.
    const slope = (degrees) => Math.tan((Number(degrees) || 0) * Math.PI / 180) * aspect;

    let low = -Infinity;
    let high = Infinity;
    [left, right].forEach((x) => {
        const dx = x - 0.5;
        if (dx === 0) return;
        const above = index > 0 ? ys[index - 1] + slope(angles[index - 1]) * dx + minGap : 0;
        const below = index < ys.length - 1 ? ys[index + 1] + slope(angles[index + 1]) * dx - minGap : 1;
        const bounds = [(above - ys[index]) / dx, (below - ys[index]) / dx].sort((a, b) => a - b);
        low = Math.max(low, bounds[0]);
        high = Math.min(high, bounds[1]);
    });
    if (low > high) return current;

    // Back to degrees; round inwards so a tenth never crosses the limit.
    const degrees = (rise) => (Math.atan(rise / aspect) * 180) / Math.PI;
    const lowest = Number.isFinite(low) ? Math.ceil(degrees(low) * 10 - 1e-9) / 10 : -Infinity;
    const highest = Number.isFinite(high) ? Math.floor(degrees(high) * 10 + 1e-9) / 10 : Infinity;
    if (lowest > highest) return current;

    return toTenths(Math.min(highest, Math.max(lowest, wanted)));
}

/** The tilts of a row list with a line added at `at`: the mean of its two neighbours. */
export function insertTilt(tilts, at) {
    const above = Number(tilts[at - 1]) || 0;
    const below = tilts[at] === undefined ? above : Number(tilts[at]) || 0;
    return [...tilts.slice(0, at), toTenths((above + below) / 2), ...tilts.slice(at)];
}

/** `count` tilts spread along the old ones, for lines respaced evenly between the first and last. */
export function respaceTilts(tilts, count) {
    if (count <= 0) return [];
    if (tilts.length === 0) return Array.from({ length: count }, () => 0);
    return Array.from({ length: count }, (_, index) => {
        const at = count === 1 ? 0 : (index * (tilts.length - 1)) / (count - 1);
        const from = Math.floor(at);
        const to = Math.min(tilts.length - 1, from + 1);
        const own = Number(tilts[from]) || 0;
        const next = Number(tilts[to]) || 0;
        return toTenths(own + (next - own) * (at - from));
    });
}

/** `tilts` made `count` long: cut short, or padded with the last line's tilt. */
export function fitTilts(tilts, count) {
    const list = Array.isArray(tilts) ? tilts : [];
    return Array.from({ length: count }, (_, index) => Number(list[Math.min(index, list.length - 1)]) || 0);
}

/** Every row line moved by dy, stopped at the top and bottom of the page. */
export function shiftRuledYs(ys, dy) {
    if (ys.length === 0) return [];
    const bounded = Math.min(1 - ys[ys.length - 1], Math.max(-ys[0], dy));
    return ys.map((y) => y + bounded);
}

/**
 * A new row line under line `after` (half way to the next line), or one
 * typical row below the last line. `after` null: at the bottom.
 *
 * A scan often ends on the table's last row, its bottom rule cut off or on the
 * page's edge (Snap then finds one row fewer). A full row no longer fits under
 * the last line there, so the new line goes on the page's bottom edge, as long
 * as half a row fits.
 *
 * @returns {{ys: number[], index: number}|null} null when there is no room
 */
export function insertRuledY(ys, after = null, minGap = MIN_ROW_GAP) {
    // A ledger needs two lines before it has a row.
    if (ys.length === 0) return { ys: [0.2, 0.25], index: 1 };

    const index = after === null || after >= ys.length - 1 ? ys.length - 1 : Math.max(0, after);
    const below = ys[index + 1];
    const row = ys.length > 1 ? typicalGap(ys) : 0.05;
    const y = below === undefined ? Math.min(1, ys[index] + row) : (ys[index] + below) / 2;
    const room = below === undefined ? 1 - ys[index] : below - ys[index];
    if (room < 2 * minGap || (below === undefined && room < row / 2)) return null;

    const next = [...ys.slice(0, index + 1), y, ...ys.slice(index + 1)];
    return { ys: next, index: index + 1 };
}

/**
 * `rows` equal rows between the first and the last line: for a register whose
 * rules are printed evenly, or to set how many rows it has.
 *
 * @returns {number[]|null} null when the rows would be thinner than minGap
 */
export function distributeRuledYs(ys, rows, minGap = MIN_ROW_GAP) {
    const count = Math.round(Number(rows));
    if (ys.length < 2 || !Number.isFinite(count) || count < 1) return null;

    const top = ys[0];
    const bottom = ys[ys.length - 1];
    const step = (bottom - top) / count;
    if (step < minGap) return null;

    return Array.from({ length: count + 1 }, (_, index) => (
        index === count ? bottom : top + index * step
    ));
}

/** The printed line nearest to y within reach (same units), or null. */
export function nearestLine(y, lines, reach) {
    let best = null;
    (lines ?? []).forEach((line) => {
        if (Math.abs(line - y) <= reach && (best === null || Math.abs(line - y) < Math.abs(best - y))) {
            best = line;
        }
    });
    return best;
}

/**
 * Columns that sat on the first or last row line keep sitting on it when the
 * lines change: the table's top is its first line, its bottom its last.
 * `attached` is how close a column's edge must be to count as on the line;
 * the Align step allows half a row, as columns there are aligned by hand.
 * Returns the same array when no column moves.
 */
export function followFirstAndLastLine(boxes, before, after, attached = ATTACHED) {
    if (before.length < 2 || after.length < 2) return boxes;

    const [oldTop, oldBottom] = [before[0], before[before.length - 1]];
    const [newTop, newBottom] = [after[0], after[after.length - 1]];
    if (Math.abs(oldTop - newTop) < 1e-9 && Math.abs(oldBottom - newBottom) < 1e-9) return boxes;

    let moved = false;
    const next = boxes.map((box) => {
        if (!isColumn(box)) return box;
        const onTop = Math.abs(box.y - oldTop) < attached;
        const onBottom = Math.abs(box.y + box.h - oldBottom) < attached;
        if (!onTop && !onBottom) return box;

        const top = onTop ? newTop : box.y;
        const bottom = onBottom ? newBottom : box.y + box.h;
        if (bottom - top <= 0.01) return box;
        moved = true;
        return { ...box, y: top, h: bottom - top };
    });

    return moved ? next : boxes;
}

/**
 * Each column's top and bottom on the first and last row lines where they
 * cross it, so the table's frame follows a tilted (or bent) line instead of
 * staying flat above or below it. Only a column already within a row's height
 * of a line is moved onto it; one set apart on purpose is left alone. A column
 * shorter than the table by most of a row or more is read in fewer rows on
 * purpose: its ends go onto the row lines nearest them, not the table's.
 *
 * @param {object[]} boxes   Every marker.
 * @param {number[]} ys      The row lines, top to bottom (held at x = 0.5).
 * @param {number[]} angles  Each line's tilt in degrees (the table's and its own).
 * @param {number}   aspect  The page's width over its height in pixels.
 * @param {Array}    bends   Per line, per column (left to right): [left, right] end shifts.
 * @returns {object[]} the same array when nothing moves
 */
export function columnsOnLines(boxes, ys, angles = [], aspect = 1, bends = null, { always = false } = {}) {
    if (ys.length < 2) return boxes;
    const columns = boxes.filter(isColumn);
    if (columns.length === 0) return boxes;
    // `always`: every column goes onto the lines, however far off it was (Align's tidy-up).
    const reach = always ? Infinity : (typicalGap(ys) || 0.02);
    const order = [...columns].sort((a, b) => a.x - b.x);
    const last = ys.length - 1;
    const bendAt = (line, column, side) => {
        const raw = bends?.[line]?.[column];
        if (Array.isArray(raw)) return Number(raw[side]) || 0;
        return side === 0 ? Number(raw) || 0 : 0;
    };
    // The line's height across the column: the middle of its left and right ends.
    const lineAt = (line, column, box) => {
        const angle = Number(angles[line]) || 0;
        const left = rowLineY(ys[line], box.x, angle, aspect) + bendAt(line, column, 0);
        const right = rowLineY(ys[line], box.x + box.w, angle, aspect) + bendAt(line, column, 1);
        return (left + right) / 2;
    };

    let moved = false;
    const next = boxes.map((box) => {
        if (!isColumn(box)) return box;
        const column = order.indexOf(box);
        let top = lineAt(0, column, box);
        let bottom = lineAt(last, column, box);
        if (bottom - top - box.h > 0.75 * (typicalGap(ys) || 0.02)) {
            const heights = ys.map((_, line) => lineAt(line, column, box));
            const nearest = (y) => heights.reduce((best, height) => (Math.abs(height - y) < Math.abs(best - y) ? height : best));
            [top, bottom] = [nearest(box.y), nearest(box.y + box.h)];
        }
        const newTop = Math.abs(box.y - top) <= reach ? top : box.y;
        const newBottom = Math.abs(box.y + box.h - bottom) <= reach ? bottom : box.y + box.h;
        if (newBottom - newTop <= 0.01) return box;
        if (Math.abs(newTop - box.y) < 1e-5 && Math.abs(newBottom - (box.y + box.h)) < 1e-5) return box;
        moved = true;
        const round = (value) => Math.round(value * 100000) / 100000;
        return { ...box, y: round(newTop), h: round(newBottom - newTop) };
    });
    return moved ? next : boxes;
}

/**
 * Neighbouring columns that overlap meet half way, and a sliver of a gap between
 * two (less than `snap` of the page's width) is closed the same way: a printed
 * ledger's columns share their rules, so no writing is read by two columns or
 * falls between them. A wider gap (a column left out on purpose) is kept.
 * Returns the same array when nothing moves.
 */
export function columnsSideBySide(boxes, snap = 0.006) {
    const order = boxes
        .map((box, index) => ({ box, index }))
        .filter(({ box }) => isColumn(box))
        .sort((a, b) => a.box.x - b.box.x);
    if (order.length < 2) return boxes;
    const next = boxes.map((box) => (isColumn(box) ? { ...box } : box));
    const round = (value) => Math.round(value * 100000) / 100000;
    let moved = false;
    for (let at = 1; at < order.length; at += 1) {
        const left = next[order[at - 1].index];
        const right = next[order[at].index];
        const leftEdge = left.x + left.w;
        const gap = right.x - leftEdge;
        if (Math.abs(gap) < 1e-5 || gap >= snap) continue;
        const middle = round((leftEdge + right.x) / 2);
        const rightEnd = right.x + right.w;
        // Never so far that a column would vanish.
        if (middle - left.x <= 0.002 || rightEnd - middle <= 0.002) continue;
        left.w = round(middle - left.x);
        right.x = middle;
        right.w = round(rightEnd - middle);
        moved = true;
    }
    return moved ? next : boxes;
}

/**
 * Fields drawn by hand over table rows merge into the columns. A field over
 * a row the grid missed (above the first line, or under the last) adds that
 * row: a row line goes on its edge and the columns on the first or last line
 * stretch over it. A field already inside the table only goes, as its column
 * reads that cell. Only fields over a column count; others are left alone.
 *
 * @param {object[]} boxes     Every marker.
 * @param {number[]} ys        The row lines, top to bottom.
 * @param {number[]} indexes   The fields to merge.
 * @returns {{boxes: object[], ys: number[], merged: number, added: number}|null}
 *          null when none can merge; `added` is how many rows were added
 */
export function mergeFieldsIntoTable(boxes, ys, indexes, minGap = MIN_ROW_GAP) {
    const columns = boxes.filter(isColumn);
    if (columns.length === 0 || ys.length < 2) return null;

    const row = typicalGap(ys);
    const first = ys[0];
    const last = ys[ys.length - 1];
    const wanted = new Set(indexes);
    const above = [];
    const below = [];
    const inside = [];

    boxes.forEach((box, index) => {
        if (!wanted.has(index) || isColumn(box)) return;
        const middle = box.x + box.w / 2;
        if (!columns.some((column) => middle >= column.x && middle <= column.x + column.w)) return;
        const centre = box.y + box.h / 2;
        if (centre < first && centre > first - 2 * row) above.push({ index, box, centre });
        else if (centre > last && centre < last + 2 * row) below.push({ index, box, centre });
        else if (centre >= first && centre <= last) inside.push({ index, box, centre });
    });

    if (above.length + below.length + inside.length === 0) return null;

    // One row per cluster of fields: fields whose middles are within half a row share it.
    const rowsOf = (list) => {
        const rows = [];
        [...list].sort((a, b) => a.centre - b.centre).forEach((item) => {
            const current = rows[rows.length - 1];
            if (current && item.centre - current.centre < row / 2) {
                current.top = Math.min(current.top, item.box.y);
                current.bottom = Math.max(current.bottom, item.box.y + item.box.h);
                current.centre = item.centre;
            } else {
                rows.push({ top: item.box.y, bottom: item.box.y + item.box.h, centre: item.centre });
            }
        });
        return rows;
    };

    // Lines go on the fields' edges, in order, never closer than minGap.
    const added = [
        ...rowsOf(above).map((cluster) => cluster.top),
        ...rowsOf(below).map((cluster) => cluster.bottom),
    ];
    const next = tidy([...ys, ...added]);
    if (next.some((y, index) => index > 0 && y - next[index - 1] < minGap)) return null;

    const merged = new Set([...above, ...below, ...inside].map((item) => item.index));
    const rest = boxes.filter((_, index) => !merged.has(index));
    // Columns sitting near the first or last line stretch to the new ones.
    const stretched = followFirstAndLastLine(rest, ys, next, Math.max(ATTACHED, row / 2));

    return { boxes: stretched, ys: next, merged: merged.size, added: next.length - ys.length };
}

/** A column narrower than this (fraction of the page width) holds no writing. */
export const MIN_COLUMN_WIDTH = 0.01;

/**
 * A column added in the Align step, among all the markers. The selected
 * column gives it its right half (keeping its left half). With none selected
 * it goes a typical column's width to the right of the table, or takes the
 * last column's right half when the page has no room there.
 *
 * @param {object[]} boxes  Every marker (FieldMarker#toJSON()).
 * @param {object} column   The new column's own properties: name, kind, columnIndex.
 * A table with no columns left gets its first one at `first` ({x, y, w, h}),
 * when given: its rows are then added or detected.
 *
 * @param {number|null} selected  Index of the selected column, if one is.
 * @param {object|null} first  Where the first column goes when there is none.
 * @returns {{boxes: object[], index: number}|null} the markers with the new
 *          column last, and its index; null when it would be too narrow
 */
export function addColumn(boxes, column, selected = null, first = null) {
    const columns = boxes.flatMap((box, index) => (isColumn(box) ? [index] : []));
    if (columns.length === 0) {
        if (!first) return null;
        return { boxes: [...boxes, { ...first, ...column }], index: boxes.length };
    }

    let split = Number.isInteger(selected) && isColumn(boxes[selected]) ? selected : null;
    let place = null;
    if (split === null) {
        const band = columnBand(columns.map((index) => boxes[index]));
        const width = median(columns.map((index) => boxes[index].w));
        const right = Math.max(...columns.map((index) => boxes[index].x + boxes[index].w));
        if (right + width <= 1 + 1e-9) {
            place = { x: right, y: band.top, w: width, h: band.bottom - band.top };
        } else {
            split = columns.reduce((last, index) => (
                boxes[index].x + boxes[index].w > boxes[last].x + boxes[last].w ? index : last
            ));
        }
    }

    const next = [...boxes];
    if (place === null) {
        const old = boxes[split];
        const half = old.w / 2;
        if (half < MIN_COLUMN_WIDTH) return null;
        next[split] = { ...old, w: half };
        place = { x: old.x + half, y: old.y, w: old.w - half, h: old.h, ...(old.angle ? { angle: old.angle } : {}) };
    }
    next.push({ ...place, ...column });
    return { boxes: next, index: next.length - 1 };
}

/**
 * A column added with nothing selected, many perhaps one after another (the
 * builder's "+", a preset, a column moved from the other page): a typical
 * column's width right of the table when the page has room there, else the
 * right half of the widest column, so the room is shared and no column ever
 * lies on another. Same result shape as addColumn; null when even the widest
 * column is too narrow to split, or there is no table.
 */
export function addColumnWhereRoom(boxes, column) {
    const columns = boxes.flatMap((box, index) => (isColumn(box) ? [index] : []));
    if (columns.length === 0) return null;
    const width = median(columns.map((index) => boxes[index].w));
    const right = Math.max(...columns.map((index) => boxes[index].x + boxes[index].w));
    if (right + width <= 1 + 1e-9) return addColumn(boxes, column);
    const widest = columns.reduce((best, index) => (boxes[index].w > boxes[best].w ? index : best));
    return addColumn(boxes, column, widest);
}

/**
 * The columns a page's printed table has, put onto the columns already in the
 * layout. Detect from sample finds each page's own column lines; a page 2 that
 * started as a copy of page 1 must not keep page 1's column positions.
 *
 * Existing columns keep their name and settings and take the printed position
 * (x, width) and the rows' top and height. With the same number of columns
 * they pair by order; otherwise each printed column takes the unused existing
 * column it overlaps most (at least half its width), and a printed column
 * with no such partner is new (`created`, in order). Existing columns left
 * without a printed column are dropped.
 *
 * @param {object[]} existing  The layout's columns (any order).
 * @param {{x: number, w: number}[]} printed  The page's printed columns.
 * @param {number} top  First row line.
 * @param {number} bottom  Last row line.
 * @returns {{columns: object[], created: number[]}} one box per printed
 *          column, left to right; `created` are the indexes of the new ones
 */
/**
 * Row lines found on a sample, without those below the table's frame: a
 * signature line or a margin rule under the table can pass for more rows.
 * `frameBottom` is where the page's column rules end (Detect's frame_bottom),
 * null when unknown. A line up to half a row below it stays (the frame's own
 * bottom rule sits there). At least the first two lines are always kept.
 *
 * @param {number[]} ys  Row lines, top to bottom, page fractions.
 * @param {number|null|undefined} frameBottom
 * @returns {number[]}
 */
export function rowsWithinFrame(ys, frameBottom) {
    const bottom = Number(frameBottom);
    if (ys.length < 3 || !Number.isFinite(bottom) || bottom <= 0) return ys;
    const gaps = ys.slice(1).map((y, index) => y - ys[index]);
    const row = median(gaps) ?? 0;
    const kept = ys.filter((y) => y <= bottom + 0.5 * row);
    return kept.length >= 2 ? kept : ys.slice(0, 2);
}

/**
 * Columns Detect fitted on a page scanned a little turned, turned with it: they
 * are measured upright, at the table's middle, so they are set upright first
 * and then turned as one table by the page's tilt (degrees clockwise). A tilt
 * under a tenth of a degree is no tilt (as Snap to table, SNAP_TILT).
 */
export function columnsAtPageTilt(boxes, tilt, aspect = 1) {
    const degrees = Math.round((Number(tilt) || 0) * 10) / 10;
    const upright = boxes.map((box) => (isColumn(box) ? { ...box, angle: 0 } : box));
    return Math.abs(degrees) >= 0.1 ? tiltColumns(upright, degrees, aspect) : upright;
}

export function fitColumnsToPrinted(existing, printed, top, bottom) {
    const sorted = [...existing].sort((a, b) => a.x - b.x);
    const wanted = [...printed].sort((a, b) => a.x - b.x);
    const used = new Set();
    const created = [];

    const columns = wanted.map((column, index) => {
        let match = null;
        if (sorted.length === wanted.length) {
            match = index;
        } else {
            let best = 0.5 * column.w;
            sorted.forEach((candidate, at) => {
                if (used.has(at)) return;
                const overlap = Math.min(candidate.x + candidate.w, column.x + column.w) - Math.max(candidate.x, column.x);
                if (overlap > best) {
                    best = overlap;
                    match = at;
                }
            });
        }
        if (match === null) {
            created.push(index);
            return { x: column.x, y: top, w: column.w, h: bottom - top, kind: 'column' };
        }
        used.add(match);
        return { ...sorted[match], x: column.x, y: top, w: column.w, h: bottom - top };
    });

    return { columns, created };
}

/** How much of a field's width may lie over the table's columns for it to become one. */
const COLUMN_OVERLAP = 0.25;

/**
 * Fields added over the ledger's table and stretched down two or more of
 * its rows, turned into columns. Such a box is meant to be read row by row,
 * one cell per person, the way the table's own columns are, not as lines of
 * free text (which also runs neighbouring rows' short values together).
 *
 * The column spans the table's rows, from its first row line to its last.
 * A field whose middle lies off the table stays a field, as does one that
 * covers more than a sliver of the table's columns (it would read their cells
 * a second time: only a gap between columns becomes one), and any field
 * `keep` names (the template's own). Returns the same array when nothing
 * changes.
 *
 * @param {object[]} boxes  Every marker (FieldMarker#toJSON()).
 * @param {number[]} ys     The row lines, page fractions, top to bottom.
 * @param {(box: object) => boolean} [keep]
 */
export function fieldsToColumns(boxes, ys, keep = () => false) {
    const columns = boxes.filter(isColumn);
    if (columns.length === 0 || ys.length < 3) return boxes;

    const left = Math.min(...columns.map((column) => column.x));
    const right = Math.max(...columns.map((column) => column.x + column.w));
    const middles = ys.slice(1).map((y, index) => (ys[index] + y) / 2);
    const indexes = columns.map((column) => Number(column.columnIndex)).filter(Number.isInteger);
    let columnIndex = Math.max(-1, ...indexes) + 1;
    let next = boxes;

    boxes.forEach((box, index) => {
        if (isColumn(box) || keep(box)) return;
        const centre = box.x + box.w / 2;
        if (centre < left || centre > right) return;
        const covered = columns.reduce((sum, column) => (
            sum + Math.max(0, Math.min(box.x + box.w, column.x + column.w) - Math.max(box.x, column.x))
        ), 0);
        if (covered > box.w * COLUMN_OVERLAP) return;
        if (middles.filter((middle) => middle >= box.y && middle <= box.y + box.h).length < 2) return;

        const { personGroup, personFieldOrder, ...field } = box;
        if (next === boxes) next = [...boxes];
        next[index] = { ...field, y: ys[0], h: ys[ys.length - 1] - ys[0], kind: 'column', columnIndex };
        columnIndex += 1;
    });

    return next;
}

/**
 * Fields that cover the middle of a ledger cell. Line detection takes the
 * handwriting under a field as the field's, so those cells go missing from
 * the table's rows. Returns the fields' indexes.
 */
export function fieldsOverLedger(boxes, ys) {
    const columns = boxes.filter(isColumn);
    if (columns.length === 0 || ys.length < 2) return [];

    // The middle half of each cell, where its writing sits.
    const rows = ys.slice(1).map((bottom, index) => {
        const quarter = (bottom - ys[index]) / 4;
        return [ys[index] + quarter, bottom - quarter];
    });
    const cells = columns.map((column) => [column.x + column.w / 4, column.x + column.w * 3 / 4]);

    return boxes.flatMap((box, index) => {
        if (isColumn(box)) return [];
        const overColumn = cells.some(([left, right]) => box.x < right && box.x + box.w > left);
        const overRow = rows.some(([top, bottom]) => box.y < bottom && box.y + box.h > top);
        return overColumn && overRow ? [index] : [];
    });
}

/**
 * What is wrong with a ledger grid, as sentences for the admin. `blocking`
 * ones stop the layout from saving (the server refuses them too); the rest
 * are warnings.
 *
 * @returns {Array<{message: string, blocking: boolean}>}
 */
export function ledgerGridProblems(columns, ys, { minGap = MIN_ROW_GAP, aspect = 1 } = {}) {
    if (columns.length === 0) return [];
    // A tilted table is checked as if it were level (turned back about the same
    // middle tiltColumns turns it about): its outer columns' tops and bottoms
    // then line up again, as the row lines (held at the page's middle) do.
    const tilt = gridTilt(columns);
    if (Math.abs(tilt) >= 0.05) {
        columns = tiltColumns(columns.map((column) => ({ ...column, kind: 'column' })), -tilt, aspect);
    }
    if (ys.length < 2) {
        return [{ message: 'Add the printed row lines: a ledger needs at least two.', blocking: true }];
    }

    const problems = [];
    const tooClose = ys.slice(1).some((y, index) => y - ys[index] < minGap);
    if (tooClose) {
        problems.push({ message: 'Two row lines sit almost on top of each other. Remove one.', blocking: true });
    }

    // A row beyond the columns is still carried along by the Align step;
    // more than that means the columns and the rows were moved apart.
    const band = columnBand(columns);
    const row = typicalGap(ys);
    const tolerance = Math.max(0.01, row);
    if (ys[0] < band.top - tolerance || ys[ys.length - 1] > band.bottom + tolerance) {
        problems.push({
            message: 'The row lines run outside the columns. Scans place the rows by the columns, '
                + 'so move the columns over the rows (or the rows into the columns).',
            blocking: true,
        });
    }

    const halfRow = Math.max(0.01, row / 2);
    columns.forEach((column) => {
        if (Math.abs(column.y - band.top) > halfRow || Math.abs(column.y + column.h - band.bottom) > halfRow) {
            problems.push({
                message: `Column “${column.name}” does not span the same rows as the other columns.`,
                blocking: false,
            });
        }
    });

    return problems;
}

/**
 * `count` row lines' bends for `columns` columns (the Align step's and the
 * Template Builder's column squares): per line, each column's [left end, right
 * end] moved up or down (page fractions, within ±0.2), or null for a straight
 * line. A lone number (an older bend) is a left end.
 *
 * A column's part of a line may also bend inside the column (a point added
 * with a double-click, for a tall capital or a tail in a wide cell): a third
 * entry, [[t, dy], ...], each t how far across the column (0 to 1, left to
 * right) and dy how far that point is moved, as the ends are. At most
 * MAX_BEND_POINTS per column; a column without any keeps its plain [left, right].
 *
 * A column's edge on a line may also be moved sideways, inside its column (a
 * rule that leans or curls where the column's box is straight): a fourth entry,
 * [left, right], page fractions. A square where two columns meet moves both
 * edges, so they stay joined. A column with none keeps its shorter entry.
 */
export const MAX_BEND_POINTS = 4;

/** How far a column's edge may be moved sideways on one line (page fraction): the scan keeps it inside its column. */
export const MAX_EDGE_SHIFT = 0.5;

export function fitBends(list, count, columns) {
    const fit = (dy) => Math.max(-0.2, Math.min(0.2, Math.round((Number(dy) || 0) * 100000) / 100000));
    const fitEdge = (dx) => Math.max(-MAX_EDGE_SHIFT, Math.min(MAX_EDGE_SHIFT, Math.round((Number(dx) || 0) * 100000) / 100000));
    const fitPoints = (points) => (Array.isArray(points) ? points : [])
        .filter((point) => Array.isArray(point) && Number(point[0]) > 0 && Number(point[0]) < 1)
        .map((point) => [Math.round(Number(point[0]) * 100000) / 100000, fit(point[1])])
        .sort((a, b) => a[0] - b[0])
        // Two points at one place are one.
        .filter((point, k, all) => k === 0 || point[0] - all[k - 1][0] > 0.001)
        .slice(0, MAX_BEND_POINTS);
    return Array.from({ length: count }, (_, index) => {
        const raw = Array.isArray(list) ? list[index] : null;
        if (!Array.isArray(raw) || raw.length !== columns) return null;
        const shifts = raw.map((ends) => {
            if (!Array.isArray(ends)) return [fit(ends), 0];
            const points = fitPoints(ends[2]);
            const edge = Array.isArray(ends[3]) ? [fitEdge(ends[3][0]), fitEdge(ends[3][1])] : [0, 0];
            if (edge[0] !== 0 || edge[1] !== 0) return [fit(ends[0]), fit(ends[1]), points, edge];
            return points.length ? [fit(ends[0]), fit(ends[1]), points] : [fit(ends[0]), fit(ends[1])];
        });
        return shifts.some(([l, r, points, edge]) => l !== 0 || r !== 0 || points?.length || edge) ? shifts : null;
    });
}

/** y at x along [x, y] knots (x rising), held level past either end; `none` without knots. */
function along(knots, x, none = 0) {
    if (knots.length === 0) return none;
    if (x <= knots[0][0]) return knots[0][1];
    for (let k = 1; k < knots.length; k += 1) {
        const [x0, y0] = knots[k - 1];
        const [x1, y1] = knots[k];
        if (x <= x1) return x1 > x0 ? y0 + (y1 - y0) * (x - x0) / (x1 - x0) : y1;
    }
    return knots[knots.length - 1][1];
}

/** Knots in x order, those at one x (a square two columns share) taken as one. */
function knotsInOrder(knots) {
    return [...knots].sort((a, b) => a[0] - b[0]).reduce((out, [x, y]) => {
        const last = out[out.length - 1];
        if (last && x - last[0] < 1e-6) last[1] = (last[1] + y) / 2;
        else out.push([x, y]);
        return out;
    }, []);
}

/**
 * Row lines' bends carried over to another set of columns (one added, split,
 * narrowed or deleted), so each line keeps the curve it had on the page. A
 * column that did not change keeps its entry as it is; a new or changed one
 * takes its ends from where the old line ran at its edges, and keeps the old
 * line's bends that now fall inside it as added points.
 *
 * @param {Array} bends                   Per line, per column of `before` (see fitBends).
 * @param {{l: number, r: number}[]} before  The columns the bends were made for, left to right.
 * @param {{l: number, r: number}[]} after   The columns now, left to right.
 * @returns {Array} per line, per column of `after`, or null for a straight line
 */
export function refitBends(bends, before, after) {
    const list = Array.isArray(bends) ? bends : [];
    if (before.length === 0 || after.length === 0) return list.map(() => null);
    const same = (a, b) => Math.abs(a.l - b.l) < 1e-4 && Math.abs(a.r - b.r) < 1e-4;
    const fitted = fitBends(list, list.length, before.length);

    return fitted.map((bend) => {
        if (!bend) return null;
        const line = [];
        const edges = [];
        before.forEach((column, c) => {
            const [dl, dr, points = [], edge = [0, 0]] = bend[c];
            line.push([column.l + edge[0], dl], [column.r + edge[1], dr]);
            points.forEach(([t, dy]) => line.push([column.l + t * (column.r - column.l), dy]));
            edges.push([column.l, edge[0]], [column.r, edge[1]]);
        });
        const heights = knotsInOrder(line);
        const shifts = knotsInOrder(edges);
        // An edge where an old one was keeps its move; one between two takes some of each.
        const shiftAt = (x) => {
            const near = edges.filter(([at]) => Math.abs(at - x) <= 0.004);
            const moved = near.find(([, shift]) => shift !== 0);
            if (near.length) return moved ? moved[1] : 0;
            return along(shifts, x);
        };

        return after.map((column) => {
            const kept = before.findIndex((old) => same(old, column));
            if (kept >= 0) return bend[kept];
            const el = shiftAt(column.l);
            const er = shiftAt(column.r);
            const [from, to] = [column.l + el, column.r + er];
            const [dl, dr] = [along(heights, from), along(heights, to)];
            const width = column.r - column.l;
            // The old line's turns inside the new column, those furthest off a straight run first.
            const points = heights
                .filter(([x]) => x > Math.max(from, column.l) + 0.003 && x < Math.min(to, column.r) - 0.003)
                .map(([x, dy]) => ({ x, dy, off: Math.abs(dy - along([[from, dl], [to, dr]], x)) }))
                .filter((point) => point.off > 0.0005)
                .sort((a, b) => b.off - a.off)
                .slice(0, MAX_BEND_POINTS)
                .map((point) => [(point.x - column.l) / width, point.dy])
                .sort((a, b) => a[0] - b[0]);
            return [dl, dr, points, [el, er]];
        });
    });
}

/** The least a column's own two edges keep apart when shifts are settled (page fraction). */
const EDGE_GAP = 0.004;

/**
 * The sideways shifts of the column edges on one row line as they can be drawn: each edge
 * where its square put it (`shiftOf(column, side)`, side 0 left and 1 right), but never
 * past its neighbour on the line, so the line only ever runs left to right. A shift is kept
 * relative to the column's box, so a column narrowed or moved afterwards can leave it too
 * big; this brings it back, the same for the screen (row-lines.js), the points sent to the
 * scan (rowLinePaths, columnEdgePaths) and every other reader. Only an edge that was moved is ever
 * held back, and only on a line that reaches it. (The squares cannot slide the table's own outer
 * edges; a column added at either end, placed by its dots, can have them moved.)
 *
 * @param {{l: number, r: number}[]} order  The columns, left to right.
 * @param {(column: number, side: 0|1) => number} shiftOf
 * @param {{l: number, r: number}} span     The line's own left and right ends.
 * @returns {Array<[number, number]>} per column [left, right] shift (page fractions)
 */
export function effectiveEdgeShifts(order, shiftOf, span) {
    // Only an edge that was moved can be held back: one nobody moved stays where its column has it.
    const nodes = [];
    order.forEach((column, c) => {
        const left = Number(shiftOf(c, 0)) || 0;
        const right = Number(shiftOf(c, 1)) || 0;
        const reached = (edge, inside) => edge > span.l - 0.002 && edge < span.r + 0.002
            && inside > span.l + 0.002 && inside < span.r - 0.002;
        const middle = (column.l + column.r) / 2;
        nodes.push({ c, side: 0, base: column.l, movable: reached(column.l, middle) && left !== 0 });
        nodes.push({ c, side: 1, base: column.r, movable: reached(column.r, middle) && right !== 0 });
    });
    const x = nodes.map((node) => (node.movable ? node.base + (Number(shiftOf(node.c, node.side)) || 0) : node.base));
    // A column's own two edges keep EDGE_GAP apart; one column's right edge may meet the next one's left.
    const gap = (i) => (nodes[i].side === 0 ? EDGE_GAP : 0);
    for (let i = 1; i < x.length; i += 1) {
        if (nodes[i].movable) x[i] = Math.max(x[i], x[i - 1] + gap(i - 1));
    }
    for (let i = x.length - 2; i >= 0; i -= 1) {
        if (nodes[i].movable) x[i] = Math.min(x[i], x[i + 1] - gap(i));
    }
    const out = order.map(() => [0, 0]);
    nodes.forEach((node, i) => {
        out[node.c][node.side] = node.movable ? Math.round((x[i] - node.base) * 100000) / 100000 : 0;
    });
    return out;
}

/**
 * A grid moved onto its page straightened by `degrees` (the server's
 * straighten_page: the page turned back by the grid's own tilt, grown so no
 * corner is cut off; see _straightened_point in line_markers.py), as Detect
 * and Scan do for a tilted grid. Every marker's centre goes where the page
 * takes it and loses that tilt; each row line keeps its own turn, bends and
 * sideways edges (their sizes in pixels kept), through the point the line
 * held at the page's middle; a line's own ends go along with it.
 *
 * @param {{boxes: object[], rows: number[], tilts?: number[], spans?: Array, bends?: Array}} grid
 * @param {number} degrees  Clockwise, as gridTilt.
 * @param {[number, number]} from  The page's size in pixels before.
 * @param {[number, number]} to    Its size straightened.
 * @returns {{boxes: object[], rows: number[], tilts: number[], spans: Array, bends: Array}}
 */
export function straightenedGrid(grid, degrees, from, to) {
    const [width, height] = from;
    const [newWidth, newHeight] = to;
    const radians = (Number(degrees) || 0) * Math.PI / 180;
    const cos = Math.cos(radians);
    const sin = Math.sin(radians);
    const round = (value) => Math.round(value * 100000) / 100000;
    /** Page fractions before → page fractions after. */
    const moved = (x, y) => {
        const dx = x * width - width / 2;
        const dy = y * height - height / 2;
        return [(newWidth / 2 + dx * cos + dy * sin) / newWidth, (newHeight / 2 - dx * sin + dy * cos) / newHeight];
    };
    const aspect = width / height;
    const newAspect = newWidth / newHeight;
    const columns = grid.boxes.filter(isColumn);
    const tilt = gridTilt(columns);

    const boxes = grid.boxes.map((box) => {
        const [cx, cy] = moved(box.x + box.w / 2, box.y + box.h / 2);
        const w = box.w * width / newWidth;
        const h = box.h * height / newHeight;
        const angle = Math.round(((Number(box.angle) || 0) - degrees) * 10) / 10;
        const { angle: _angle, ...plain } = box;
        return { ...plain, x: round(cx - w / 2), y: round(cy - h / 2), w: round(w), h: round(h), ...(angle ? { angle } : {}) };
    });
    const newTilt = gridTilt(boxes.filter(isColumn));
    const tilts = grid.rows.map((_, index) => Number(grid.tilts?.[index]) || 0);
    const rows = grid.rows.map((y, index) => {
        // The line through its point at the page's middle, at its new angle.
        const [x, yAt] = moved(0.5, y);
        return round(yAt - Math.tan((newTilt + tilts[index]) * Math.PI / 180) * (x - 0.5) * newAspect);
    });
    const spans = grid.rows.map((y, index) => {
        const span = grid.spans?.[index];
        if (!Number.isFinite(span?.l) || !Number.isFinite(span?.r)) return null;
        const angle = tilt + tilts[index];
        const end = (x) => moved(x, rowLineY(y, x, angle, aspect))[0];
        return { l: round(Math.max(0, end(span.l))), r: round(Math.min(1, end(span.r))) };
    });
    // Ups and downs, and sideways moves, keep their size in pixels.
    const dy = (value) => round((Number(value) || 0) * height / newHeight);
    const dx = (value) => round((Number(value) || 0) * width / newWidth);
    const bends = (grid.bends ?? []).map((bend) => (Array.isArray(bend)
        ? bend.map((ends) => {
            if (!Array.isArray(ends)) return [dy(ends), 0];
            const out = [dy(ends[0]), dy(ends[1])];
            if (ends.length > 2) out.push((Array.isArray(ends[2]) ? ends[2] : []).map(([t, value]) => [t, dy(value)]));
            if (ends.length > 3) out.push(Array.isArray(ends[3]) ? [dx(ends[3][0]), dx(ends[3][1])] : [0, 0]);
            return out;
        })
        : null));
    return { boxes, rows, tilts, spans, bends };
}

/**
 * Every row line as the Align step draws it (row-lines.js), as points across
 * the page: [[x, y], ...] in page fractions, left to right. A line runs from
 * its own ends (`spans[i]`, else the table's edges), turned by the table's
 * tilt (the columns' median) and its own (`tilts[i]` degrees more), through
 * its held height at the middle of the page; each column's piece of it ends
 * where its bends put it (`bends[i][c]` = [left, right] moved up or down),
 * through any points added inside the column (`bends[i][c][2]`, see fitBends).
 * What the server reads a bent or turned line along: one height per line
 * would read a curled page's rows on the straight.
 *
 * Returns null when every line is straight at the table's own tilt (nothing
 * more to tell than the heights).
 *
 * @param {number[]} rows      The row lines, held at x = 0.5.
 * @param {object[]} columns   The column markers ({x, w, angle}).
 * @param {object}   options   {tilts, spans, bends, aspect}
 * @returns {number[][][]|null}
 */
export function rowLinePaths(rows, columns, { tilts = [], spans = [], bends = null, aspect = 1 } = {}) {
    if (!Array.isArray(rows) || rows.length < 2 || !columns?.length) return null;
    const order = [...columns].map((box) => ({ l: box.x, r: box.x + box.w })).sort((a, b) => a.l - b.l);
    const tilt = gridTilt(columns);
    const left = Math.min(...order.map((column) => column.l));
    const right = Math.max(...order.map((column) => column.r));
    const fitted = fitBends(bends, rows.length, order.length);
    const own = rows.map((_, index) => Number(tilts?.[index]) || 0);
    if (own.every((value) => value === 0) && fitted.every((bend) => bend === null)) return null;

    const round = (value) => Math.round(value * 100000) / 100000;
    return rows.map((y, index) => {
        const angle = Math.round((tilt + own[index]) * 1000) / 1000;
        const span = spans?.[index];
        const l = Number.isFinite(span?.l) ? span.l : left;
        const r = Number.isFinite(span?.r) ? span.r : right;
        const bend = fitted[index];
        const at = (x, dy = 0) => [round(x), round(rowLineY(y + dy, x, angle, aspect))];
        const edges = bend ? effectiveEdgeShifts(order, (c, side) => bend[c][3]?.[side] ?? 0, { l, r }) : null;
        const points = [];
        order.forEach((column, c) => {
            const xa = Math.max(column.l, l);
            const xb = Math.min(column.r, r);
            if (xb - xa <= 0.002) return;
            // A column edge inside the line, or on the line's own end, moves with its
            // square (row-lines.js); an end part way across a column does not.
            const dl = bend && column.l > l - 0.002 ? bend[c][0] : 0;
            const dr = bend && column.r < r + 0.002 ? bend[c][1] : 0;
            // The edges moved sideways (inside the column) go where their squares put them.
            const sl = edges ? edges[c][0] : 0;
            const sr = edges ? edges[c][1] : 0;
            points.push(at(xa + sl, dl));
            // Points added inside the column (a curve round a capital), where the line reaches them.
            (bend?.[c]?.[2] ?? []).forEach(([t, dy]) => {
                const x = column.l + t * (column.r - column.l);
                if (x > xa + sl + 0.0005 && x < xb + sr - 0.0005) points.push(at(x, dy));
            });
            points.push(at(xb + sr, dr));
        });
        // The line's own ends, where no column's piece already starts or finishes it
        // (an outer edge moved inwards still starts or finishes it).
        const startsIt = order.some((column) => Math.abs(column.l - l) <= 0.002);
        const finishesIt = order.some((column) => Math.abs(column.r - r) <= 0.002);
        if (!points.length || (!startsIt && points[0][0] > round(l))) points.unshift(at(l));
        if (!finishesIt && points[points.length - 1][0] < round(r)) points.push(at(r));
        return points;
    });
}

/**
 * Where each column's edges run when a row line's square moved them sideways
 * (see fitBends): one entry per column, in the order given, [left, right], each
 * null (the edge is straight, the scan finds it on the page) or the points the
 * edge runs through, [[x, y], ...] top to bottom in page fractions - one per row
 * line that reaches it, at the line's own height there. The scan cuts the cells
 * along these, so a page whose ruled columns lean or curl is cropped as drawn.
 * Returns null when no edge was moved.
 *
 * @param {number[]} rows
 * @param {object[]} columns   The column markers ({x, w, angle}), in any order.
 * @param {object}   options   {tilts, spans, bends, aspect}, as rowLinePaths
 * @returns {Array<[number[][]|null, number[][]|null]>|null}
 */
export function columnEdgePaths(rows, columns, { tilts = [], spans = [], bends = null, aspect = 1 } = {}) {
    if (!Array.isArray(rows) || rows.length < 2 || !columns?.length) return null;
    const order = columns.map((box, original) => ({ l: box.x, r: box.x + box.w, original }))
        .sort((a, b) => a.l - b.l);
    const tilt = gridTilt(columns);
    const left = Math.min(...order.map((column) => column.l));
    const right = Math.max(...order.map((column) => column.r));
    const fitted = fitBends(bends, rows.length, order.length);
    const round = (value) => Math.round(value * 100000) / 100000;

    const result = columns.map(() => [null, null]);
    let any = false;
    const settled = rows.map((_, index) => {
        const span = spans?.[index];
        const bend = fitted[index];
        return bend ? effectiveEdgeShifts(order, (c, side) => bend[c][3]?.[side] ?? 0, {
            l: Number.isFinite(span?.l) ? span.l : left,
            r: Number.isFinite(span?.r) ? span.r : right,
        }) : null;
    });
    order.forEach((column, c) => {
        [0, 1].forEach((side) => {
            const path = [];
            let moved = false;
            rows.forEach((y, index) => {
                const bend = fitted[index];
                const span = spans?.[index];
                const l = Number.isFinite(span?.l) ? span.l : left;
                const r = Number.isFinite(span?.r) ? span.r : right;
                const edge = side ? column.r : column.l;
                // A line that stops short of this edge does not reach it.
                if (side ? edge > r + 0.002 : edge < l - 0.002) return;
                const shift = settled[index] ? settled[index][c][side] : 0;
                if (shift !== 0) moved = true;
                const angle = tilt + (Number(tilts?.[index]) || 0);
                const x = edge + shift;
                const dy = bend ? Number(bend[c][side]) || 0 : 0;
                path.push([round(x), round(rowLineY(y + dy, x, angle, aspect))]);
            });
            if (!moved) return;
            path.sort((a, b) => a[1] - b[1]);
            if (path.length >= 2) {
                result[column.original][side] = path;
                any = true;
            }
        });
    });
    return any ? result : null;
}
