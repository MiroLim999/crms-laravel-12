/**
 * A ledger's row lines over the page in the Align step.
 *
 * Each line runs across the table's columns with a grip on the table's left
 * and right edges. A grip selects its line and drags it (Shift: every line
 * together); Delete removes the selected line. A dragged line moves
 * freely and stays where it is let go; held with Alt, it snaps onto the page's
 * printed lines. Only the grips take
 * the pointer, so the columns under the lines can still be dragged.
 *
 * On a page scanned a little turned the lines turn with the table (`tilt`,
 * the columns' typical turn): each is held as its height across the middle of
 * the page and drawn through that point at the tilt (see rowLineY). A line may
 * be turned a little more or less than the table (`tilts[i]` degrees extra),
 * as no two printed rules on a curved page run quite alike.
 *
 * With `stretchable`, a line can also be made shorter or longer than the
 * table (`spans[i]` = {l, r}, page fractions; null = the table's edges):
 * dragging a grip sideways moves that end only, and Alt+drag pulls that end
 * anywhere (up or down too, which turns the line about its other end).
 *
 * With `bendable`, a line has a small square on every column edge it crosses
 * (the table's own two ends included): dragging one moves the line there up or
 * down (`bends[i][c]` = [left, right], page fractions; the line is then drawn
 * one piece per column). Where two columns meet, one square moves both their
 * ends, so the line stays joined there as the scan reads it. Shift+drag moves
 * that same square on every line at once, for a column whose lines all sit a
 * little off. A line's grip follows its bent end.
 *
 * A double-click on a line adds a square inside a column (`bends[i][c][2]`,
 * see fitBends), to curve the line round a capital or a tail there; a
 * double-click on such a square takes it away again. Such a square is dragged
 * anywhere in its column (between its neighbours and the column's edges); the
 * squares on column edges slide along the line, within their columns (the
 * table's own outer edges move up or down only).
 *
 * The squares show on the line under the pointer and the selected line only,
 * so they do not cover the writing. A square clicked stays picked: the arrow
 * keys move it (nudgePicked, nudgePickedSideways) and Delete puts it back
 * (removePicked).
 *
 * A square where two columns meet also slides sideways along its line, inside
 * its columns (`bends[i][c][3]` = [left, right] shift of column c's edges on
 * line i, see fitBends), so a rule that leans or curls is followed row by row:
 * the lines go through the moved squares, and the scan cuts the cells along the
 * column edges they make (ledger-grid.js columnEdgePaths).
 *
 * The layer keeps no rows of its own: the page renders the rows it holds and
 * is told about every change, so undo and the server see one set of rows.
 */

import { MAX_BEND_POINTS, clampRuledY, effectiveEdgeShifts, nearestLine, rowLineY, shiftRuledYs } from './ledger-grid.js';

/** The shortest a stretched line may be, as a share of the page's width. */
const MIN_SPAN = 0.05;
/** Column edges closer than this (share of the page's width) meet: one square moves both. */
const JOIN = 0.004;
/** The pointer within this many screen pixels of a line shows that line's squares. */
const NEAR_PIXELS = 14;
/** A point added inside a column stays this many screen pixels from the column's edges. */
const POINT_EDGE_PIXELS = 10;
/** How far a line's square may move from where the line would be (as fitBends keeps it). */
const MAX_BEND = 0.2;
/** The most a line may be turned (degrees). */
const MAX_LINE_TILT = 25;

/** With Alt held, a line dragged within this many screen pixels of a printed one snaps onto it. */
const SNAP_PIXELS = 8;

/** How a row line is told apart from its neighbours once moved: its position. */
export const rowKey = (y) => Number(y).toFixed(5);

export class RowLineLayer {
    /**
     * @param {object} options
     * @param {HTMLElement} options.overlay  The markers' overlay, the size of the page.
     * @param {() => ({horizontal?: number[]}|null)} [options.printedLines]  The page's printed lines.
     * @param {(index: number) => void} [options.onSelect]
     * @param {(rows: number[], change: {index: number, together: boolean}) => void} [options.onMove]
     * @param {(index: number) => void} [options.onRemove]
     * @param {boolean} [options.stretchable]  Grips can stretch their line.
     * @param {(index: number, change: {span: {l: number, r: number}, y: number, tilt: number}) => void} [options.onStretch]
     * @param {(spans: {l: number, r: number}[]) => void} [options.onStretchAll]  Every line selected and a grip
     *   dragged sideways: that end of every line moved by the same amount (each line's new span).
     * @param {boolean} [options.bendable]  Each column's part of a line can be moved up or down.
     * @param {(bends: Array) => void} [options.onBendAll]  A square moved, added or taken away (dragged,
     *   Shift+dragged on every line, nudged with the arrow keys): every line's bends as they now are
     *   (per line, per column [left, right] or [left, right, points]; see fitBends), one undo step.
     * @param {(message: string) => void} [options.onNotice]  Why a point could not be added.
     */
    constructor({
        overlay, printedLines = () => null, onSelect = () => {}, onMove = () => {}, onRemove = () => {},
        stretchable = false, onStretch = () => {}, onStretchAll = () => {}, bendable = false,
        onBendAll = () => {}, onNotice = () => {},
    }) {
        this.onNotice = onNotice;
        this.stretchable = stretchable;
        this.onStretch = onStretch;
        this.onStretchAll = onStretchAll;
        this.bendable = bendable;
        this.onBendAll = onBendAll;
        this.overlay = overlay;
        this.printedLines = printedLines;
        this.onSelect = onSelect;
        this.onMove = onMove;
        this.onRemove = onRemove;
        this.state = { rows: [], left: 0, right: 1, selected: null, estimated: new Set(), locked: false, tilt: 0, tilts: [], spans: [], columns: [], bends: [], aspect: 1 };
        // The line under the pointer (its squares show), the square picked for the
        // arrow keys ({index, key}), each line as drawn ({xs, ys}, for finding the
        // line under the pointer) and the lines being dragged.
        this.near = null;
        this.picked = null;
        this.paths = [];
        this.dragging = null;

        this.layer = document.createElement('div');
        this.layer.className = 'row-line-layer';
        this.layer.setAttribute('aria-hidden', 'true');
        overlay.appendChild(this.layer);

        this.layer.addEventListener('pointerdown', (event) => this.drag(event));
        // A double-click on a grip no longer removes its line: clicking a grip again
        // to drag it read as a double-click, and lines went while being adjusted.
        // A line is removed with Delete or the Rows − button.
        this.layer.addEventListener('dblclick', (event) => {
            if (!gripOf(event)) return;
            event.preventDefault();
            event.stopPropagation();
        });

        // A bent line's pieces (bendable only), and above them its squares. Layers of
        // their own: the row layer's children are its lines, one each.
        // Under them: a column edge a square moved sideways, drawn through the squares (the cell the scan cuts along).
        this.edgeLines = document.createElement('div');
        this.edgeLines.className = 'row-line-layer row-line-layer--edges';
        this.edgeLines.setAttribute('aria-hidden', 'true');
        overlay.appendChild(this.edgeLines);
        this.pieces = document.createElement('div');
        this.pieces.className = 'row-line-layer row-line-layer--pieces';
        this.pieces.setAttribute('aria-hidden', 'true');
        overlay.appendChild(this.pieces);
        this.handles = document.createElement('div');
        this.handles.className = 'row-line-layer row-line-layer--handles';
        this.handles.setAttribute('aria-hidden', 'true');
        overlay.appendChild(this.handles);
        this.handles.addEventListener('pointerdown', (event) => this.bend(event));

        if (bendable) {
            // The line the pointer is near shows its squares; leaving the page hides them.
            overlay.addEventListener('pointermove', (event) => this.track(event));
            overlay.addEventListener('pointerleave', () => this.setNear(null));
            // Before the markers see it: a double-click on a line adds a square there,
            // on a square added that way takes it away.
            overlay.addEventListener('dblclick', (event) => this.addOrRemovePoint(event), true);
        }
    }

