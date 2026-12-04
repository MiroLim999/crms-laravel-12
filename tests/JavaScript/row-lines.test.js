import assert from 'node:assert/strict';
import test from 'node:test';

import { effectiveEdgeShifts, fitBends, rowLinePaths } from '../../resources/js/ledger-grid.js';

/**
 * The row-line layer (row-lines.js) on a page that is only as much of a browser as it uses:
 * elements that keep their classes, children and style, and a window whose pointer listeners
 * the tests fire by hand. The overlay is 1000 x 600 px at the top left of the screen.
 */
class FakeNode {
    constructor(tag) {
        this.tag = tag;
        this.children = [];
        this.style = {};
        this.dataset = {};
        this.parent = null;
        this.title = '';
        this.classes = new Set();
    }

    set className(value) { this.classes = new Set(String(value).split(/\s+/).filter(Boolean)); }

    get className() { return [...this.classes].join(' '); }

    get classList() {
        const classes = this.classes;
        return {
            add: (name) => classes.add(name),
            remove: (name) => classes.delete(name),
            contains: (name) => classes.has(name),
            toggle: (name, force) => {
                const on = force === undefined ? !classes.has(name) : Boolean(force);
                if (on) classes.add(name); else classes.delete(name);
                return on;
            },
        };
    }

    get lastElementChild() { return this.children[this.children.length - 1] ?? null; }

    appendChild(child) { child.parent = this; this.children.push(child); return child; }

    remove() { if (this.parent) this.parent.children = this.parent.children.filter((child) => child !== this); }

    setAttribute() {}

    addEventListener() {}

    getBoundingClientRect() { return { left: 0, top: 0, width: 1000, height: 600, right: 1000, bottom: 600 }; }

    closest(selector) { return selector.startsWith('.') && this.classes.has(selector.slice(1)) ? this : null; }

    querySelectorAll(selector) {
        const name = selector.slice(1);
        const found = [];
        const walk = (node) => node.children.forEach((child) => {
            if (child.classes.has(name)) found.push(child);
            walk(child);
        });
        walk(this);
        return found;
    }
}

const windowListeners = new Map();
globalThis.Element = FakeNode;
globalThis.document = { createElement: (tag) => new FakeNode(tag) };
globalThis.window = {
    addEventListener: (type, handler) => windowListeners.set(type, handler),
    removeEventListener: (type) => windowListeners.delete(type),
};

const { RowLineLayer } = await import('../../resources/js/row-lines.js');

const COLUMNS = [{ l: 0.1, r: 0.4 }, { l: 0.4, r: 0.7 }, { l: 0.7, r: 0.9 }];
const ROWS = [0.2, 0.5, 0.8];

/** A layer on a 1000 x 600 page, whose bends follow what its squares report (as the workspace does). */
function setup({ bends = null, columns = COLUMNS } = {}) {
    const overlay = new FakeNode('div');
    const state = { bends: fitBends(bends, ROWS.length, columns.length) };
    const layer = new RowLineLayer({
        overlay,
        bendable: true,
        stretchable: true,
        onBendAll: (next) => {
            state.bends = fitBends(next, ROWS.length, columns.length);
            layer.render({ bends: state.bends });
        },
    });
    layer.render({ rows: ROWS, left: 0.1, right: 0.9, selected: 1, columns, bends: state.bends, aspect: 1000 / 600 });
    return { layer, overlay, state };
}

const squares = (layer, line = 1) => [...layer.handles.children].filter((node) => node.dataset.index === String(line));
const square = (layer, key, line = 1) => squares(layer, line).find((node) => node.dataset.key === key);
const at = (node) => ({ x: parseFloat(node.style.left) * 10, y: parseFloat(node.style.top) * 6 });

/** Press on a square, move the pointer through `to` (pixels), let go. */
function drag(layer, node, to, { shiftKey = false } = {}) {
    const from = at(node);
    layer.bend({
        target: node, button: 0, clientX: from.x, clientY: from.y, shiftKey,
        preventDefault() {}, stopPropagation() {},
    });
    const move = windowListeners.get('pointermove');
    const up = windowListeners.get('pointerup');
    to.forEach(([x, y]) => move({ clientX: x, clientY: y }));
    up();
}

