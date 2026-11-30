import assert from 'node:assert/strict';
import test from 'node:test';

import {
    alongPolyline,
    cornerOutline,
    cornersInOrder,
    outlineGrid,
    outlineSides,
    rulesBetween,
    suggestedColumns,
    suggestedRows,
} from '../../resources/js/corner-picker.js';

const square = [[0.1, 0.2], [0.9, 0.2], [0.9, 0.8], [0.1, 0.8]];

test('corners clicked in any order come back in table order', () => {
    const clicked = [[0.9, 0.8], [0.1, 0.2], [0.1, 0.8], [0.9, 0.2]];
    assert.deepEqual(cornersInOrder(clicked), square);
    // Fewer than four: as clicked.
    assert.deepEqual(cornersInOrder(clicked.slice(0, 2)), clicked.slice(0, 2));
});

test('an extra dot joins the side it is nearest, in order along it', () => {
    const sides = outlineSides(square, [[0.7, 0.24], [0.3, 0.22], [0.92, 0.5]]);
    assert.deepEqual(sides[0], [[0.1, 0.2], [0.3, 0.22], [0.7, 0.24], [0.9, 0.2]]);
    assert.deepEqual(sides[1], [[0.9, 0.2], [0.92, 0.5], [0.9, 0.8]]);
    assert.deepEqual(sides[2], [[0.9, 0.8], [0.1, 0.8]]);
    // The outline goes round once through every dot.
    assert.deepEqual(cornerOutline(square, [[0.5, 0.25]]),
        [[0.1, 0.2], [0.5, 0.25], [0.9, 0.2], [0.9, 0.8], [0.1, 0.8]]);
    assert.deepEqual(cornerOutline(square, []), square);
});

test('a point along a polyline is measured by its length', () => {
    const line = [[0, 0], [1, 0], [1, 1]];
    assert.deepEqual(alongPolyline(line, 0), [0, 0]);
    assert.deepEqual(alongPolyline(line, 0.5), [1, 0]);
    assert.deepEqual(alongPolyline(line, 0.75), [1, 0.5]);
    assert.deepEqual(alongPolyline(line, 1), [1, 1]);
});

test('the grid inside the outline has its row lines and column edges on the outline', () => {
    const lines = outlineGrid(square, [], 3, [0, 0.5, 1]);
    // 4 row lines, then 3 edges.
    assert.equal(lines.length, 7);
    const close = (a, b) => assert.ok(Math.abs(a - b) < 1e-9, `${a} != ${b}`);
    close(lines[0][0].y, 0.2);
    close(lines[1][12].y, 0.4);
    close(lines[3][24].y, 0.8);
    close(lines[5][0].x, 0.5);
    close(lines[6][24].x, 0.9);
    assert.equal(outlineGrid(square.slice(0, 3), [], 3, [0, 1]), null);
});

test('a dot pulled down bends the top row line through it', () => {
    const lines = outlineGrid(square, [[0.5, 0.3]], 2, [0, 1]);
    const middle = lines[0][12];
    assert.ok(Math.abs(middle.x - 0.5) < 1e-9);
    assert.ok(Math.abs(middle.y - 0.3) < 1e-9);
    // The last row line keeps to the straight bottom.
    assert.ok(Math.abs(lines[2][12].y - 0.8) < 1e-9);
});

test('printed rules between the corners suggest the rows and columns', () => {
    // 4 rules inside (one found twice): 5 rows; the outline's own lines are not counted.
    assert.equal(suggestedRows([0.2, 0.32, 0.44, 0.441, 0.56, 0.68, 0.8], square), 5);
    assert.equal(suggestedRows([], square), null);
    assert.equal(suggestedColumns([0.1, 0.3, 0.5, 0.7, 0.9], square), 4);
    assert.equal(suggestedColumns(undefined, square), null);
    assert.equal(rulesBetween([0.5], 0.6, 0.4, 0.01), 0);
});