    /**
     * Draw the rows as they stand. `dragging` marks the lines being moved,
     * drawn where the pointer has them before anything is committed.
     *
     * `tilt` is the table's turn in degrees clockwise, `tilts` how far each
     * line is turned beyond it, `aspect` the page's width over its height in
     * pixels.
     *
     * @param {{rows?: number[], left?: number, right?: number, selected?: number|'all'|null, estimated?: Set<string>, locked?: boolean, tilt?: number, tilts?: number[], aspect?: number}} state
     * @param {Set<number>|null} [dragging]
     */
    render(state = {}, dragging = null) {
        this.state = { ...this.state, ...state };
        const { rows, left, right, selected, estimated, locked, aspect } = this.state;
        this.dragging = dragging;
        // A picked square goes with its line: another line selected, or the line gone, lets go of it.
        if (this.picked && (this.picked.index >= rows.length || locked
            || (selected !== 'all' && selected !== this.picked.index))) this.picked = null;
        if (this.near !== null && this.near >= rows.length) this.near = null;

        this.layer.classList.toggle('is-locked', Boolean(locked));
        // The lines' elements are kept and updated, not replaced: a click selects
        // its line and redraws the layer, and a double-click only counts when
        // both clicks land on the same grip.
        while (this.layer.children.length > rows.length) this.layer.lastElementChild.remove();
        while (this.layer.children.length < rows.length) this.layer.appendChild(createRow());

        rows.forEach((y, index) => {
            const { l: lineLeft, r: lineRight } = this.spanOf(index);
            const isEstimated = estimated.has(rowKey(y));
            const row = this.layer.children[index];
            // selected 'all': every line is selected (Select all lines), and they move together.
            row.classList.toggle('is-selected', selected === 'all' || index === selected);
            row.classList.toggle('is-estimated', isEstimated);
            row.classList.toggle('is-dragging', Boolean(dragging?.has(index)));
            // Bent: drawn one piece per column (renderPieces), not as one rule.
            row.classList.toggle('is-bent', this.isBent(index));
            const angle = this.angleOf(index);
            // From its left grip to its right one: each where its end's square put it
            // (the line's own height at its ends when they are not bent).
            const ends = this.endBends(index);
            const yLeft = rowLineY(y + ends.l, lineLeft, angle, aspect);
            const yRight = rowLineY(y + ends.r, lineRight, angle, aspect);
            const run = Math.max(0, lineRight - lineLeft);
            // In pixels the run is run * width and the rise (yRight - yLeft) * height (aspect = width / height).
            const turn = Math.round(Math.atan2(yRight - yLeft, run * aspect) * 180 / Math.PI * 1000) / 1000;
            const length = Math.hypot(run, (yRight - yLeft) / aspect);
            row.style.top = `${yLeft * 100}%`;
            row.style.left = `${lineLeft * 100}%`;
            row.style.width = `${length * 100}%`;
            row.style.transform = turn ? `rotate(${turn}deg)` : '';
            row.querySelectorAll('.row-line__grip').forEach((grip) => {
                grip.dataset.index = String(index);
                grip.title = isEstimated
                    ? `Row line ${index + 1} has no printed line under it. Check it against the page; drag to move it.`
                    : (this.stretchable
                        ? `Row line ${index + 1}: drag up or down to move (Shift: every line), sideways to stretch, Alt+drag to pull this end anywhere. Delete removes it.`
                        : `Row line ${index + 1}: drag to move (Shift: every line). Delete removes it.`);
            });
        });
        this.renderPieces(dragging);
    }

    /**
     * How far the `side` ('l' or 'r') end of column `column`'s part of line `index`
     * is moved (page fraction), 0 when not. Kept per column as [left, right]; a lone
     * number (an older bend) is its left end.
     */
    bendOf(index, column, side = 'l') {
        const raw = this.state.bends?.[index]?.[column];
        if (Array.isArray(raw)) return Number(raw[side === 'r' ? 1 : 0]) || 0;
        return side === 'l' ? Number(raw) || 0 : 0;
    }

    /**
     * How far column `column`'s `side` ('l' or 'r') edge is moved sideways on line `index` (page
     * fraction, 0 when not): the fourth entry of its bends, see fitBends.
     */
    edgeOf(index, column, side = 'l') {
        const raw = this.state.bends?.[index]?.[column];
        const edge = Array.isArray(raw) && Array.isArray(raw[3]) ? raw[3] : null;
        return edge ? Number(edge[side === 'r' ? 1 : 0]) || 0 : 0;
    }

