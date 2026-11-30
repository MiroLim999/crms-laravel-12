import assert from 'node:assert/strict';
import test from 'node:test';

import { boxCorners, gridPath } from '../../resources/js/snap-wave.js';

const column = { kind: 'column', x: 0.1, y: 0.2, w: 0.3, h: 0.5 };

test('a straight marker keeps its corners', () => {
    assert.deepEqual(
        boxCorners({ x: 0.25, y: 0.25, w: 0.5, h: 0.5 }, 100, 200),
        [[25, 50], [75, 50], [75, 150], [25, 150]],
    );
});

test('a turned marker turns about its centre, in pixels', () => {
    const corners = boxCorners({ x: 0.4, y: 0.4, w: 0.2, h: 0.2, angle: 90 }, 100, 200);
    const expected = [[70, 90], [70, 110], [30, 110], [30, 90]];
    corners.forEach(([x, y], index) => {
        assert.ok(Math.abs(x - expected[index][0]) < 1e-9);
        assert.ok(Math.abs(y - expected[index][1]) < 1e-9);
    });
});

test('a row line follows its bends and a column gives its two sides', () => {
    const lines = [[{ x: 0.1, y: 0.2 }, { x: 0.2, y: 0.21 }, { x: 0.4, y: 0.2 }]];
    assert.equal(
        gridPath({ lines, boxes: [column] }, 1000, 100),
        'M100 20L200 21L400 20M100 20L100 70M400 20L400 70',
    );
});

test('without row lines, a column is its whole frame, as a field is', () => {
    const frame = 'M100 20L400 20L400 70L100 70Z';
    assert.equal(gridPath({ boxes: [column] }, 1000, 100), frame);
    assert.equal(gridPath({ boxes: [{ ...column, kind: undefined }] }, 1000, 100), frame);
    assert.equal(gridPath({}, 1000, 100), '');
});
