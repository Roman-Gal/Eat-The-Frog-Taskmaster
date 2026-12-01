import assert from 'node:assert/strict';
import { test } from 'node:test';
import { wallTime, wallCandidates } from '../public/time.mjs';
test('Warsaw spring DST skips 02:30', () => {
  assert.deepEqual(wallCandidates('2026-03-29T02:30', 'Europe/Warsaw'), []);
});
test('Warsaw autumn DST has two explicit UTC instants', () => {
  const times = wallCandidates('2026-10-25T02:30', 'Europe/Warsaw');
  assert.equal(times.length, 2);
  assert.equal(times[1] - times[0], 3600);
  assert.deepEqual(times.map(t => new Date(t * 1000).toISOString()), ['2026-10-25T00:30:00.000Z', '2026-10-25T01:30:00.000Z']);
});
test('deadline follows account timezone, not device timezone', () => {
  const [epoch] = wallCandidates('2026-12-01T10:15', 'Europe/Warsaw');
  assert.equal(wallTime(epoch, 'Europe/Warsaw'), '2026-12-01T10:15');
  assert.equal(wallTime(epoch, 'America/New_York'), '2026-12-01T04:15');
});
test('invalid wall dates do not silently normalize', () => {
  assert.deepEqual(wallCandidates('2026-02-30T10:00', 'Europe/Warsaw'), []);
});
