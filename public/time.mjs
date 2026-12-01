// Resolve wall time in the account's IANA zone, independent of the device zone.
// Repeated DST times require an explicit choice; skipped times are rejected.
export function wallTime(epoch, zone) {
  if (epoch == null) return '';
  const parts = new Intl.DateTimeFormat('sv-SE', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(epoch * 1000));
  const p = Object.fromEntries(parts.map(x => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}
export function wallCandidates(value, zone) {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value)) return [];
  const nominal = Date.parse(value + ':00Z') / 1000;
  if (!Number.isFinite(nominal)) return [];
  const offsets = new Set();
  for (const delta of [-172800, -86400, 0, 86400, 172800]) {
    const probe = nominal + delta;
    const rendered = wallTime(probe, zone);
    offsets.add(Date.parse(rendered + ':00Z') / 1000 - probe);
  }
  return [...offsets].map(offset => nominal - offset).filter(t => wallTime(t, zone) === value).sort((a, b) => a - b);
}
