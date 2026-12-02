import assert from 'node:assert/strict';
import test from 'node:test';

import { cellProblem, registryColumnType, ReviewTable, rowDateWarning } from '../../resources/js/review-table.js';
import { toIsoDate } from '../../resources/js/value-types.js';

// The checks a register's table makes on its rows (see App\Support\RegistryFields):
// years read against the registration, sensible ranges, sex from a list, and
// warnings when a row's dates disagree.

const endOf1957 = new Date(Date.UTC(1957, 11, 31));

/** A table of one register row: `fields` [{ field, kind, ... }], `values` one per field. */
function registerTable(fields, values) {
    const table = new ReviewTable({
        container: { addEventListener() {}, querySelectorAll: () => [] },
        valueOf: (cell) => cell.refs.map((index) => values[index]).join(' '),
        onChange: () => {},
    });
    table.model = {
        columns: fields.map((field, index) => ({ key: `c${index}`, header: field.key, field: field.key, type: registryColumnType(field) })),
        rows: [{ id: 'person-1', label: '06', cells: Object.fromEntries(fields.map((_, index) => [`c${index}`, { refs: [index] }])) }],
    };
    return table;
}

test('a two-digit year after the registration year is not moved back a century', () => {
    assert.equal(toIsoDate('2-18-58', endOf1957, { noCenturyBack: true }), null);
    assert.equal(toIsoDate('2-18-57', endOf1957, { noCenturyBack: true }), '1957-02-18');
    assert.equal(toIsoDate('7-15-25', endOf1957, { noCenturyBack: true }), '1925-07-15');
    // As before without the option (today's year, or a caller that wants it).
    assert.equal(toIsoDate('2-18-58', endOf1957), '1858-02-18');
});

test('the table flags 2-18-58 on a 1957 entry instead of saving 1858-02-18', () => {
    const table = registerTable([
        { key: 'name', kind: 'text', required: true },
        { key: 'date_of_birth', kind: 'date' },
        { key: 'date_of_reg', kind: 'date' },
    ], ['A Child', '2-18-58', '3-1-57']);

    const [row] = table.fieldRows();
    // Kept as written, never 1858: the server refuses it with its row too.
    assert.equal(row.values.date_of_birth, '2-18-58');
    assert.equal(row.values.date_of_reg, '1957-03-01');

    const issue = table.firstFieldIssue();
    assert.equal(issue.column, 1);
    assert.match(issue.message, /^Row 06, date_of_birth: Read as "2-18-58": 1958 is after this entry's registration \(1957\)/);

    // Written in full, the reviewer's year is taken as it is.
    const fixed = registerTable([
        { key: 'name', kind: 'text', required: true },
        { key: 'date_of_birth', kind: 'date' },
        { key: 'date_of_reg', kind: 'date' },
    ], ['A Child', '1957-02-18', '3-1-57']);
    assert.equal(fixed.firstFieldIssue(), null);
});

test('ages and counts must be in their range', () => {
    const mother = registryColumnType({ key: 'mother_age', kind: 'integer', min: 10, max: 120 });
    assert.equal(cellProblem('27', mother), null);
    assert.equal(cellProblem('2', mother).message, 'Between 10 and 120');
    assert.equal(cellProblem('70000', mother).kind, 'invalid');
    const months = registryColumnType({ key: 'age_months', kind: 'integer', min: 0, max: 11 });
    assert.equal(cellProblem('0', months), null);
    assert.equal(cellProblem('12', months).kind, 'invalid');
    // A field without a range: any digits, as before.
    assert.equal(cellProblem('70000', registryColumnType({ key: 'book_no', kind: 'integer' })), null);
});

test('sex is one of the list: read as Male or m it is saved as MALE, a misread is flagged', () => {
    const sex = registryColumnType({ key: 'sex', kind: 'choice', options: ['MALE', 'FEMALE'] });
    assert.equal(sex.input, 'select');
    ['Male', 'M', 'female', 'F.', 'MALE'].forEach((value) => assert.equal(cellProblem(value, sex), null, value));
    ['Malo', 'Lourla'].forEach((value) => assert.equal(cellProblem(value, sex).kind, 'invalid', value));

    const table = registerTable([{ key: 'name', kind: 'text', required: true }, { key: 'sex', kind: 'choice', options: ['MALE', 'FEMALE'] }], ['A Child', 'Female']);
    assert.equal(table.fieldRows()[0].values.sex, 'FEMALE');
    assert.equal(registerTable([{ key: 'sex', kind: 'choice', options: ['MALE', 'FEMALE'] }], ['Malo']).firstFieldIssue().message,
        'Row 06, sex: One of: MALE, FEMALE.');
});

test('a row registered before its birth, or with late registration not matching its dates, is warned about', () => {
    const birth = { event: 'date_of_birth', eventIso: '1957-02-18', late: 'false' };
    assert.match(rowDateWarning({ ...birth, regIso: '1957-02-10' }, 'date_of_reg'), /^Registered before the birth \(1957-02-18\)/);
    assert.equal(rowDateWarning({ ...birth, regIso: '1957-02-10' }, 'late_registration'), null);
    assert.equal(rowDateWarning({ ...birth, regIso: '1957-03-01' }, 'late_registration'), null);
    assert.equal(
        rowDateWarning({ ...birth, regIso: '1957-04-23' }, 'late_registration'),
        'Registered 64 days after the birth: late registration is usually true after 30 days.',
    );
    assert.match(rowDateWarning({ ...birth, regIso: '1957-03-01', late: 'true' }, 'late_registration'), /usually false within 30 days/);
    // Marriages are late after 15 days.
    assert.match(rowDateWarning({ event: 'date_of_marriage', eventIso: '1957-02-01', regIso: '1957-02-20', late: 'false' }, 'late_registration'),
        /19 days after the marriage: late registration is usually true after 15 days/);
    // A date missing: nothing to compare.
    assert.equal(rowDateWarning({ ...birth, regIso: null }, 'date_of_reg'), null);
});

test('a death register compares the registration with the death, not the person\'s birth', () => {
    const table = registerTable([
        { key: 'date_of_death', kind: 'date' },
        { key: 'date_of_reg', kind: 'date' },
        { key: 'date_of_birth', kind: 'date' },
        { key: 'late_registration', kind: 'boolean', manual: true, options: ['true', 'false'] },
    ], ['3-2-57', '3-5-57', '1-1-1890', 'false']);
    const reg = table.cell(0, 1);
    const late = table.cell(0, 3);
    assert.equal(table._dateWarning(reg, 0), null);
    assert.equal(table._dateWarning(late, 0), null);
    // Registered before the death: said on the registration date only.
    const early = registerTable([
        { key: 'date_of_death', kind: 'date' },
        { key: 'date_of_reg', kind: 'date' },
    ], ['3-9-57', '3-5-57']);
    assert.match(early._dateWarning(early.cell(0, 1), 0), /^Registered before the death \(1957-03-09\)/);
    // A warning never stops the save.
    assert.equal(early.firstFieldIssue(), null);
});