    /** The points added inside column `column` on line `index`: [[t, dy], ...], left to right (see fitBends). */
    pointsOf(index, column) {
        const raw = this.state.bends?.[index]?.[column];
        const points = Array.isArray(raw) && Array.isArray(raw[2]) ? raw[2] : [];
        return points
            .filter((point) => Array.isArray(point) && Number(point[0]) > 0 && Number(point[0]) < 1)
            .map((point) => [Number(point[0]), Number(point[1]) || 0])
            .sort((a, b) => a[0] - b[0]);
    }

    /** Every line's bends as they stand, as copies: per line, per column [left, right, points, [left, right] sideways]. */
    bendTable() {
        const count = this.state.columns?.length ?? 0;
        return this.state.rows.map((_, line) => Array.from({ length: count }, (_, c) => [
            this.bendOf(line, c, 'l'), this.bendOf(line, c, 'r'), this.pointsOf(line, c).map((point) => [...point]),
            [this.edgeOf(line, c, 'l'), this.edgeOf(line, c, 'r')],
        ]));
    }

    /**
     * Line `index` as one piece per column it crosses, each with the ends it can
     * move: on the column's left and right edges, and the line's own ends when they
     * are on a column's edge (`startEnd`, `finishEnd`; its grip goes with it). An
     * end part way across a column does not move. `points` are those added inside
     * the column, where the line reaches them (k: their place in pointsOf).
     */
    piecesOf(index) {
        const { l, r } = this.spanOf(index);
        const pieces = [];
        // Each edge where its square put it, but never past its neighbour (a column narrowed since).
        const settled = effectiveEdgeShifts(this.state.columns ?? [], (c, side) => this.edgeOf(index, c, side ? 'r' : 'l'), { l, r });
        (this.state.columns ?? []).forEach((column, c) => {
            const baseA = Math.max(column.l, l);
            const baseB = Math.min(column.r, r);
            if (baseB - baseA <= 0.002) return;
            const startEnd = Math.abs(column.l - l) <= 0.002;
            const finishEnd = Math.abs(column.r - r) <= 0.002;
            const left = column.l > l + 0.002 || startEnd;
            const right = column.r < r - 0.002 || finishEnd;
            const width = column.r - column.l;
            // An edge may sit sideways of where the column's box has it. (The squares only
            // slide edges between columns; an outer edge is moved by placing a new column.)
            const sl = left ? settled[c][0] : 0;
            const sr = right ? settled[c][1] : 0;
            const xa = baseA + sl;
            const xb = baseB + sr;
            pieces.push({
                column: c, xa, xb, baseA, baseB, sl, sr, left, right, startEnd, finishEnd,
                dl: left ? this.bendOf(index, c, 'l') : 0,
                dr: right ? this.bendOf(index, c, 'r') : 0,
                points: this.pointsOf(index, c)
                    .map(([t, dy], k) => ({ x: column.l + t * width, dy, k }))
                    .filter((point) => point.x > xa + 0.0005 && point.x < xb - 0.0005),
            });
        });
        return pieces;
    }

    /** How far line `index`'s own left and right ends are moved by their squares (0 when not). */
    endBends(index) {
        if (!this.bendable) return { l: 0, r: 0 };
        const pieces = this.piecesOf(index);
        const first = pieces.find((piece) => piece.startEnd);
        const last = pieces.find((piece) => piece.finishEnd);
        return { l: first ? first.dl : 0, r: last ? last.dr : 0 };
    }

    isBent(index) {
        return this.bendable && (this.state.columns?.length ?? 0) > 0
            && this.piecesOf(index).some((piece) => Math.abs(piece.dl) > 1e-9 || Math.abs(piece.dr) > 1e-9
                || Math.abs(piece.sl) > 1e-9 || Math.abs(piece.sr) > 1e-9
                || piece.points.some((point) => Math.abs(point.dy) > 1e-9));
    }

    /**
     * Line `index` as drawn: `line`, its points left to right ({x, y}, page
     * fractions), and `handles`, its squares ({x, y, dy, refs, key, end, point}).
     * `refs` are the bends a square moves ([column, 0 | 1] for a column's left or
     * right end, [column, 2, k] for a point inside it). Where two columns meet,
     * one square holds both ends (the scan reads the line through one point
     * there, so the line is never drawn apart at a column edge).
     */
    nodesOf(index) {
        const { rows, aspect } = this.state;
        const y = rows[index];
        const angle = this.angleOf(index);
        const at = (x, dy) => rowLineY(y + dy, x, angle, aspect);
        const { l, r } = this.spanOf(index);
        const line = [];
        const handles = [];
        // Where the line meets each column edge a square moved sideways (renderPieces draws that edge).
        const edges = [];
        this.piecesOf(index).forEach((piece) => {
            if (piece.left && !piece.startEnd) edges.push({ column: piece.column, side: 0, x: piece.xa, y: at(piece.xa, piece.dl), moved: Math.abs(piece.sl) > 1e-9 });
            if (piece.right && !piece.finishEnd) edges.push({ column: piece.column, side: 1, x: piece.xb, y: at(piece.xb, piece.dr), moved: Math.abs(piece.sr) > 1e-9 });
            line.push({ x: piece.xa, y: at(piece.xa, piece.dl) });
            if (piece.left) handles.push({ x: piece.xa, dy: piece.dl, refs: [[piece.column, 0]], end: piece.startEnd ? 'l' : null, base: piece.baseA });
            piece.points.forEach((point) => {
                line.push({ x: point.x, y: at(point.x, point.dy) });
                handles.push({ x: point.x, dy: point.dy, refs: [[piece.column, 2, point.k]], end: null, point: true });
            });
            line.push({ x: piece.xb, y: at(piece.xb, piece.dr) });
            if (piece.right) handles.push({ x: piece.xb, dy: piece.dr, refs: [[piece.column, 1]], end: piece.finishEnd ? 'r' : null, base: piece.baseB });
        });
        // The line's own ends, where no column's piece already starts or finishes it.
        const pieces = this.piecesOf(index);
        if (!line.length || (!pieces.some((piece) => piece.startEnd) && line[0].x > l + 1e-6)) line.unshift({ x: l, y: at(l, 0) });
        if (!pieces.some((piece) => piece.finishEnd) && line[line.length - 1].x < r - 1e-6) line.push({ x: r, y: at(r, 0) });

        const joined = [];
        handles.forEach((handle) => {
            const last = joined[joined.length - 1];
            const meets = last && !last.point && !handle.point && !last.end && !handle.end
                && last.refs[last.refs.length - 1][1] === 1 && handle.refs[0][1] === 0
                && handle.x - last.x <= JOIN;
            if (meets) {
                joined[joined.length - 1] = {
                    x: (last.x + handle.x) / 2, dy: (last.dy + handle.dy) / 2, refs: [...last.refs, ...handle.refs], end: null,
                    base: (last.base + handle.base) / 2,
                };
            } else {
                joined.push(handle);
            }
        });
        joined.forEach((handle) => {
            handle.key = handle.refs.map(([c, slot, k]) => (slot === 2 ? `${c}p${k}` : `${c}${slot ? 'r' : 'l'}`)).join('+');
            handle.y = at(handle.x, handle.dy);
        });
        return { line, handles: joined, edges };
    }

