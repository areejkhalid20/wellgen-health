# WellGen booking backend

The booking API and admin panel. PHP + MySQL, so it runs on the same cPanel hosting later, on its own subdomain and database, separate from WordPress.

While building, everything runs on your laptop only. Nothing here touches the live WordPress site.

```
backend/
  public/        what the web server shows (API, admin panel, health check)
  src/           shared code (settings, database, emails)
  database/      schema.sql (tables), seed.sql (clinics, providers, hours), test-double-booking.sql
  .env           your settings: copy from .env.example, never pushed to GitHub
```

## Module 0: set up your laptop (one time)

All three tools are free.

### 1. Install XAMPP (PHP + MySQL)
1. Download XAMPP for Windows from https://www.apachefriends.org/ (the PHP 8.2 version).
2. Install it to the default `C:\xampp`. When asked which parts to install, keep **Apache**, **MySQL**, **PHP** and **phpMyAdmin**. You can untick the rest.
3. Open **XAMPP Control Panel** and click **Start** next to **Apache** and **MySQL**. Both should turn green.

If Windows blocks it (Smart App Control), it's the same issue as the Astro file earlier.

### 2. Create the database
1. Open http://localhost/phpmyadmin
2. Click **New** (left side). Database name `wellgen_booking`, collation `utf8mb4_unicode_ci`, then **Create**.
3. With `wellgen_booking` selected, open the **Import** tab, choose `C:\wellgen-site\backend\database\schema.sql`, then click **Import** at the bottom.
4. Import again, this time `seed.sql`.
5. Click the database name on the left. You should see 10 tables. `clinics` has 6 rows, `providers` has 19.

Optional check: open `database\test-double-booking.sql` in Notepad, then paste each step into phpMyAdmin's **SQL** tab and compare with the expected result written above it. Step 2 must show a "Duplicate entry" error. That's the double-booking rule working.

### 3. Test emails (no install needed)
With `MAIL_MODE=file` (the default on your laptop), emails are saved instead of sent. Read them at http://localhost:8000/dev-mail.php.

<details><summary>Optional: Mailpit instead</summary>

1. Download `mailpit-windows-amd64.zip` from https://github.com/axllent/mailpit/releases (latest release, under **Assets**).
2. Unzip it to `C:\mailpit` and double-click `mailpit.exe`. Leave that window open while testing.
3. Open http://localhost:8025. Set `MAIL_MODE=smtp`, `SMTP_HOST=127.0.0.1`, `SMTP_PORT=1025` and `SMTP_SECURE=` (empty) in `.env`.

Windows Smart App Control may block Mailpit, which is why file mode is the default.
</details>

### 4. Settings file
In `C:\wellgen-site\backend`, copy `.env.example` to `.env`. XAMPP's defaults already match (user `root`, no password), so nothing needs changing yet.

### 5. Start the backend and check it
In PowerShell:
```powershell
cd C:\wellgen-site
C:\xampp\php\php.exe -S localhost:8000 -t backend\public
```
Leave that window open, then go to http://localhost:8000/health.php

You should see `"database": "connected"`, `"clinics": 6` and `"ok": true`. Module 0 and Module 1 are then done.

To stop it, press Ctrl+C. Next time, start **MySQL** in the XAMPP Control Panel, then run the `php -S` command. You don't need Apache for this.

## Testing Modules 2 to 4

With the backend running:

| Page | What it's for |
|---|---|
| http://localhost:8000/dev-book.php | Test booking form: pick a clinic, provider, date and a free time, then submit |
| http://localhost:8000/dev-mail.php | Test inbox: the emails each booking sends |
| http://localhost:8000/api/slots.php?provider=dr-jamal-lone-md&date=2026-12-15 | The raw free-times answer the website will use |

The two `dev-` pages only work on your laptop (`APP_ENV=development`). On the live server they answer "Not found".

To clear test bookings: in phpMyAdmin, open `wellgen_booking`, then the **SQL** tab, and run `DELETE FROM bookings;`.

## API (for the website)

| Call | Answer |
|---|---|
| `GET api/providers.php` | Clinics with their bookable providers |
| `GET api/slots.php?provider=<slug>&date=YYYY-MM-DD` | Free times that day |
| `GET api/slots.php?provider=<slug>&from=YYYY-MM-DD&days=14` | Number of free times per day, for greying out the calendar |
| `POST api/callback.php` | Saves a call-back request. Fields: full_name, email, mobile, landline (optional), date, time (9:00 AM to 4:00 PM on the hour, weekdays). Answers 201 or 422 |
| `POST api/bookings.php` | Saves a Pending booking. Fields: provider, date, time, first_name, last_name, email, phone, reason, sms_opt_in. Answers 201 (saved), 409 (time taken or not available), 422 (field errors), 429 (too many tries) |

