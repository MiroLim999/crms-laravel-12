import assert from 'node:assert/strict';
import test from 'node:test';

import { columnLines, edgeAt, placeColumn, placedNote } from '../../resources/js/column-place.js';
import { columnEdgePaths, columnsOnLines, refitBends, rowLinePaths } from '../../resources/js/ledger-grid.js';

const column = (name, x, w) => ({ name, x, y: 0.2, w, h: 0.6, kind: 'column' });
const ROWS = [0.2, 0.5, 0.8];
const near = (actual, expected, message) => assert.ok(Math.abs(actual - expected) < 1e-4, `${message ?? ''} ${actual} ~ ${expected}`);
const straight = (x) => [[x, 0.2], [x, 0.8]];
const extent = (boxes) => boxes.map((box) => ({ l: box.x, r: box.x + box.w })).sort((a, b) => a.l - b.l);

/** A line's height at x, along the points the scan is given. */
const heightAt = (path, x) => edgeAt(path.map(([px, py]) => [py, px]), x);

// One column bent: its middle joint pulled down on row line 1.
const BENT = [null, [[0, 0.02], [0.02, 0]], null];

test('refitBends keeps a line’s curve when a column is split in two', () => {
    const boxes = [column('a', 0.1, 0.4), column('b', 0.5, 0.4)];
    const after = [column('a', 0.1, 0.2), column('new', 0.3, 0.2), column('b', 0.5, 0.4)];
    const carried = refitBends(BENT, extent(boxes), extent(after));
    assert.equal(carried[0], null);

    const before = rowLinePaths(ROWS, boxes, { bends: BENT })[1];
    const now = rowLinePaths(ROWS, after, { bends: carried })[1];
    [0.1, 0.2, 0.3, 0.4, 0.5, 0.7, 0.9].forEach((x) => near(heightAt(now, x), heightAt(before, x), `at ${x}`));
});

test('refitBends keeps the curve where a column is deleted, and untouched columns exactly', () => {
    const boxes = [column('a', 0.1, 0.2), column('b', 0.3, 0.2), column('c', 0.5, 0.4)];
    const bends = [[[0, 0.01], [0.01, 0.03], [0.03, 0, [[0.5, 0.02]]]]];
    const carried = refitBends(bends, extent(boxes), extent([boxes[0], boxes[2]]));
    assert.deepEqual(carried[0][0].slice(0, 2), [0, 0.01]);
    assert.deepEqual(carried[0][1], [0.03, 0, [[0.5, 0.02]]]);
});

test('a column placed inside a wide one narrows it and sits where it was clicked', () => {
    const boxes = [column('sex', 0.1, 0.4), column('registry', 0.5, 0.2)];
    const placed = placeColumn({
        boxes, column: { name: 'book', kind: 'column', columnIndex: 2 },
        left: straight(0.35), right: straight(0.5), rows: ROWS,
    });
    assert.equal(placed.error, undefined);
    const added = placed.boxes[placed.index];
    near(added.x, 0.35);
    near(added.w, 0.15);
    near(placed.boxes[0].w, 0.25);
    assert.deepEqual(placed.boxes[1], boxes[1]);
    assert.deepEqual(placed.narrowed, ['sex']);
    // Straight lines: nothing is moved, so the scan finds the printed rules itself.
    assert.ok(placed.bends.every((bend) => bend === null));
});

test('a placed column’s bent line is what the scan cuts along, for both columns that share it', () => {
    const boxes = [column('sex', 0.1, 0.4), column('registry', 0.5, 0.2)];
    const left = [[0.35, 0.2], [0.37, 0.5], [0.35, 0.8]];
    const placed = placeColumn({
        boxes, column: { name: 'book', kind: 'column', columnIndex: 2 }, left, right: straight(0.5), rows: ROWS,
    });
    const columns = placed.boxes;
    const edges = columnEdgePaths(ROWS, columns, { bends: placed.bends });
    const [bookLeft, bookRight] = edges[placed.index];
    assert.deepEqual(bookLeft.map(([x]) => Math.round(x * 1000) / 1000), [0.35, 0.37, 0.35]);
    assert.equal(bookRight, null);
    // “sex” ends along the same line.
    assert.deepEqual(edges[0][1], bookLeft);
});

test('a column placed past the table’s end bends on its outer line too', () => {
    const boxes = [column('a', 0.1, 0.3), column('b', 0.4, 0.3)];
    const placed = placeColumn({
        boxes, column: { name: 'c', kind: 'column', columnIndex: 2 },
        left: straight(0.7), right: [[0.85, 0.2], [0.88, 0.5], [0.85, 0.8]], rows: ROWS,
    });
    const edges = columnEdgePaths(ROWS, placed.boxes, { bends: placed.bends });
    assert.deepEqual(edges[placed.index][1].map(([x]) => Math.round(x * 1000) / 1000), [0.85, 0.88, 0.85]);
    assert.equal(placed.narrowed.length, 0);
    // The row lines run on to the new column's edge.
    const path = rowLinePaths(ROWS, placed.boxes, { bends: placed.bends })[1];
    near(path[path.length - 1][0], 0.88);
});