    /** Line `index`'s square `key` as it stands now, or null. */
    handleOf(index, key) {
        if (!Number.isInteger(index) || index < 0 || index >= this.state.rows.length) return null;
        return this.nodesOf(index).handles.find((handle) => handle.key === key) ?? null;
    }

    /** How far line `index`'s squares may go: not past the lines above and below, nor off the page. */
    limitOf(line) {
        const { rows } = this.state;
        const gap = 0.004;
        return {
            low: Math.max(-MAX_BEND, (line > 0 ? rows[line - 1] + gap : 0) - rows[line]),
            high: Math.min(MAX_BEND, (line < rows.length - 1 ? rows[line + 1] - gap : 1) - rows[line]),
        };
    }

    /** Each line drawn one piece per stretch between its squares (when bent), and its squares. */
    renderPieces() {
        const { rows, columns, aspect, selected, estimated, locked } = this.state;
        const dragging = this.dragging;
        this.pieces.classList.toggle('is-locked', Boolean(locked));
        this.handles.classList.toggle('is-locked', Boolean(locked));
        const segments = [];
        const handles = [];
        const edgeRuns = new Map();
        this.paths = [];
        this.edgeLines.classList.toggle('is-locked', Boolean(locked));
        if (this.bendable && columns?.length) {
            rows.forEach((_, index) => {
                const { line, handles: own, edges } = this.nodesOf(index);
                edges.forEach((joint) => {
                    const run = edgeRuns.get(`${joint.column}:${joint.side}`) ?? { moved: false, points: [] };
                    run.moved = run.moved || joint.moved;
                    run.points.push({ x: joint.x, y: joint.y });
                    edgeRuns.set(`${joint.column}:${joint.side}`, run);
                });
                this.paths[index] = { xs: line.map((point) => point.x), ys: line.map((point) => point.y) };
                if (this.isBent(index)) {
                    for (let k = 1; k < line.length; k += 1) {
                        if (Math.hypot(line[k].x - line[k - 1].x, line[k].y - line[k - 1].y) > 1e-6) {
                            segments.push({ index, a: line[k - 1], b: line[k] });
                        }
                    }
                }
                own.forEach((handle) => handles.push({ ...handle, index }));
            });
        }

        // The edges a square moved, one stretch between each pair of lines it runs through. Two columns
        // that meet share an edge: drawn once.
        const edgeSegments = [];
        const drawn = new Set();
        edgeRuns.forEach((run) => {
            if (!run.moved || run.points.length < 2) return;
            const points = [...run.points].sort((a, b) => a.y - b.y);
            const signature = points.map((point) => `${point.x.toFixed(4)},${point.y.toFixed(4)}`).join(' ');
            if (drawn.has(signature)) return;
            drawn.add(signature);
            for (let k = 1; k < points.length; k += 1) edgeSegments.push({ a: points[k - 1], b: points[k] });
        });
        while (this.edgeLines.children.length > edgeSegments.length) this.edgeLines.lastElementChild.remove();
        while (this.edgeLines.children.length < edgeSegments.length) this.edgeLines.appendChild(createPiece('row-line__edge'));
        edgeSegments.forEach(({ a, b }, k) => placeSegment(this.edgeLines.children[k], a, b, aspect));

        while (this.pieces.children.length > segments.length) this.pieces.lastElementChild.remove();
        while (this.pieces.children.length < segments.length) this.pieces.appendChild(createPiece());
        segments.forEach(({ index, a, b }, k) => {
            const node = this.pieces.children[k];
            placeSegment(node, a, b, aspect);
            node.classList.toggle('is-selected', selected === 'all' || index === selected);
            node.classList.toggle('is-estimated', estimated.has(rowKey(rows[index])));
            node.classList.toggle('is-dragging', Boolean(dragging?.has(index)));
        });

        while (this.handles.children.length > handles.length) this.handles.lastElementChild.remove();
        while (this.handles.children.length < handles.length) this.handles.appendChild(createHandle());
        handles.forEach((handle, k) => {
            const node = this.handles.children[k];
            node.style.left = `${handle.x * 100}%`;
            node.style.top = `${handle.y * 100}%`;
            node.dataset.index = String(handle.index);
            node.dataset.key = handle.key;
            // On the line's own end the grip is there: the square sits just inside it, so both can be taken.
            node.classList.toggle('is-line-start', handle.end === 'l');
            node.classList.toggle('is-line-finish', handle.end === 'r');
            node.classList.toggle('is-point', Boolean(handle.point));
            node.classList.toggle('is-selected', selected === 'all' || handle.index === selected);
            node.classList.toggle('is-estimated', estimated.has(rowKey(rows[handle.index])));
            node.title = handleTitle(handle);
        });
        this.updateShown();
    }

    /**
     * Which squares show: those of the selected line, of the line under the
     * pointer and of the lines being dragged, and the picked one.
     */
    updateShown() {
        const { selected } = this.state;
        const dragging = this.dragging;
        [...this.handles.children].forEach((node) => {
            const index = Number(node.dataset.index);
            const picked = Boolean(this.picked && this.picked.index === index && this.picked.key === node.dataset.key);
            node.classList.toggle('is-picked', picked);
            node.classList.toggle('is-dragging', Boolean(dragging?.has(index)));
            node.classList.toggle('is-shown', picked || index === selected || index === this.near || Boolean(dragging?.has(index)));
        });
    }

