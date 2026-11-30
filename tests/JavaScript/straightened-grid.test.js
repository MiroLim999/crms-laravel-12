import assert from 'node:assert/strict';
import test from 'node:test';

import { gridTilt, rowLinePaths, straightenedGrid } from '../../resources/js/ledger-grid.js';

// A page 1000 x 1400 px, its table turned 1.2° clockwise (as Snap leaves a scan
// turned a little), straightened by the server into a page grown to fit.
const FROM = [1000, 1400];
const DEGREES = 1.2;
const radians = DEGREES * Math.PI / 180;
const TO = [
    Math.ceil(FROM[0] * Math.cos(radians) + FROM[1] * Math.sin(radians)),
    Math.ceil(FROM[0] * Math.sin(radians) + FROM[1] * Math.cos(radians)),
];

/** line_markers._straightened_point, in pixels. */
function straightened([x, y]) {
    const dx = x - FROM[0] / 2;
    const dy = y - FROM[1] / 2;
    return [TO[0] / 2 + dx * Math.cos(radians) + dy * Math.sin(radians),
        TO[1] / 2 - dx * Math.sin(radians) + dy * Math.cos(radians)];
}

const columns = [0.1, 0.35, 0.6].map((x, index) => ({
    name: `C${index + 1}`, kind: 'column', x, y: 0.2, w: 0.25, h: 0.6, angle: DEGREES,
}));
const grid = {
    boxes: [...columns, { name: 'Book', x: 0.1, y: 0.05, w: 0.2, h: 0.03, angle: DEGREES }],
    rows: [0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8],
    tilts: [0, 0.3, 0, -0.2, 0, 0, 0.1],
    spans: [null, null, { l: 0.15, r: 0.8 }, null, null, null, null],
    // A curl: the right column's ends pulled down, a point inside the middle column,
    // and an edge moved sideways.
    bends: [
        null,
        [[0, 0.004], [0.004, 0.01], [0.01, 0.02]],
        [[0, 0.006, [], [0, 0.01]], [0.006, 0.012, [[0.5, 0.015]]], [0.012, 0.024]],
        null,
        [[0, 0.002], [0.002, 0.008], [0.008, 0.016]],
        null,
        [[0, 0.001], [0.001, 0.004], [0.004, 0.009]],
    ],
};

/** A drawn line's height (px) at x (px), between its points. */
function heightAt(path, x) {
    for (let k = 1; k < path.length; k += 1) {
        const [x0, y0] = path[k - 1];
        const [x1, y1] = path[k];
        if (x >= x0 - 1e-9 && x <= x1 + 1e-9) return x1 === x0 ? y0 : y0 + (y1 - y0) * (x - x0) / (x1 - x0);
    }
    return null;
}

test('a bent grid moved onto its straightened page draws the same lines there', () => {
    const before = rowLinePaths(grid.rows, columns, { ...grid, aspect: FROM[0] / FROM[1] });
    const after = straightenedGrid(grid, DEGREES, FROM, TO);
    const afterColumns = after.boxes.filter((box) => box.kind === 'column');
    const drawn = rowLinePaths(after.rows, afterColumns, { ...after, aspect: TO[0] / TO[1] });

    assert.equal(drawn.length, grid.rows.length);
    let worst = 0;
    before.forEach((path, index) => {
        const line = drawn[index].map(([x, y]) => [x * TO[0], y * TO[1]]);
        path.forEach(([x, y]) => {
            const [px, py] = straightened([x * FROM[0], y * FROM[1]]);
            const there = heightAt(line, px);
            if (there === null) return;
            worst = Math.max(worst, Math.abs(there - py));
        });
    });
    // Within a pixel everywhere (columns are drawn upright on the straightened page).
    assert.ok(worst < 1.0, `a line is ${worst.toFixed(2)} px off`);
});

test('the table stands upright, and every marker keeps its size in pixels', () => {
    const after = straightenedGrid(grid, DEGREES, FROM, TO);
    assert.equal(gridTilt(after.boxes.filter((box) => box.kind === 'column')), 0);
    after.boxes.forEach((box, index) => {
        const was = grid.boxes[index];
        assert.ok(Math.abs(box.w * TO[0] - was.w * FROM[0]) < 0.01);
        assert.ok(Math.abs(box.h * TO[1] - was.h * FROM[1]) < 0.01);
        assert.equal(box.angle, undefined);
        assert.equal(box.name, was.name);
        // Its centre where the page takes it.
        const [cx, cy] = straightened([(was.x + was.w / 2) * FROM[0], (was.y + was.h / 2) * FROM[1]]);
        assert.ok(Math.abs((box.x + box.w / 2) * TO[0] - cx) < 0.05);
        assert.ok(Math.abs((box.y + box.h / 2) * TO[1] - cy) < 0.05);
    });
    // Each line's own turn stays; a line's own ends go along; no line loses its bends.
    assert.deepEqual(after.tilts, grid.tilts);
    assert.ok(after.spans[2].l > 0.1 && after.spans[2].r < 0.85);
    assert.equal(after.spans[0], null);
    assert.equal(after.bends.length, grid.bends.length);
    assert.equal(after.bends[0], null);
    assert.deepEqual(after.bends[2][1][2].map(([t]) => t), [0.5]);
});