## Module 5: admin panel sign-in

### Create the first account (one time)
With MySQL running in XAMPP, in PowerShell:
```powershell
cd C:\wellgen-site
C:\xampp\php\php.exe backend\bin\create-admin.php
```
Type the email and name. It prints a password once. Then start the backend (`php -S`, above) and sign in at http://localhost:8000/admin/

The same command resets an administrator's password if everyone is locked out.

### What's in it
| Page | What it does |
|---|---|
| `admin/login.php` | Sign in. 5 wrong passwords lock the account for 15 minutes |
| `admin/index.php` | Dashboard: pending requests, today's appointments, new call-backs |
| `admin/account.php` | Change your own password (click your name, top right) |
| `admin/users.php` | Administrators only: add staff, edit name and email, reset passwords, change role or clinic, switch accounts off |
| `admin/bookings.php` | Bookings list (Module 6): tabs by status, filter by clinic, provider and date, search by name, email, phone or code |
| `admin/booking.php` | One booking (Module 6): patient details, confirm, decline, move, cancel, completed or no-show, team note, history |
| `admin/leads.php`, `admin/lead.php` | Call-backs (Module 7): who to call and when, then mark booked, called or not interested |
| `admin/settings.php` | Hours & days off (Module 8): every clinic's hours, upcoming days off, add or remove days off |
| `admin/settings-clinic.php` | Administrators: a clinic's hours (with lunch breaks), appointment length, providers' online booking on or off |
| `admin/settings-provider.php` | Administrators: a provider's own hours (e.g. Mondays and Wednesdays only) |

### Security
- **Passwords:** stored hashed (bcrypt), at least 10 characters. New and reset passwords are random words shown once.
- **Sessions:** sign-in ends after 30 minutes idle, or 12 hours at most. Every form has a hidden token, so other websites can't submit forms on a signed-in staff member's behalf.
- **Pages:** admin pages are never cached, can't be shown inside other websites, and are hidden from search engines.
- **Roles:** Staff or Administrator. Staff can be limited to one clinic.
- **Activity log:** sign-ins, password changes and account changes are all recorded in it.

## Module 6: what staff do with a booking

| Booking is | Staff can | Patient gets |
|---|---|---|
| Pending | **Confirm** | "Your appointment is confirmed" |
| Pending | **Decline** (time released) | "Please choose another time" |
| Pending or confirmed | **Move** to another provider, date or time at the same clinic | "Your appointment time has changed" (can be switched off) |
| Confirmed | **Cancel** (time released) | "Your appointment has been cancelled" (can be switched off) |
| Confirmed, on or after the day | **Completed** or **No-show** | Nothing |

- **Two staff at once:** if two people act on the same booking at the same moment, only the first counts. The second is told it changed.
- **Clinic limits:** staff limited to a clinic can't open other clinics' bookings, even with a direct link.
- **History:** every action and every email (including failed ones) shows on the booking. **Send again** repeats the patient's latest email.

## Module 7: call-backs

1. Someone fills in "Schedule a call back" on the home page.
2. They get "We'll call you back" with the day and time. The staff inbox gets "New call-back request" with a link, but no name or number.
3. In **Call-backs**, the "To call" tab lists requests by date and time. Past-due ones show **Overdue**.
4. After calling, staff click **Booked an appointment**, **Called, follow up later** or **Not interested**, with an optional note. No email goes out for these.

## Module 8: hours and days off

| Setting | Who can change it | Effect on the booking form |
|---|---|---|
| Clinic hours per weekday, with an optional lunch break | Administrators | Times shown only inside the hours. Closed days show nothing |
| Appointment length (15, 20, 30, 45 or 60 minutes) | Administrators | How far apart the times are |
| A provider's own hours | Administrators | That provider follows only their own hours. Days they don't work show nothing |
| Online booking on or off per provider | Administrators | Off = the provider disappears from the form (existing bookings stay) |
| Days off: all clinics, one clinic, or one provider, a single day or a range | Everyone. Clinic-limited staff only for their clinic | No times on those days |