test('a placed column keeps the curves the row lines already had', () => {
    const boxes = [column('a', 0.1, 0.4), column('b', 0.5, 0.4)];
    const placed = placeColumn({
        boxes, column: { name: 'new', kind: 'column', columnIndex: 2 },
        left: straight(0.3), right: straight(0.5), rows: ROWS, bends: BENT,
    });
    const before = rowLinePaths(ROWS, boxes, { bends: BENT })[1];
    const now = rowLinePaths(ROWS, placed.boxes, { bends: placed.bends })[1];
    [0.1, 0.3, 0.4, 0.5, 0.9].forEach((x) => near(heightAt(now, x), heightAt(before, x), `at ${x}`));
});

test('no column goes where one already is, nor between lines too close together', () => {
    const boxes = [column('a', 0.1, 0.4), column('b', 0.5, 0.2)];
    const place = (l, r) => placeColumn({ boxes, column: { name: 'n' }, left: straight(l), right: straight(r), rows: ROWS });
    assert.match(place(0.5, 0.7).error, /already a column there: “b”/);
    assert.match(place(0.3, 0.304).error, /too close/);
});

test('the two lines may be clicked in either order', () => {
    const boxes = [column('a', 0.1, 0.4)];
    const placed = placeColumn({ boxes, column: { name: 'n' }, left: straight(0.75), right: straight(0.55), rows: ROWS });
    near(placed.boxes[placed.index].x, 0.55);
    near(placed.boxes[placed.index].w, 0.2);
});

test('four clicks are four dots: no more are made, whatever order they came in', () => {
    const [left, right] = columnLines([[0.5, 0.8], [0.3, 0.2], [0.32, 0.8], [0.52, 0.2]]);
    assert.deepEqual(left, [[0.3, 0.2], [0.32, 0.8]]);
    assert.deepEqual(right, [[0.52, 0.2], [0.5, 0.8]]);
    assert.equal(columnLines([[0.3, 0.2], [0.5, 0.2], [0.5, 0.8]]), null);
});

test('a double-clicked dot joins the nearer of the two lines, and only that one', () => {
    const corners = [[0.3, 0.2], [0.5, 0.2], [0.5, 0.8], [0.3, 0.8]];
    const [left, right] = columnLines(corners, [[0.33, 0.5], [0.49, 0.4]]);
    assert.deepEqual(left, [[0.3, 0.2], [0.33, 0.5], [0.3, 0.8]]);
    assert.deepEqual(right, [[0.5, 0.2], [0.49, 0.4], [0.5, 0.8]]);
    // Near the top of a column it still bends a side, never the top.
    assert.equal(columnLines(corners, [[0.36, 0.21]])[0].length, 3);
});

const FIVE = [0.2, 0.3, 0.4, 0.5, 0.6, 0.7];
const between = (x, top, bottom) => [[x, top], [x, bottom]];
const tall = (name, x, w) => ({ name, x, y: 0.2, w, h: 0.5, kind: 'column' });

test('a column covers only the rows between its dots', () => {
    const boxes = [tall('a', 0.1, 0.2), tall('b', 0.5, 0.2)];
    // Clicked a little inside rows 2 and 4: through their writing, not on the lines.
    const placed = placeColumn({
        boxes, column: { name: 'n' }, left: between(0.3, 0.33, 0.57), right: between(0.5, 0.33, 0.57), rows: FIVE,
    });
    const added = placed.boxes[placed.index];
    near(added.y, 0.3);
    near(added.h, 0.3);
    assert.deepEqual(placed.rows, { from: 2, to: 4, total: 5 });
    assert.equal(placedNote(placed, 'n'), '“n” is read in rows 2 to 4 only. Ctrl+Z undoes it.');
});

test('corners at the table’s top and bottom cover every row, with nothing to say', () => {
    const placed = placeColumn({
        boxes: [tall('a', 0.1, 0.2)], column: { name: 'n' },
        left: between(0.4, 0.19, 0.71), right: between(0.55, 0.2, 0.7), rows: FIVE,
    });
    near(placed.boxes[placed.index].h, 0.5);
    assert.equal(placedNote(placed, 'n'), null);
});

test('corners that hold no row are refused', () => {
    const placed = placeColumn({
        boxes: [tall('a', 0.1, 0.2)], column: { name: 'n' },
        left: between(0.4, 0.02, 0.1), right: between(0.55, 0.02, 0.1), rows: FIVE,
    });
    assert.match(placed.error, /no row/);
});

test('a short column keeps its rows when the grid is tidied; a column moved off is brought back', () => {
    const short = { ...tall('n', 0.4, 0.1), y: 0.3, h: 0.2 };
    const boxes = [tall('a', 0.1, 0.2), short];
    const tidy = columnsOnLines(boxes, FIVE, [], 1, null, { always: true });
    assert.equal(tidy, boxes);
    // Its ends go onto the nearest row lines, not out to the table's.
    const [, nudged] = columnsOnLines([boxes[0], { ...short, y: 0.31 }], FIVE, [], 1, null, { always: true });
    near(nudged.y, 0.3);
    near(nudged.h, 0.2);
    // A full-height column dragged down is not a short one.
    const [moved] = columnsOnLines([{ ...tall('a', 0.1, 0.2), y: 0.45 }], FIVE, [], 1, null, { always: true });
    near(moved.y, 0.2);
    near(moved.h, 0.5);
});