    /** The pointer moved over the page: show the squares of the line it is near. */
    track(event) {
        if (this.dragging || this.state.locked || !this.paths.length) return;
        // Nor do the lines' squares show under those dots.
        if (event.target instanceof Element && event.target.closest('.corner-picker')) {
            this.setNear(null);
            return;
        }
        const box = this.overlay.getBoundingClientRect();
        if (box.width < 1 || box.height < 1) return;
        this.setNear(this.lineNear((event.clientX - box.left) / box.width, (event.clientY - box.top) / box.height, box));
    }

    setNear(index) {
        if (index === this.near) return;
        this.near = index;
        this.updateShown();
    }

    /** The line within NEAR_PIXELS of the page point (px, py), the nearest one, or null. */
    lineNear(px, py, box) {
        const reach = NEAR_PIXELS / Math.max(1, box.width);
        let best = null;
        let bestDistance = NEAR_PIXELS;
        this.paths.forEach((path, index) => {
            if (!path || path.xs.length < 2) return;
            if (px < path.xs[0] - reach || px > path.xs[path.xs.length - 1] + reach) return;
            const distance = Math.abs(interpolate(px, path.xs, path.ys) - py) * box.height;
            if (distance <= bestDistance) {
                best = index;
                bestDistance = distance;
            }
        });
        return best;
    }

    /**
     * A double-click on a square added inside a column takes it away. On a line
     * inside a column, it adds one there, where the line already is (nothing
     * moves until it is dragged), picked for the arrow keys.
     */
    addOrRemovePoint(event) {
        if (this.state.locked || !this.state.rows.length) return;
        const target = event.target instanceof Element ? event.target : null;
        // Dots being placed over the page (Manual outline, a new column) take their own double-clicks.
        if (target?.closest('.corner-picker')) return;
        const square = target?.closest('.row-line__bend');
        if (square) {
            event.preventDefault();
            event.stopPropagation();
            if (square.classList.contains('is-point')) this.removePoint(Number(square.dataset.index), square.dataset.key);
            return;
        }
        if (target?.closest('.row-line__grip')) return;

        const box = this.overlay.getBoundingClientRect();
        if (box.width < 1 || box.height < 1) return;
        const px = (event.clientX - box.left) / box.width;
        const py = (event.clientY - box.top) / box.height;
        const index = this.lineNear(px, py, box);
        if (index === null) return;
        const columns = this.state.columns ?? [];
        const column = columns.findIndex((candidate) => px > candidate.l && px < candidate.r);
        if (column < 0) return;
        event.preventDefault();
        event.stopPropagation();

        const { l, r } = this.spanOf(index);
        const edge = POINT_EDGE_PIXELS / box.width;
        // Too near a column edge (as it now runs on this line): the square already there does it.
        const piece = this.piecesOf(index).find((candidate) => candidate.column === column);
        if (!piece || px < piece.xa + edge || px > piece.xb - edge) return;
        const table = this.bendTable();
        const points = table[index][column][2];
        if (points.length >= MAX_BEND_POINTS) {
            this.onNotice(`A row line can have at most ${MAX_BEND_POINTS} added points in one column.`);
            return;
        }
        const path = this.paths[index];
        const base = rowLineY(this.state.rows[index], px, this.angleOf(index), this.state.aspect);
        const t = Math.round(((px - columns[column].l) / (columns[column].r - columns[column].l)) * 100000) / 100000;
        points.push([t, interpolate(px, path.xs, path.ys) - base]);
        points.sort((a, b) => a[0] - b[0]);
        this.picked = { index, key: `${column}p${points.findIndex((point) => point[0] === t)}` };
        this.onSelect(index);
        this.onBendAll(table);
    }

    /** Take away line `index`'s added point `key` (one undo step). */
    removePoint(index, key) {
        const match = /^(\d+)p(\d+)$/.exec(String(key));
        if (!match || !Number.isInteger(index) || index < 0 || index >= this.state.rows.length) return;
        const table = this.bendTable();
        const points = table[index][Number(match[1])]?.[2];
        if (!points || !points[Number(match[2])]) return;
        points.splice(Number(match[2]), 1);
        this.picked = null;
        this.onBendAll(table);
    }

    /** A square was clicked and is held for the arrow keys. */
    get hasPicked() {
        return this.picked !== null;
    }

    /** Let go of the picked square. True when one was picked. */
    clearPicked() {
        if (!this.picked) return false;
        this.picked = null;
        this.updateShown();
        return true;
    }

    /** The picked square moved `pixels` screen pixels down (up when negative), one undo step. True when done. */
    nudgePicked(pixels) {
        if (!this.picked || this.state.locked) return false;
        const { index, key } = this.picked;
        const handle = this.handleOf(index, key);
        if (!handle) {
            this.clearPicked();
            return false;
        }
        const height = Math.max(1, this.overlay.getBoundingClientRect().height);
        const table = this.bendTable();
        setRefs(table[index], handle.refs, clampTo(handle.dy + pixels / height, this.limitOf(index)));
        this.onBendAll(table);
        return true;
    }

    /**
     * The picked square moved `pixels` screen pixels to the right (left when negative), one undo
     * step: a column edge's square along its line, an added point across its column, each kept
     * inside its column. True when it moved.
     */
    nudgePickedSideways(pixels) {
        if (!this.picked || this.state.locked) return false;
        const { index, key } = this.picked;
        const handle = this.handleOf(index, key);
        if (!handle) {
            this.clearPicked();
            return false;
        }
        const range = handle.point ? this.sidewaysOf(index, handle) : this.edgeRangeOf(index, handle);
        if (!range) return false;
        const width = Math.max(1, this.overlay.getBoundingClientRect().width);
        const x = clampTo(handle.x + pixels / width, range);
        if (Math.abs(x - handle.x) < 1e-9) return false;
        const table = this.bendTable();
        if (handle.point) {
            // The same height off the line's own, a little further along it.
            table[index][range.column][2][range.k][0] = Math.round(((x - range.left) / range.width) * 100000) / 100000;
        } else {
            setEdgeRefs(table[index], handle.refs, Math.round((x - handle.base) * 100000) / 100000);
        }
        this.onBendAll(table);
        return true;
    }

