// Talks to the booking backend (the PHP API in backend/). Used by the booking page and the home page forms.
//
// The backend's address comes from PUBLIC_BOOKING_API in .env:
//   on your laptop:  PUBLIC_BOOKING_API=http://localhost:8000
//   live:            PUBLIC_BOOKING_API=https://api.wellgen-health.com
// Without it, the forms show "not connected yet" instead (FormNotConnected.astro).

export const API = ((import.meta.env.PUBLIC_BOOKING_API as string | undefined) ?? '').replace(/\/+$/, '');
export const apiReady = API !== '';

export type Slot = { time: string; label: string };
export type ApiAnswer = { ok: boolean; error?: string; code?: string; fields?: Record<string, string>; ref?: string; message?: string };

const NETWORK_ERROR = "We couldn't reach our booking system. Please check your connection and try again, or call us.";

/** Today's date in Texas (YYYY-MM-DD), whatever the visitor's own time zone. */
export function clinicToday(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Chicago' }).format(new Date());
}

/** Adds days to a YYYY-MM-DD date. */
export function addDays(ymd: string, n: number): string {
  const d = new Date(`${ymd}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

/** "Tuesday, December 15" (or a custom format) for a YYYY-MM-DD date. */
export function dayLabel(ymd: string, opts: Intl.DateTimeFormatOptions = { weekday: 'long', month: 'long', day: 'numeric' }): string {
  return new Date(`${ymd}T12:00:00Z`).toLocaleDateString('en-US', { ...opts, timeZone: 'UTC' });
}

/** How many free times each day has, for one provider: { "2026-12-15": 12, "2026-12-16": 0, … } */
export async function getDays(provider: string, from: string, days: number): Promise<Record<string, number>> {
  const r = await fetch(`${API}/api/slots.php?provider=${encodeURIComponent(provider)}&from=${from}&days=${days}`);
  const data = await r.json();
  if (!data.ok) throw new Error(data.error || NETWORK_ERROR);
  return data.days;
}

/** The free times on one day for one provider. */
export async function getSlots(provider: string, date: string): Promise<Slot[]> {
  const r = await fetch(`${API}/api/slots.php?provider=${encodeURIComponent(provider)}&date=${date}`);
  const data = await r.json();
  if (!data.ok) throw new Error(data.error || NETWORK_ERROR);
  return data.slots;
}

/** Sends a form to the API. Never throws: a network problem comes back as { ok: false, error }. */
export async function send(path: 'bookings' | 'callback', body: Record<string, unknown>): Promise<{ status: number; data: ApiAnswer }> {
  try {
    const r = await fetch(`${API}/api/${path}.php`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    });
    const data = (await r.json().catch(() => ({ ok: false, error: NETWORK_ERROR }))) as ApiAnswer;
    return { status: r.status, data };
  } catch {
    return { status: 0, data: { ok: false, error: NETWORK_ERROR } };
  }
}

/** The form's fields as an object (checkboxes as true/false). */
export function formData(form: HTMLFormElement): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  new FormData(form).forEach((v, k) => { out[k] = typeof v === 'string' ? v : ''; });
  form.querySelectorAll<HTMLInputElement>('input[type="checkbox"]').forEach((c) => { out[c.name] = c.checked; });
  return out;
}

/** Removes the messages added by showFieldErrors. */
export function clearFieldErrors(form: HTMLFormElement) {
  form.querySelectorAll('[data-field-error]').forEach((e) => e.remove());
  form.querySelectorAll('[aria-invalid="true"]').forEach((e) => e.removeAttribute('aria-invalid'));
}

/**
 * Shows the backend's field messages under the matching inputs ({ email: "Please enter…" }).
 * Fields with their own message slot (data-error="name") use that; returns the first problem element.
 */
export function showFieldErrors(form: HTMLFormElement, fields: Record<string, string>): HTMLElement | null {
  let first: HTMLElement | null = null;
  for (const [name, message] of Object.entries(fields)) {
    const slot = form.querySelector<HTMLElement>(`[data-error="${name}"]`);
    if (slot) {
      slot.textContent = message;
      slot.classList.remove('hidden');
      first ??= slot;
      continue;
    }
    const input = form.querySelector<HTMLElement>(`[name="${name}"]`);
    if (!input) continue;
    input.setAttribute('aria-invalid', 'true');
    const p = document.createElement('p');
    p.dataset.fieldError = '';
    p.className = 'mt-1.5 text-sm font-medium text-cta';
    p.textContent = message;
    input.insertAdjacentElement('afterend', p);
    first ??= input;
  }
  return first;
}

/** A message box at the end of a form (errors or notes). Returns it so it can be updated. */
export function formMessage(form: HTMLFormElement, text: string, tone: 'error' | 'info' = 'error'): HTMLElement {
  let box = form.querySelector<HTMLElement>('[data-form-message]');
  if (!box) {
    box = document.createElement('p');
    box.dataset.formMessage = '';
    box.setAttribute('role', 'alert');
    form.append(box);
  }
  box.className = `mt-4 rounded-xl px-4 py-3 text-[15px] ${tone === 'error' ? 'bg-cta/10 text-cta-dark' : 'bg-mist text-navy'}`;
  box.textContent = text;
  box.hidden = !text;
  return box;
}

/** Disables a submit button and shows a "sending" label while the request runs. */
export function busy(button: HTMLButtonElement | null, on: boolean, label = 'Sending…') {
  if (!button) return;
  if (on) {
    button.dataset.label ??= button.textContent ?? '';
    button.textContent = label;
    button.disabled = true;
    button.classList.add('opacity-70');
  } else {
    button.textContent = button.dataset.label ?? button.textContent;
    button.disabled = false;
    button.classList.remove('opacity-70');
  }
}
