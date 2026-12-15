/**
 * Regression test for prototype#602: a DATETIME keeps its time of day.
 *
 * Run: test/run-regression.sh datetime-time
 *
 * 1. A spreadsheet cell with 2026-12-21 10:45 becomes the atom 2026-12-21T10:45:00Z, not midnight.
 * 2. The input field of a DATETIME shows the time of an atom, accepts a typed time,
 *    keeps the time when only the day is picked, and adds a value with its time once its panel closes.
 *    The browser runs in Europe/Amsterdam (UTC+1 in December), so a field that drops the zone shows.
 */
import { execSync } from 'node:child_process';
import { assert, baseUrl, buildFrontend, container, failureCount, loadPuppeteer } from '../../../spec-support/browser-spec.mjs';

async function call(method, path, body) {
  const resp = await fetch(`${baseUrl}/api/v1/resource/${path}`, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const text = await resp.text();
  let json = null;
  try {
    json = JSON.parse(text);
  } catch {
    json = null;
  }
  return { status: resp.status, json, text };
}

const oneLine = (s) => String(s).replace(/[\r\n]+/g, ' ');
const instant = (s) => (s ? new Date(s).toISOString() : s);
const asList = (v) => (Array.isArray(v) ? v : v == null ? [] : [v]);
const meeting = async (id) => (await call('GET', `Meeting/${id}/Meeting`)).json ?? {};

console.log('▶ The spreadsheet import');
const xlsx = '/tmp/datetime-time.xlsx';
execSync(`docker exec ${container} php /var/www/test/projects/datetime-time/e2e/make-fixture.php ${xlsx}`, { stdio: 'inherit' });
const upload = execSync(
  `docker exec ${container} curl -s -w ' HTTP %{http_code}' -F file=@${xlsx} http://localhost/api/v1/admin/import`,
).toString();
console.log('import:', oneLine(upload).slice(-300));
const retro = await meeting('retro');
console.log('retro:', oneLine(JSON.stringify(retro)));
assert(instant(retro.Starts) === '2026-12-21T10:45:00.000Z', `a cell with 10:45 keeps its time (got ${retro.Starts})`);

console.log('\n▶ The input field, in a built frontend');
const set = await call('PATCH', 'Meeting/standup/Meeting', [{ op: 'replace', path: 'Starts', value: '2026-12-21T10:45:30Z' }]);
assert(set.status === 200, `the start of the stand-up is set over the API (HTTP ${set.status})`);

const puppeteer = await loadPuppeteer();
buildFrontend('datetime-time');
// 'shell' renders without a display; see box-facets for why.
const browser = await puppeteer.launch({ headless: 'shell', args: ['--no-sandbox'] });
const page = await browser.newPage();
await page.emulateTimezone('Europe/Amsterdam');
await page.setViewport({ width: 1200, height: 900 });
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));

const fields = () => page.$$('app-atomic-datetime input');
const valueOf = async (i) => page.evaluate((el) => el.value, (await fields())[i]);
// A click on the heading closes the panel and leaves the input, as a user does.
const leave = async () => {
  await page.click('body', { offset: { x: 5, y: 5 } });
  await page.waitForNetworkIdle({ idleTime: 500 }).catch(() => {});
};
const pickDay = async (day) => {
  const cells = await page.$$('.p-datepicker-calendar td:not(.p-datepicker-other-month) > span');
  for (const cell of cells) {
    if ((await page.evaluate((el) => el.textContent.trim(), cell)) === String(day)) return cell.click();
  }
  throw new Error(`no day ${day} in the panel`);
};
// The local time in the field, read as an instant in the browser's zone.
const fieldInstant = (text) => page.evaluate((t) => new Date(t.replace(' ', 'T')).toISOString(), text);

try {
  await page.goto(`${baseUrl}/meeting/standup`, { waitUntil: 'networkidle0' });
  await page.waitForSelector('app-atomic-datetime input', { timeout: 30000 });

  const shown = await valueOf(0);
  console.log('Starts shows:', shown);
  assert(shown === '2026-12-21 11:45:30', `the field shows the time of the atom in the browser's zone (got '${shown}')`);

  // Type a new moment.
  const input = (await fields())[0];
  await input.click({ clickCount: 3 });
  await page.keyboard.press('Backspace');
  await page.keyboard.type('2026-12-22 09:15:00');
  await leave();
  let starts = (await meeting('standup')).Starts;
  console.log('after typing:', starts);
  assert(instant(starts) === '2026-12-22T08:15:00.000Z', `a typed time is stored (got ${starts})`);

  // Pick another day in the panel; the time stays.
  await (await fields())[0].click();
  await page.waitForSelector('.p-datepicker-calendar', { timeout: 5000 });
  await pickDay(23);
  await leave();
  starts = (await meeting('standup')).Starts;
  console.log('after picking day 23:', starts);
  assert(instant(starts) === '2026-12-23T08:15:00.000Z', `picking a day keeps the time (got ${starts})`);

  // Add a reminder: a day and an hour in the panel of the field for new values.
  await (await fields())[1].click();
  await page.waitForSelector('.p-datepicker-calendar', { timeout: 5000 });
  await pickDay(24);
  await page.waitForNetworkIdle({ idleTime: 500 }).catch(() => {});
  const chosen = await valueOf(1);
  console.log('reminder chosen:', chosen);
  assert(/^2026-12-24 \d\d:\d\d:\d\d$/.test(chosen), `the panel sets the day and a time (got '${chosen}')`);
  // The old field added the value on the click on the day, before a time could be chosen.
  const early = asList((await meeting('standup')).Reminders);
  assert(early.length === 0, `the click on the day adds nothing yet, while the panel is open (got ${early.length})`);
  await leave();
  const reminders = asList((await meeting('standup')).Reminders).map(instant);
  console.log('reminders:', JSON.stringify(reminders));
  assert(reminders.length === 1, `one reminder is added when the panel closes (got ${reminders.length})`);
  assert(reminders[0] === (await fieldInstant(chosen)), 'the reminder has the day and time chosen in the panel');

  const text = await page.evaluate(() => document.body.innerText);
  assert(text.includes(chosen), `the list of reminders shows its time in the browser's zone ('${chosen}')`);
} catch (e) {
  assert(false, `the screen could be driven: ${oneLine(e.message)}`);
}
assert(errors.length === 0, `no errors on the page (got: ${errors.join('; ')})`);
await browser.close();

process.exit(failureCount() === 0 ? 0 : 1);