test('a joint square slides sideways inside its columns: both columns follow, and it stops short of its neighbours', () => {
    const { layer, state } = setup();
    const joint = square(layer, '0r+1l');
    assert.ok(joint);
    const { x, y } = at(joint);

    // 60 px right and 20 px down: both columns' edges at that joint move, and the line goes down.
    drag(layer, joint, [[x + 30, y + 10], [x + 60, y + 20]]);
    assert.equal(state.bends[1][0][3][1], 0.06);
    assert.equal(state.bends[1][1][3][0], 0.06);
    assert.ok(Math.abs(state.bends[1][0][1] - 20 / 600) < 1e-4);
    // Only that line: the others stay straight.
    assert.equal(state.bends[0], null);
    assert.equal(state.bends[2], null);

    // Far right: 10 px short of the next square (the one at x = 0.7, i.e. 700 px).
    drag(layer, square(layer, '0r+1l'), [[x + 500, y]]);
    assert.ok(Math.abs(state.bends[1][0][3][1] - 0.29) < 1e-4);
    // Far left: 10 px past the column's own left edge (the square at 100 px).
    drag(layer, square(layer, '0r+1l'), [[x - 900, y]]);
    assert.ok(Math.abs(state.bends[1][0][3][1] - -0.29) < 1e-4);
});

test('a joint cannot pass a point added inside its column', () => {
    const { layer, state } = setup({ bends: [null, [[0, 0, [[0.5, 0]]], [0, 0], [0, 0]], null] });
    // The point is at 0.1 + 0.5 * 0.3 = 0.25.
    const joint = square(layer, '0r+1l');
    const { x, y } = at(joint);
    drag(layer, joint, [[x - 900, y]]);
    assert.ok(Math.abs(state.bends[1][0][3][1] - (0.25 + 0.01 - 0.4)) < 1e-4);
});

test('the table’s own outer edges move up or down only', () => {
    const { layer, state } = setup();
    const outer = square(layer, '0l');
    const { x, y } = at(outer);
    drag(layer, outer, [[x + 80, y]]);
    assert.equal(state.bends[1], null);
    drag(layer, outer, [[x + 80, y + 12]]);
    assert.equal(state.bends[1][0][3], undefined);
    assert.ok(Math.abs(state.bends[1][0][0] - 12 / 600) < 1e-4);
});

test('Shift+drag slides that joint on every line that has it', () => {
    const { layer, state } = setup();
    const joint = square(layer, '0r+1l');
    const { x, y } = at(joint);
    drag(layer, joint, [[x + 40, y]], { shiftKey: true });
    state.bends.forEach((bend) => {
        assert.equal(bend[0][3][1], 0.04);
        assert.equal(bend[1][3][0], 0.04);
    });
});

test('an added point cannot be dragged past a column edge that has moved in, so it never drops out of sight', () => {
    // The joint was slid 0.1 to the left: column 1 now ends at 0.3. A point sits at 0.1 + 0.4 * 0.3 = 0.22.
    const bends = [null, [[0, 0, [[0.4, 0]], [0, -0.1]], [0, 0, [], [-0.1, 0]], [0, 0]], null];
    const { layer, state } = setup({ bends });
    const point = square(layer, '0p0');
    assert.ok(point);
    const { x, y } = at(point);

    drag(layer, point, [[x + 400, y]]);

    // It stops 10 px short of the edge (0.3 - 0.01 = 0.29), still drawn, still on the line.
    const after = square(layer, '0p0');
    assert.ok(after, 'the point is still shown');
    assert.ok(at(after).x <= 290 + 0.5, `the point is at ${at(after).x}`);
    assert.ok(Math.abs(state.bends[1][0][2][0][0] - (0.29 - 0.1) / 0.3) < 1e-3);
});

