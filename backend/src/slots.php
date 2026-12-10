<?php
// Works out which appointment times are free for a provider on a given day.
//
// A slot is free when:
//   - the date is within the booking window (from BOOKING_MIN_NOTICE_HOURS ahead, up to BOOKING_MAX_DAYS ahead)
//   - the clinic (or the provider's own hours) is open that weekday, and the slot ends by closing time
//   - the date isn't blocked for everyone, the clinic or the provider
//   - no pending or confirmed booking holds that provider at that time

declare(strict_types=1);

/** A bookable provider with its clinic, by website slug. Null when unknown or not bookable. */
function find_provider(string $slug): ?array
{
    $st = db()->prepare(
        'SELECT p.id, p.slug, p.name, p.credentials, c.id AS clinic_id, c.slug AS clinic_slug, c.name AS clinic_name,
                c.address AS clinic_address, c.phone AS clinic_phone, c.slot_minutes
           FROM providers p JOIN clinics c ON c.id = p.clinic_id
          WHERE p.slug = ? AND p.active = 1 AND p.accepts_bookings = 1 AND c.active = 1'
    );
    $st->execute([$slug]);
    return $st->fetch() ?: null;
}

/** Earliest bookable moment and last bookable day. */
function booking_window(): array
{
    $now = new DateTimeImmutable('now');
    $earliest = $now->modify('+' . max(0, (int) env('BOOKING_MIN_NOTICE_HOURS', '2')) . ' hours');
    $lastDay = $now->setTime(0, 0)->modify('+' . max(1, (int) env('BOOKING_MAX_DAYS', '60')) . ' days');
    return [$earliest, $lastDay];
}

/** Parses YYYY-MM-DD strictly. Null when it isn't a real date. */
function parse_date(string $s): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $d : null;
}

/**
 * Free start times ("09:00", "09:30", …) for one provider on one date.
 * $provider is a row from find_provider().
 */
function free_slots(array $provider, DateTimeImmutable $date): array
{
    [$earliest, $lastDay] = booking_window();
    if ($date > $lastDay || $date->setTime(23, 59) < $earliest) {
        return [];
    }
    $pdo = db();
    $weekday = (int) $date->format('N'); // 1 = Monday … 7 = Sunday
    $day = $date->format('Y-m-d');

    // Opening hours: a provider with their own hours (on any day) follows only those, so days they don't
    // list are days off for them. Everyone else follows the clinic's hours.
    $own = $pdo->prepare('SELECT COUNT(*) FROM working_hours WHERE provider_id = ?');
    $own->execute([$provider['id']]);
    $hasOwn = (int) $own->fetchColumn() > 0;
    $st = $pdo->prepare(
        'SELECT open_time, close_time FROM working_hours WHERE clinic_id = ? AND weekday = ? AND '
        . ($hasOwn ? 'provider_id = ?' : 'provider_id IS NULL') . ' ORDER BY open_time'
    );
    $st->execute($hasOwn ? [$provider['clinic_id'], $weekday, $provider['id']] : [$provider['clinic_id'], $weekday]);
    $rows = $st->fetchAll();
    if (!$rows) {
        return [];
    }

    // Days off
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM blocked_dates WHERE blocked_on = ?
            AND ((clinic_id IS NULL AND provider_id IS NULL) OR clinic_id = ? OR provider_id = ?)'
    );
    $st->execute([$day, $provider['clinic_id'], $provider['id']]);
    if ((int) $st->fetchColumn() > 0) {
        return [];
    }

    // Times already held by a pending or confirmed booking
    $st = $pdo->prepare("SELECT TIME_FORMAT(appt_time, '%H:%i') FROM bookings WHERE provider_id = ? AND appt_date = ? AND status IN ('pending','confirmed')");
    $st->execute([$provider['id'], $day]);
    $taken = array_flip($st->fetchAll(PDO::FETCH_COLUMN));

    $step = max(5, (int) $provider['slot_minutes']);
    $out = [];
    foreach ($rows as $r) {
        $t = new DateTimeImmutable("$day {$r['open_time']}");
        $close = new DateTimeImmutable("$day {$r['close_time']}");
        while ($t->modify("+$step minutes") <= $close) {
            $hm = $t->format('H:i');
            if ($t >= $earliest && !isset($taken[$hm])) {
                $out[$hm] = true;
            }
            $t = $t->modify("+$step minutes");
        }
    }
    $out = array_keys($out);
    sort($out);
    return $out;
}

/** "09:30" → "9:30 AM" */
function time_label(string $hm): string
{
    return (new DateTimeImmutable("2000-01-01 $hm"))->format('g:i A');
}

/** "2026-12-15" → "Tuesday, December 15, 2026" */
function date_label(string $ymd): string
{
    return (new DateTimeImmutable($ymd))->format('l, F j, Y');
}
