<?php
// TEST BOOKING FORM: http://localhost:8000/dev-book.php
// A plain form for testing the booking API before it's connected to the real website (Module 9).
// Works only on your laptop (APP_ENV=development, from this computer).

declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!is_dev() || !$local) {
    http_response_code(404);
    exit('Not found');
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Test booking · WellGen booking</title>
<style>
  body{margin:0;font:16px/1.5 system-ui,Segoe UI,Arial,sans-serif;color:#1f2933;background:#eef4f9}
  header{padding:14px 24px;background:#081832;color:#fff} header b{font-size:17px} header a{color:#4ab3f4;margin-left:16px;font-size:14px}
  main{max-width:760px;margin:28px auto;padding:0 20px}
  .card{background:#fff;border:1px solid #9bb7cf;border-radius:16px;padding:24px;margin-bottom:20px}
  h2{margin:0 0 14px;font-size:18px;color:#081832}
  label{display:block;font-weight:600;font-size:14px;margin:12px 0 6px;color:#081832}
  select,input,textarea{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #9bb7cf;border-radius:10px;font:inherit}
  .row{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  .slots{display:flex;flex-wrap:wrap;gap:8px;margin-top:6px}
  .slots button{border:1px solid #9bb7cf;background:#fff;border-radius:999px;padding:7px 14px;cursor:pointer;font:inherit;font-size:14px}
  .slots button:hover{background:#4682b3;color:#fff;border-color:#4682b3}
  .slots button[aria-pressed=true]{background:#081832;color:#fff;border-color:#081832}
  .hint{color:#52606d;font-size:14px;margin:6px 0 0}
  .submit{margin-top:18px;background:#e31c25;color:#fff;border:0;border-radius:999px;padding:12px 26px;font:inherit;font-weight:600;cursor:pointer}
  .submit:disabled{opacity:.5;cursor:default}
  #result{display:none;padding:14px 16px;border-radius:12px;margin-top:16px} #result.ok{display:block;background:#e7f6ec;border:1px solid #7cc596} #result.err{display:block;background:#fdeaea;border:1px solid #e9a1a4}
  .trap{position:absolute;left:-9999px}
  .tips li{margin:4px 0}
</style></head>
<body>
<header><b>Test booking form</b><a href="dev-mail.php" target="_blank">Open test inbox →</a></header>
<main>
  <div class="card">
    <h2>1. Provider, date and time</h2>
    <div class="row">
      <div><label for="clinic">Clinic</label><select id="clinic"></select></div>
      <div><label for="provider">Provider</label><select id="provider"></select></div>
    </div>
    <label for="date">Date</label>
    <input type="date" id="date">
    <p class="hint" id="days"></p>
    <label>Free times</label>
    <div class="slots" id="slots"><span class="hint">Choose a date.</span></div>
  </div>

  <form class="card" id="form">
    <h2>2. Patient details</h2>
    <div class="row">
      <div><label for="first_name">First name</label><input id="first_name" name="first_name" value="Test"></div>
      <div><label for="last_name">Last name</label><input id="last_name" name="last_name" value="Patient"></div>
    </div>
    <div class="row">
      <div><label for="email">Email</label><input id="email" name="email" type="email" value="patient@example.com"></div>
      <div><label for="phone">Phone</label><input id="phone" name="phone" value="(214) 555-0123"></div>
    </div>
    <label for="reason">Reason for visit (stays in the admin panel, never emailed)</label>
    <textarea id="reason" name="reason" rows="2">Annual check-up</textarea>
    <input class="trap" name="company" tabindex="-1" autocomplete="off" aria-hidden="true">
    <button class="submit" id="submit" disabled>Request appointment</button>
    <div id="result" role="status"></div>
  </form>

  <form class="card" id="cbform">
    <h2>3. Call-back request (home page form)</h2>
    <div class="row">
      <div><label for="cb_name">Full name</label><input id="cb_name" name="full_name" value="Test Caller"></div>
      <div><label for="cb_email">Email</label><input id="cb_email" name="email" type="email" value="caller@example.com"></div>
    </div>
    <div class="row">
      <div><label for="cb_mobile">Mobile</label><input id="cb_mobile" name="mobile" value="(469) 555-0188"></div>
      <div><label for="cb_landline">Landline (optional)</label><input id="cb_landline" name="landline"></div>
    </div>
    <div class="row">
      <div><label for="cb_date">Preferred date</label><input id="cb_date" name="date" type="date"></div>
      <div><label for="cb_time">Preferred time</label><select id="cb_time" name="time"><option value="">Select a time</option><?php foreach (CALLBACK_TIMES as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></div>
    </div>
    <input class="trap" name="company" tabindex="-1" autocomplete="off" aria-hidden="true">
    <button class="submit" id="cbsubmit">Schedule call back</button>
    <div id="cbresult" role="status" style="display:none;padding:14px 16px;border-radius:12px;margin-top:16px"></div>
  </form>

  <div class="card">
    <h2>Things to try</h2>
    <ul class="tips">
      <li>Book a time, then check the <a href="dev-mail.php" target="_blank">test inbox</a>: one email to the patient, one to the staff inbox.</li>
      <li>Reload this page and look at the same date: the time you booked is gone.</li>
      <li>Open this page in two tabs, pick the same time in both, submit both: the second says the time was just taken.</li>
      <li>Pick a Saturday or Sunday: no times. Pick today: only times at least 2 hours from now.</li>
      <li>Clear the email field and submit: you get a field error, nothing is saved.</li>
      <li>Send a call-back request, then open <a href="admin/leads.php" target="_blank">Call-backs</a> in the admin panel and mark it as called or booked.</li>
    </ul>
  </div>
</main>
<script>
const $ = (id) => document.getElementById(id);
let data = [], chosen = null;
const today = new Date(); today.setMinutes(today.getMinutes() - today.getTimezoneOffset());
$('date').min = today.toISOString().slice(0, 10);
$('date').value = $('date').min;

async function getJSON(url) { const r = await fetch(url); return r.json(); }

async function loadProviders() {
  data = (await getJSON('api/providers.php')).clinics;
  $('clinic').innerHTML = data.map(c => `<option value="${c.slug}">${c.name}</option>`).join('');
  fillProviders();
}
function fillProviders() {
  const c = data.find(x => x.slug === $('clinic').value);
  $('provider').innerHTML = c.providers.map(p => `<option value="${p.slug}">${p.name}${p.credentials ? ', ' + p.credentials : ''}</option>`).join('');
  loadDays(); loadSlots();
}
async function loadDays() {
  const r = await getJSON(`api/slots.php?provider=${$('provider').value}&from=${$('date').value}&days=7`);
  if (!r.ok) return;
  $('days').textContent = 'Next 7 days: ' + Object.entries(r.days).map(([d, n]) => `${new Date(d + 'T12:00').toLocaleDateString(undefined, {weekday: 'short', month: 'short', day: 'numeric'})}: ${n} free`).join(' · ');
}
async function loadSlots() {
  chosen = null; $('submit').disabled = true;
  const r = await getJSON(`api/slots.php?provider=${$('provider').value}&date=${$('date').value}`);
  if (!r.ok) { $('slots').innerHTML = `<span class="hint">${r.error}</span>`; return; }
  if (!r.slots.length) { $('slots').innerHTML = '<span class="hint">No free times this day.</span>'; return; }
  $('slots').innerHTML = r.slots.map(s => `<button type="button" data-time="${s.time}" aria-pressed="false">${s.label}</button>`).join('');
}
$('slots').addEventListener('click', (e) => {
  const b = e.target.closest('button'); if (!b) return;
  $('slots').querySelectorAll('button').forEach(x => x.setAttribute('aria-pressed', 'false'));
  b.setAttribute('aria-pressed', 'true'); chosen = b.dataset.time; $('submit').disabled = false;
});
$('clinic').addEventListener('change', fillProviders);
$('provider').addEventListener('change', () => { loadDays(); loadSlots(); });
$('date').addEventListener('change', () => { loadDays(); loadSlots(); });

$('form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const body = Object.fromEntries(new FormData($('form')));
  Object.assign(body, { provider: $('provider').value, date: $('date').value, time: chosen });
  $('submit').disabled = true;
  const res = await fetch('api/bookings.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  const r = await res.json();
  $('result').className = r.ok ? 'ok' : 'err';
  $('result').innerHTML = r.ok
    ? `<b>Saved as Pending.</b> Booking code <b>${r.ref}</b>. ${r.message} <a href="dev-mail.php" target="_blank">See the emails →</a>`
    : `<b>${r.error}</b>${r.fields ? '<br>' + Object.values(r.fields).join('<br>') : ''} <small>(HTTP ${res.status})</small>`;
  loadDays(); loadSlots();
});
loadProviders();

$('cb_date').min = $('date').min;
$('cbform').addEventListener('submit', async (e) => {
  e.preventDefault();
  const res = await fetch('api/callback.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.fromEntries(new FormData($('cbform')))) });
  const r = await res.json();
  const box = $('cbresult'); box.style.display = 'block';
  box.style.background = r.ok ? '#e7f6ec' : '#fdeaea'; box.style.border = '1px solid ' + (r.ok ? '#7cc596' : '#e9a1a4');
  box.innerHTML = r.ok ? `<b>Saved.</b> ${r.message} <a href="admin/leads.php" target="_blank">See it in the admin panel →</a>` : `<b>${r.error}</b>${r.fields ? '<br>' + Object.values(r.fields).join('<br>') : ''}`;
});
</script>
</body></html>