    /**
     * Delete on the picked square: an added point is taken away, a column edge's
     * square goes back onto the straight line. True when done.
     */
    removePicked() {
        if (!this.picked || this.state.locked) return false;
        const { index, key } = this.picked;
        const handle = this.handleOf(index, key);
        if (!handle) {
            this.clearPicked();
            return false;
        }
        if (handle.point) {
            this.removePoint(index, key);
            return true;
        }
        const table = this.bendTable();
        setRefs(table[index], handle.refs, 0);
        setEdgeRefs(table[index], handle.refs, 0);
        this.onBendAll(table);
        return true;
    }

    /**
     * A square dragged: the line moves there, up or down, between its neighbours. A square on
     * a column edge also slides sideways, and an added point anywhere, both only inside their
     * own column (edgeRangeOf, sidewaysOf). Shift: a column-edge square on every line that has
     * it, by the same amount (each still kept between its own neighbours). A click without a
     * drag picks the square for the arrow keys.
     */
    bend(event) {
        const node = event.target instanceof Element ? event.target.closest('.row-line__bend') : null;
        if (!node || event.button !== 0 || this.state.locked) return;
        event.preventDefault();
        event.stopPropagation();

        const index = Number(node.dataset.index);
        const key = node.dataset.key;
        const handle = this.handleOf(index, key);
        if (!handle) return;
        const { rows } = this.state;
        const originalBends = this.state.bends;
        const start = this.bendTable();
        // An added point is its own line's only; a column edge's square is on every line that reaches it.
        const from = new Map(event.shiftKey && !handle.point
            ? rows.map((_, line) => [line, line === index ? handle : this.handleOf(line, key)]).filter(([, own]) => own)
            : [[index, handle]]);
        const moving = new Set(from.keys());
        const limits = new Map([...moving].map((line) => [line, this.limitOf(line)]));
        // How far each may slide sideways, if at all: a column edge's square (between its
        // neighbours on the line) or an added point (inside its column).
        const slides = new Map([...from].map(([line, square]) => [line, square.point
            ? this.sidewaysOf(line, square)
            : this.edgeRangeOf(line, square)]).filter(([, range]) => range));
        const pageY = (clientY) => {
            const box = this.overlay.getBoundingClientRect();
            return (clientY - box.top) / Math.max(1, box.height);
        };
        const pageX = (clientX) => {
            const box = this.overlay.getBoundingClientRect();
            return (clientX - box.left) / Math.max(1, box.width);
        };
        const startY = pageY(event.clientY);
        const startX = pageX(event.clientX);
        let current = start;
        let moved = false;
        this.picked = { index, key };
        this.onSelect(index);
        this.updateShown();

        const move = (moveEvent) => {
            // A click that wobbles a pixel only picks the square.
            if (!moved && Math.hypot(moveEvent.clientX - event.clientX, moveEvent.clientY - event.clientY) < 2) return;
            // Without room to slide, only up and down count: a click that wobbles sideways still picks it.
            if (!moved && slides.size === 0 && Math.abs(moveEvent.clientY - event.clientY) < 2) return;
            moved = true;
            const dy = pageY(moveEvent.clientY) - startY;
            const dx = pageX(moveEvent.clientX) - startX;
            current = start.map((own, line) => {
                const square = from.get(line);
                if (!square) return own;
                const next = copyLine(own);
                const range = slides.get(line);
                if (square.point) {
                    if (range) {
                        const x = clampTo(square.x + dx, range);
                        const point = next[range.column][2][range.k];
                        point[0] = Math.round(((x - range.left) / range.width) * 100000) / 100000;
                        // Where the pointer has the square on the page, as a height off the line's own at that x.
                        const y = rowLineY(rows[line] + square.dy, square.x, this.angleOf(line), this.state.aspect) + dy;
                        point[1] = clampTo(y - rowLineY(rows[line], x, this.angleOf(line), this.state.aspect), limits.get(line));
                    } else {
                        setRefs(next, square.refs, clampTo(square.dy + dy, limits.get(line)));
                    }
                    return next;
                }
                setRefs(next, square.refs, clampTo(square.dy + dy, limits.get(line)));
                if (range) {
                    // The edge is the column's own; the square slides along the line and the edge goes with it.
                    const x = clampTo(square.x + dx, range);
                    setEdgeRefs(next, square.refs, Math.round((x - square.base) * 100000) / 100000);
                }
                return next;
            });
            this.render({ bends: current }, moving);
        };
        const finish = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', finish);
            window.removeEventListener('pointercancel', finish);
            if (!moved) this.render({ bends: originalBends });
            else this.onBendAll(current);
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', finish);
        window.addEventListener('pointercancel', finish);
    }

    /**
     * How far an added point (`handle`, on line `index`) may slide sideways: within its
     * column and the line's own span, POINT_EDGE_PIXELS from either edge, and between
     * the line's other points there, so the points keep their order. Page fractions.
     */
    sidewaysOf(index, handle) {
        const [column, , k] = handle.refs[0];
        const piece = this.piecesOf(index).find((candidate) => candidate.column === column);
        const area = this.state.columns?.[column];
        if (!piece || !area) return null;
        // The points the line really runs through here (not one a moved edge has left outside),
        // and the column's edges as they now run on this line.
        const here = piece.points.findIndex((point) => point.k === k);
        if (here < 0) return null;
        const edge = POINT_EDGE_PIXELS / Math.max(1, this.overlay.getBoundingClientRect().width);
        const low = Math.max(piece.xa, here > 0 ? piece.points[here - 1].x : -Infinity) + edge;
        const high = Math.min(piece.xb, here < piece.points.length - 1 ? piece.points[here + 1].x : Infinity) - edge;
        // No room between its neighbours: it stays where it is, up and down only.
        const room = low <= high;
        return { column, k, left: area.l, width: area.r - area.l, low: room ? low : handle.x, high: room ? high : handle.x };
    }