test('shifts too big for a column narrowed since are brought back: the line never runs backwards', () => {
    // The joint was slid 0.2 to the right; then column 2 (0.4 to 0.7) was narrowed to 0.1 wide.
    const bends = [null, [[0, 0, [], [0, 0.2]], [0, 0, [], [0.2, 0]], [0, 0]], null];
    const narrow = [{ x: 0.1, w: 0.3 }, { x: 0.4, w: 0.1 }, { x: 0.5, w: 0.4 }];

    const xs = rowLinePaths(ROWS, narrow, { bends })[1].map(([x]) => x);
    assert.deepEqual(xs, [...xs].sort((a, b) => a - b));

    // And the same on screen.
    const { layer } = setup({ bends, columns: [{ l: 0.1, r: 0.4 }, { l: 0.4, r: 0.5 }, { l: 0.5, r: 0.9 }] });
    const run = layer.paths[1].xs;
    assert.deepEqual(run, [...run].sort((a, b) => a - b));
});

test('arrow keys slide a picked square sideways; one that cannot slide is left to the page', () => {
    const { layer, state } = setup();
    const joint = square(layer, '0r+1l');
    // A click without a drag picks it.
    drag(layer, joint, []);
    assert.equal(layer.hasPicked, true);
    assert.equal(layer.nudgePickedSideways(3), true);
    assert.equal(layer.nudgePickedSideways(10), true);
    assert.ok(Math.abs(state.bends[1][0][3][1] - 0.013) < 1e-6);
    // Delete puts it back on the straight line, edge shift included.
    assert.equal(layer.removePicked(), true);
    assert.equal(state.bends[1], null);

    const outer = square(layer, '0l');
    drag(layer, outer, []);
    assert.equal(layer.nudgePickedSideways(5), false);
});

test('a column edge moved sideways is drawn through the squares; none is drawn when nothing moved', () => {
    const { layer } = setup();
    assert.equal(layer.edgeLines.children.length, 0);

    const moved = setup({ bends: [null, [[0, 0, [], [0, 0.05]], [0, 0, [], [0.05, 0]], [0, 0]], null] });
    // Columns 1 and 2 meet there: one edge, drawn once, as one stretch per pair of lines it crosses (3 lines: 2).
    // The straight lines above and below it count too, as the edge runs through all of them.
    assert.equal(moved.layer.edgeLines.children.length, 2);
    assert.ok(moved.layer.edgeLines.children.every((node) => node.classes.has('row-line__edge')));
});

test('effectiveEdgeShifts keeps every edge between its neighbours', () => {
    const order = [{ l: 0.1, r: 0.4 }, { l: 0.4, r: 0.7 }, { l: 0.7, r: 0.9 }];
    const span = { l: 0.1, r: 0.9 };
    const settle = (map) => effectiveEdgeShifts(order, (c, side) => map[`${c}${side}`] ?? 0, span);

    // Nothing moved: nothing.
    assert.deepEqual(settle({}), [[0, 0], [0, 0], [0, 0]]);
    // A table's outer edges move too when the data says so (a column placed at its end).
    assert.deepEqual(settle({ '00': 0.05, '21': -0.05 }), [[0.05, 0], [0, 0], [0, -0.05]]);
    // A joint slid a little keeps its shift, on both columns.
    assert.deepEqual(settle({ '01': 0.05, '10': 0.05 }), [[0, 0.05], [0.05, 0], [0, 0]]);
    // Far past column 2's own right edge (0.7): held 0.004 short of it, still one edge for both columns.
    const held = settle({ '01': 0.5, '10': 0.5 });
    assert.ok(Math.abs(held[0][1] - (0.7 - 0.004 - 0.4)) < 1e-9);
    assert.equal(held[0][1], held[1][0]);
    // The edges nobody moved stay where their columns have them.
    assert.equal(held[1][1], 0);
    assert.equal(held[2][0], 0);
    // A line that stops short of the table's edge does not move that edge.
    assert.deepEqual(effectiveEdgeShifts(order, () => 0.05, { l: 0.4, r: 0.9 })[0], [0, 0]);
});
