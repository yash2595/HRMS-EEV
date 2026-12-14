function partsAt(date, timeZone, includeTime = false) {
  const options = {
    timeZone,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    ...(includeTime ? { hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' } : {}),
  };
  const values = Object.fromEntries(new Intl.DateTimeFormat('en-CA', options)
    .formatToParts(date)
    .filter(({ type }) => type !== 'literal')
    .map(({ type, value }) => [type, Number(value)]));
  return values;
}

function utcAtLocalMidnight(year, month, day, timeZone) {
  const targetUtc = Date.UTC(year, month - 1, day);
  let candidateUtc = targetUtc;

  for (let attempt = 0; attempt < 4; attempt += 1) {
    const local = partsAt(new Date(candidateUtc), timeZone, true);
    const representedUtc = Date.UTC(local.year, local.month - 1, local.day, local.hour, local.minute, local.second);
    const adjustment = targetUtc - representedUtc;
    candidateUtc += adjustment;
    if (adjustment === 0) break;
  }

  return new Date(candidateUtc).toISOString();
}

// Company business timezone until the server supplies its configured zone
// on heartbeat. Never default to the employee machine's system timezone:
// a laptop set to another zone would shift "today" totals (2026-12-14).
const DEFAULT_BUSINESS_TIME_ZONE = 'Asia/Kolkata';

function businessDayBounds(now = new Date(), timeZone = DEFAULT_BUSINESS_TIME_ZONE) {
  const date = now instanceof Date ? now : new Date(now);
  if (!Number.isFinite(date.getTime())) throw new TypeError('A valid business-day date is required.');
  const current = partsAt(date, timeZone);
  const nextDate = new Date(Date.UTC(current.year, current.month - 1, current.day + 1));
  const next = { year: nextDate.getUTCFullYear(), month: nextDate.getUTCMonth() + 1, day: nextDate.getUTCDate() };
  const startUtc = utcAtLocalMidnight(current.year, current.month, current.day, timeZone);
  const endUtc = utcAtLocalMidnight(next.year, next.month, next.day, timeZone);
  return { startUtc, endUtc };
}

module.exports = { DEFAULT_BUSINESS_TIME_ZONE, businessDayBounds };