    /**
     * How far a square on a column edge (`handle`, on line `index`) may slide sideways: from the
     * square before it on the line (the column's other edge, or a point added inside) to the
     * one after, POINT_EDGE_PIXELS short of either, so it stays inside its columns and the
     * line's order holds. Page fractions; null when it cannot move (the table's own edges).
     */
    edgeRangeOf(index, handle) {
        if (handle.point || handle.end || handle.base === undefined) return null;
        const ids = handle.key.split('+');
        const anchors = [];
        this.piecesOf(index).forEach((piece) => {
            anchors.push({ id: `${piece.column}l`, x: piece.xa });
            piece.points.forEach((point) => anchors.push({ id: `${piece.column}p${point.k}`, x: point.x }));
            anchors.push({ id: `${piece.column}r`, x: piece.xb });
        });
        const first = anchors.findIndex((anchor) => ids.includes(anchor.id));
        const last = anchors.length - 1 - [...anchors].reverse().findIndex((anchor) => ids.includes(anchor.id));
        if (first < 0 || last < first) return null;
        const edge = POINT_EDGE_PIXELS / Math.max(1, this.overlay.getBoundingClientRect().width);
        const low = first > 0 ? anchors[first - 1].x + edge : handle.x;
        const high = last < anchors.length - 1 ? anchors[last + 1].x - edge : handle.x;
        return low <= high ? { low, high } : { low: handle.x, high: handle.x };
    }

    /** Line `index`'s left and right ends (page fractions): its own stretch, else the table's edges. */
    spanOf(index) {
        const { spans, left, right } = this.state;
        const span = spans?.[index];
        return span && Number.isFinite(span.l) && Number.isFinite(span.r) ? { l: span.l, r: span.r } : { l: left, r: right };
    }

    /** Line `index`'s turn in degrees clockwise: the table's and its own. */
    angleOf(index) {
        const { tilt, tilts } = this.state;
        return Math.round(((Number(tilt) || 0) + (Number(tilts?.[index]) || 0)) * 1000) / 1000;
    }

    drag(event) {
        const grip = gripOf(event);
        if (!grip || event.button !== 0 || event.ctrlKey || event.metaKey || this.state.locked) return;
        event.preventDefault();
        event.stopPropagation();

        const index = Number(grip.dataset.index);
        // Shift, or every line selected: the lines move together.
        const allSelected = this.state.selected === 'all';
        const together = event.shiftKey || allSelected;
        const isEnd = grip.classList.contains('is-end');
        const origin = [...this.state.rows];
        const original = { rows: this.state.rows, spans: this.state.spans, tilts: this.state.tilts };
        const span0 = this.spanOf(index);
        const angle0 = this.angleOf(index);
        const table = Number(this.state.tilt) || 0;
        // On a turned line the grip is higher or lower than the line's middle
        // height, which is what a line is held as and snapped by.
        const gripX = isEnd ? span0.r : span0.l;
        // A bent end puts its grip that much higher or lower too.
        const offset = rowLineY(0, gripX, angle0, this.state.aspect) + this.endBends(index)[isEnd ? 'r' : 'l'];
        const bounds = () => this.overlay.getBoundingClientRect();
        const pageY = (clientY) => {
            const box = bounds();
            return { y: (clientY - box.top) / Math.max(1, box.height) - offset, height: Math.max(1, box.height) };
        };
        const startY = pageY(event.clientY).y;
        const moving = new Set(together ? origin.map((_, i) => i) : [index]);
        const stretchable = this.stretchable && !together;
        // Every line selected (not Shift): sideways stretches that end of all of them, up or down moves them.
        const stretchAll = this.stretchable && allSelected && !event.shiftKey;
        // 'move' (the line, up or down), 'x' (this end sideways), 'free' (this end anywhere)
        // or 'all-x' (this end of every line sideways).
        let mode = stretchable ? (event.altKey ? 'free' : null) : (stretchAll ? null : 'move');
        let current = origin;
        let stretched = null;
        let stretchedAll = null;
        const spans0 = origin.map((_, i) => this.spanOf(i));
        // With every line selected, they stay selected while dragged.
        if (!allSelected) this.onSelect(index);

        const withSpan = (span) => Array.from({ length: origin.length }, (_, i) => (i === index ? span : this.state.spans?.[i] ?? null));

        const move = (moveEvent) => {
            if (mode === null) {
                // Up or down moves the line, sideways stretches it: decided once the pointer has gone a few pixels.
                const dx = moveEvent.clientX - event.clientX;
                const dy = moveEvent.clientY - event.clientY;
                if (Math.hypot(dx, dy) < 4) return;
                mode = Math.abs(dx) > Math.abs(dy) ? (stretchAll ? 'all-x' : 'x') : 'move';
            }

            if (mode === 'all-x') {
                // The same end of every line, moved by how far this grip went (each kept its own length).
                const box = bounds();
                const dx = (moveEvent.clientX - event.clientX) / Math.max(1, box.width);
                stretchedAll = spans0.map((span) => (isEnd
                    ? { l: span.l, r: Math.min(1, Math.max(span.l + MIN_SPAN, span.r + dx)) }
                    : { l: Math.max(0, Math.min(span.r - MIN_SPAN, span.l + dx)), r: span.r }));
                this.render({ spans: stretchedAll }, moving);
                return;
            }

            if (mode === 'move') {
                const { y, height } = pageY(moveEvent.clientY);
                // Free by default: the line stays exactly where it is let go. Alt: snap onto a printed line.
                const printed = moveEvent.altKey ? this.printedLines()?.horizontal : null;
                const snap = (value) => (printed ? nearestLine(value, printed, SNAP_PIXELS / height) ?? value : value);

                current = together
                    ? shiftRuledYs(origin, snap(origin[index] + y - startY) - origin[index])
                    : origin.map((value, i) => (i === index ? clampRuledY(origin, index, snap(y)) : value));
                this.render({ rows: current }, moving);
                return;
            }

            const box = bounds();
            const px = Math.min(1, Math.max(0, (moveEvent.clientX - box.left) / Math.max(1, box.width)));
            const py = Math.min(1, Math.max(0, (moveEvent.clientY - box.top) / Math.max(1, box.height)));
            const fixedX = isEnd ? span0.l : span0.r;
            const endX = isEnd ? Math.max(fixedX + MIN_SPAN, px) : Math.min(fixedX - MIN_SPAN, px);
            const span = isEnd ? { l: span0.l, r: endX } : { l: endX, r: span0.r };

            if (mode === 'x') {
                stretched = { span, y: origin[index], tilt: Math.round((angle0 - table) * 10) / 10 };
                this.render({ spans: withSpan(span) }, moving);
                return;
            }

            // Free: the other end stays where it is; the line turns about it to reach the pointer.
            const aspect = this.state.aspect;
            const fixedY = rowLineY(origin[index], fixedX, angle0, aspect);
            const rise = (py - fixedY) / ((endX - fixedX) * aspect);
            const total = Math.max(-MAX_LINE_TILT, Math.min(MAX_LINE_TILT, Math.round(Math.atan(rise) * 1800 / Math.PI) / 10));
            const y = Math.min(1, Math.max(0, fixedY - Math.tan(total * Math.PI / 180) * (fixedX - 0.5) * aspect));
            stretched = { span, y, tilt: Math.round((total - table) * 10) / 10 };
            this.render({
                rows: origin.map((value, i) => (i === index ? y : value)),
                spans: withSpan(span),
                tilts: Array.from({ length: origin.length }, (_, i) => (i === index ? stretched.tilt : Number(this.state.tilts?.[i]) || 0)),
            }, moving);
        };

        const end = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', end);
            window.removeEventListener('pointercancel', end);

            if (stretchedAll && mode === 'all-x') {
                this.onStretchAll(stretchedAll);
            } else if (stretched && (mode === 'x' || mode === 'free')) {
                this.onStretch(index, stretched);
            } else if (current.some((y, i) => Math.abs(y - origin[i]) > 1e-9)) {
                this.onMove(current, { index, together });
            } else {
                this.render(original);
            }
        };

        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', end);
        window.addEventListener('pointercancel', end);
    }
}

