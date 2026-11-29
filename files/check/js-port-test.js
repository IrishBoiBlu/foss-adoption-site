// Checks that the mail port follows the security choice on the staff page.
// Runs jsdom against the real staff page with a fake API. Not part of the site.
const fs = require('fs');
const { JSDOM } = require('jsdom');

const HTML = fs.readFileSync(__dirname + '/../../staff-web/index.html', 'utf8');

function boot(settings) {
  const body = (o) =>
    Promise.resolve({ ok: true, headers: { get: () => 'application/json' }, json: async () => o });
  const fakeFetch = (url) => {
    if (url.endsWith('/api/me'))
      return body({
        signedIn: true,
        member: true,
        role: 'owner',
        user: { email: 'owner@x.test' },
        permissions: { editPages: true, editSettings: true, manageStaff: true, owner: true },
      });
    if (url.endsWith('/api/settings')) return body({ settings, permissions: {} });
    if (url.endsWith('/api/pages')) return body({ pages: [] });
    return body({});
  };
  const dom = new JSDOM(HTML, {
    url: 'http://localhost/staff/',
    runScripts: 'dangerously',
    beforeParse(window) {
      window.fetch = fakeFetch;
      window.confirm = () => true;
    },
  });
  return dom.window;
}

const wait = (ms = 400) => new Promise((r) => setTimeout(r, ms));

(async () => {
  let fails = 0;
  const check = (label, got, want) => {
    const ok = got === want;
    if (!ok) fails += 1;
    console.log(`${ok ? 'ok  ' : 'FAIL'} ${label}: ${got}${ok ? '' : ` (wanted ${want})`}`);
  };

  // A saved pair from the wrong two halves is corrected when the page loads.
  let w = boot({ 'email.provider': 'manual', 'email.smtp_security': 'ssl', 'email.smtp_port': '587' });
  await wait();
  let d = w.document;
  check('loaded ssl + 587 becomes', d.getElementById('email.smtp_port').value, '465');

  const sel = d.getElementById('email.smtp_security');
  const port = d.getElementById('email.smtp_port');
  sel.value = 'starttls';
  sel.dispatchEvent(new w.Event('change'));
  check('switch to starttls', port.value, '587');
  sel.value = 'ssl';
  sel.dispatchEvent(new w.Event('change'));
  check('switch to ssl', port.value, '465');
  sel.value = 'none';
  sel.dispatchEvent(new w.Event('change'));
  check('switch to none', port.value, '25');

  // A hand-typed port survives until the security choice changes.
  port.value = '2525';
  sel.value = 'ssl';
  sel.dispatchEvent(new w.Event('change'));
  check('hand-typed port replaced on switch', port.value, '465');

  // STARTTLS on 465 is corrected on load too.
  w = boot({ 'email.provider': 'manual', 'email.smtp_security': 'starttls', 'email.smtp_port': '465' });
  await wait();
  d = w.document;
  check('loaded starttls + 465 becomes', d.getElementById('email.smtp_port').value, '587');

  // A blank port fills in with the right one.
  w = boot({ 'email.provider': 'manual', 'email.smtp_security': 'ssl', 'email.smtp_port': '' });
  await wait();
  d = w.document;
  check('blank port with ssl fills in', d.getElementById('email.smtp_port').value, '465');

  // An unusual port for a chosen security is left alone.
  w = boot({ 'email.provider': 'manual', 'email.smtp_security': 'ssl', 'email.smtp_port': '2465' });
  await wait();
  d = w.document;
  check('unusual port kept', d.getElementById('email.smtp_port').value, '2465');

  console.log(fails === 0 ? 'all port checks passed' : `${fails} port check(s) failed`);
  process.exit(fails === 0 ? 0 : 1);
})();
