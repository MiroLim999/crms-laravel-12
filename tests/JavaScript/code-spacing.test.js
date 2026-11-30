import assert from 'node:assert/strict';
import test from 'node:test';

import { caretAfterDigits, formatCode } from '../../resources/js/code-spacing.js';

test('the code gets its space after three digits', () => {
    assert.equal(formatCode(''), '');
    assert.equal(formatCode('1'), '1');
    assert.equal(formatCode('123'), '123');
    assert.equal(formatCode('1234'), '123 4');
    assert.equal(formatCode('123456'), '123 456');
});

test('pasted codes are tidied: spaces, dashes and extra digits go', () => {
    assert.equal(formatCode('123 456'), '123 456');
    assert.equal(formatCode(' 12-34 56 '), '123 456');
    assert.equal(formatCode('1234567890'), '123 456');
    assert.equal(formatCode('abc'), '');
});

test('deleting back over the space does not get stuck', () => {
    // "123 4" -> backspace -> "123 " -> back to "123".
    assert.equal(formatCode('123 '), '123');
});

test('the caret stays after the same digit', () => {
    assert.equal(caretAfterDigits('123 456', 3), 3);
    assert.equal(caretAfterDigits('123 456', 4), 5);
    assert.equal(caretAfterDigits('123 456', 6), 7);
    assert.equal(caretAfterDigits('12', 2), 2);
});