function gripOf(event) {
    return event.target instanceof Element ? event.target.closest('.row-line__grip') : null;
}

/** One stretch of a bent row line, between two of its squares (or its ends). */
function createPiece(extra = '') {
    const piece = document.createElement('div');
    piece.className = `row-line row-line__piece${extra ? ` ${extra}` : ''}`;
    const rule = document.createElement('span');
    rule.className = 'row-line__rule';
    piece.appendChild(rule);
    return piece;
}

/** Lay a drawn stretch from page point a to b (fractions) on its element; aspect = the page's width over its height. */
function placeSegment(node, a, b, aspect) {
    // In pixels the run is (b.x - a.x) * width and the rise (b.y - a.y) * height.
    const turn = Math.atan2(b.y - a.y, (b.x - a.x) * aspect) * 180 / Math.PI;
    const length = Math.hypot(b.x - a.x, (b.y - a.y) / aspect);
    node.style.top = `${a.y * 100}%`;
    node.style.left = `${a.x * 100}%`;
    node.style.width = `${length * 100}%`;
    node.style.transform = Math.abs(turn) > 1e-6 ? `rotate(${turn}deg)` : '';
}

/** One square on a row line (see nodesOf). */
function createHandle() {
    const handle = document.createElement('span');
    handle.className = 'row-line__bend';
    return handle;
}

/** What a square does, on hover. */
function handleTitle(handle) {
    const line = `Row line ${handle.index + 1}`;
    const keys = 'Click it, then the arrow keys nudge it (Shift: 10 px); Delete puts it back.';
    if (handle.point) {
        return `${line}, a point you added in column ${handle.refs[0][0] + 1}: drag it anywhere in the column to curve the line there. `
            + 'Double-click it to take it away. Click it, then the arrow keys nudge it (Shift: 10 px).';
    }
    const [column, side] = handle.refs[0];
    const where = handle.refs.length > 1
        ? `where columns ${column + 1} and ${handle.refs[1][0] + 1} meet`
        : (handle.end ? `its ${handle.end === 'l' ? 'left' : 'right'} end` : `column ${column + 1}'s ${side ? 'right' : 'left'} edge`);
    const slide = handle.end ? 'drag up or down to move the line here' : 'drag it up or down, or sideways inside its column, to move the line here';
    return `${line}, ${where}: ${slide} (Shift+drag: here on every line). ${keys} `
        + (handle.end ? '' : '←/→ slides it. ')
        + 'Double-click the line inside a column to add a point there.';
}

/** Set the bends `refs` (see nodesOf) of one line's [left, right, points] per column to `value`. */
function setRefs(line, refs, value) {
    refs.forEach(([column, slot, k]) => {
        if (slot === 2) {
            if (line[column]?.[2]?.[k]) line[column][2][k][1] = value;
        } else if (line[column]) {
            line[column][slot] = value;
        }
    });
}

const clampTo = (value, { low, high }) => Math.min(high, Math.max(low, value));

/** One line's bends [left, right, points, [left, right] sideways] per column, copied. */
const copyLine = (own) => own.map(([l, r, points, edge]) => [l, r, points.map((point) => [...point]), [...(edge ?? [0, 0])]]);

/** Set the sideways shift of the column edges in `refs` ([column, 0 | 1]) of one line to `value`. */
function setEdgeRefs(line, refs, value) {
    refs.forEach(([column, slot]) => {
        if (slot === 2 || !line[column]) return;
        line[column][3] = line[column][3] ?? [0, 0];
        line[column][3][slot] = value;
    });
}

/** y at x along the points (xs rising), held level past either end. */
function interpolate(x, xs, ys) {
    if (x <= xs[0]) return ys[0];
    for (let k = 1; k < xs.length; k += 1) {
        if (x <= xs[k]) {
            const run = xs[k] - xs[k - 1];
            return run > 0 ? ys[k - 1] + (ys[k] - ys[k - 1]) * (x - xs[k - 1]) / run : ys[k];
        }
    }
    return ys[ys.length - 1];
}

function createRow() {
    const row = document.createElement('div');
    row.className = 'row-line';
    const rule = document.createElement('span');
    rule.className = 'row-line__rule';
    row.appendChild(rule);
    ['start', 'end'].forEach((end) => {
        const grip = document.createElement('span');
        grip.className = `row-line__grip is-${end}`;
        row.appendChild(grip);
    });
    return row;
}