- **Existing bookings are never moved or cancelled automatically.** If a change clashes with bookings already made, the page lists them first and asks you to confirm. Each one links to the booking, so you can move or cancel it, and the patient is emailed.
- **Activity log:** every change is recorded in it.

## Module 9: the website forms

The booking page and the two home page forms (booking and call-back) now talk to this backend.

**Turn it on (one line in the website's `.env`, next to `package.json`):**
```
PUBLIC_BOOKING_API=http://localhost:8000
```
Restart `npm run dev` after changing `.env`. Without this line the forms say "not connected yet".

**What patients see:**
- **Booking page:**
  - **Provider:** they choose a clinic, then a provider ("Any available provider" is gone).
  - **Days:** the next 3 weeks appear as day cards with the number of free times. Closed or full days are greyed out, and "Show later dates" goes up to 60 days ahead.
  - **Times:** only that day's free times show. If someone takes a time first, they see "just taken" and the times refresh.
  - **After submitting:** "Request received", with their booking code.
- **Home page booking form:** the same, using dropdowns. Choosing a provider also selects their clinic.
- **Home page call-back form:** saves to Call-backs and shows "Call back requested".
- **Error messages:** problems found by the backend (short phone number, weekend call-back) appear under the right field.

Contact, Careers, Partner with us and Newsletter forms are not part of the booking system and still say "not connected yet".

## Module 10: requests nobody answers

A pending request **expires** when it's 24 hours old (`PENDING_EXPIRY_HOURS` in `.env`), or when its appointment time has passed, whichever comes first. Then:
- the status becomes **Expired** and the time is free for other patients
- the patient gets "Your request has expired, please choose a new time"
- the history shows "Expired" by System

**What staff see:** the **Bookings → Waiting for a decision** tab has an **Expires** column, shown in red when under 3 hours. The dashboard warns when requests will expire within 3 hours, and counts those that expired in the last week.

**How it runs:**
- **Live:** a cPanel cron job every 15 minutes (set up in Module 11):
  `*/15 * * * * /usr/local/bin/php /home/<cpanel-user>/api.wellgen-health.com/bin/expire-pending.php`
- **Backup, and on your laptop:** the booking pages and the admin panel also run the check, at most once every 5 minutes. So it works even without the cron job.

**Try it on your laptop:**
```powershell
C:\xampp\php\php.exe backend\bin\expire-pending.php --dry-run          # list what would expire
C:\xampp\php\php.exe backend\bin\expire-pending.php --older-than=1     # expire requests older than 1 minute
```

## Booking rules (decided)
- **Slots:** start as 30 minutes, 9:00 to 16:00 (last slot 15:30), Monday to Friday, every clinic. Change them under Hours & days off.
- **Double bookings:** blocked per provider. Two providers at the same clinic can each have a 10:30 patient.
- **Provider:** patients must pick a provider (no "Any available provider").
- **Pending:** a request holds its slot for 24 hours. If nobody confirms it by then, it expires, the slot is freed and the patient is emailed.
- **Staff emails:** new-booking notices go to one shared inbox (`ADMIN_EMAIL` in `.env`).
- **What emails contain:** date, time, clinic and provider only. The reason for visit stays in the admin panel.

## Modules
| # | Module | Status |
|---|---|---|
| 0 | Laptop setup | done |
| 1 | Database | done (schema.sql, seed.sql) |
| 2 | Availability API (free slots) | done: `api/providers.php`, `api/slots.php` |
| 3 | Booking API | done: `api/bookings.php` |
| 4 | Emails | done: `src/emails/templates.php` (wording), `src/mailer.php` (sending) |
| 5 | Admin login | done: `public/admin/`, `src/auth.php`, `bin/create-admin.php` |
| 6 | Admin bookings | done: `admin/bookings.php`, `admin/booking.php`, `src/booking_admin.php` |
| 7 | Leads (call-back form) | done: `api/callback.php`, `admin/leads.php`, `admin/lead.php`, `src/leads.php` |
| 8 | Settings (hours, days off) | done: `admin/settings.php`, `admin/settings-clinic.php`, `admin/settings-provider.php`, `src/settings.php` |
| 9 | Connect the website forms | done: `src/lib/booking-api.ts`, booking page, home page forms |
| 10 | Auto-expiry of Pending bookings | done: `bin/expire-pending.php`, `src/expiry.php` |
| 11 | Testing and staging on cPanel | next |
