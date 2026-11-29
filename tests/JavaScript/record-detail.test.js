import assert from 'node:assert/strict';
import test from 'node:test';
import {
    clampRecordScanZoom,
    recordScanPanPosition,
    recordScanPickZoom,
    recordScanZoomFromWheel,
} from '../../resources/js/record-detail.js';

test('Ctrl-wheel scan zoom follows wheel direction and stays within limits', () => {
    assert.equal(recordScanZoomFromWheel(1.6, -100), 1.7);
    assert.equal(recordScanZoomFromWheel(1.6, 100), 1.5);
    assert.equal(recordScanZoomFromWheel(10, -100), 10);
    assert.equal(recordScanZoomFromWheel(1, 100), 1);
    assert.equal(clampRecordScanZoom(Number.NaN), 1);
});

test('a picked field opens as close as in the scan workspace, whose spread shows each page at half the width', () => {
    assert.equal(recordScanPickZoom(), 7);
    assert.equal(recordScanPickZoom(2), 3.5);
});

test('Ctrl-drag pans the scan opposite the pointer movement', () => {
    assert.deepEqual(recordScanPanPosition(300, 200, 40, -25), {
        left: 260,
        top: 225,
    });
    assert.deepEqual(recordScanPanPosition(10, 15, 50, 30), {
        left: 0,
        top: 0,
    });
});
