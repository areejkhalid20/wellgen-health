<?php
// Opening hours and days off: reading, saving, and finding bookings a change would clash with.
//
// Hours are stored in working_hours as one row per open period. A day with a lunch break has two rows
// (e.g. 9:00–12:00 and 13:00–16:00). No rows for a weekday = closed. Rows with provider_id set are a
// provider's own hours and replace the clinic's hours for that provider on that weekday.

declare(strict_types=1);

const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
const SLOT_LENGTHS = [15, 20, 30, 45, 60];

/** Hours as [weekday => [[open "HH:MM", close "HH:MM"], …]] for a clinic, or a provider's own hours. */
function load_hours(int $clinicId, ?int $providerId = null): array
{
    $sql = "SELECT weekday, TIME_FORMAT(open_time, '%H:%i') o, TIME_FORMAT(close_time, '%H:%i') c FROM working_hours WHERE clinic_id = ? AND "
        . ($providerId ? 'provider_id = ?' : 'provider_id IS NULL') . ' ORDER BY weekday, open_time';
    $st = db()->prepare($sql);
    $st->execute($providerId ? [$clinicId, $providerId] : [$clinicId]);
    $out = array_fill_keys(array_keys(WEEKDAYS), []);
    foreach ($st->fetchAll() as $r) {
        $out[(int) $r['weekday']][] = [$r['o'], $r['c']];
    }
    return $out;
}

/** Whether a provider has any hours of their own. */
function has_own_hours(int $providerId): bool
{
    $st = db()->prepare('SELECT COUNT(*) FROM working_hours WHERE provider_id = ?');
    $st->execute([$providerId]);
    return (int) $st->fetchColumn() > 0;
}

/**
 * Reads the hours form (fields open_N, from_N, to_N, break_N, bfrom_N, bto_N for each weekday N).
 * Returns [hours in load_hours() shape, errors by weekday].
 */
function hours_from_form(array $in): array
{
    $hours = array_fill_keys(array_keys(WEEKDAYS), []);
    $errors = [];
    $t = fn ($v) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $v) ? (string) $v : null;
    foreach (WEEKDAYS as $n => $name) {
        if (empty($in["open_$n"])) {
            continue;
        }
        $from = $t($in["from_$n"] ?? '');
        $to = $t($in["to_$n"] ?? '');
        // keep what was typed, so the form shows it again next to the error
        $raw = [[(string) ($in["from_$n"] ?? ''), (string) ($in["to_$n"] ?? '')]];
        if (!$from || !$to || $from >= $to) {
            $errors[$n] = "$name: the closing time must be after the opening time.";
            $hours[$n] = $raw;
            continue;
        }
        if (!empty($in["break_$n"])) {
            $bf = $t($in["bfrom_$n"] ?? '');
            $bt = $t($in["bto_$n"] ?? '');
            if (!$bf || !$bt || $bf >= $bt || $bf <= $from || $bt >= $to) {
                $errors[$n] = "$name: the break must start after opening, end before closing, and end after it starts.";
                $hours[$n] = [[$from, (string) ($in["bfrom_$n"] ?? '')], [(string) ($in["bto_$n"] ?? ''), $to]];
                continue;
            }
            $hours[$n] = [[$from, $bf], [$bt, $to]];
        } else {
            $hours[$n] = [[$from, $to]];
        }
    }
    return [$hours, $errors];
}

/** Replaces a clinic's (or a provider's own) hours. Pass all-empty hours to remove a provider's own hours. */
function save_hours(int $clinicId, ?int $providerId, array $hours): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare('DELETE FROM working_hours WHERE clinic_id = ? AND ' . ($providerId ? 'provider_id = ?' : 'provider_id IS NULL'));
        $del->execute($providerId ? [$clinicId, $providerId] : [$clinicId]);
        $ins = $pdo->prepare('INSERT INTO working_hours (clinic_id, provider_id, weekday, open_time, close_time) VALUES (?, ?, ?, ?, ?)');
        foreach ($hours as $day => $periods) {
            foreach ($periods as [$o, $c]) {
                $ins->execute([$clinicId, $providerId, $day, "$o:00", "$c:00"]);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** "Mon–Fri 9:00 AM–4:00 PM; Sat 9:00 AM–1:00 PM" */
function hours_summary(array $hours): string
{
    $label = fn (array $p) => implode(', ', array_map(fn ($x) => time_label($x[0]) . '–' . time_label($x[1]), $p));
    $groups = [];
    foreach ($hours as $day => $periods) {
        if (!$periods) continue;
        $key = $label($periods);
        $last = array_key_last($groups);
        if ($last !== null && $groups[$last]['key'] === $key && $groups[$last]['to'] === $day - 1) {
            $groups[$last]['to'] = $day;
        } else {
            $groups[] = ['key' => $key, 'from' => $day, 'to' => $day];
        }
    }
    if (!$groups) return 'Closed every day';
    $short = fn ($d) => substr(WEEKDAYS[$d], 0, 3);
    return implode('; ', array_map(fn ($g) => ($g['from'] === $g['to'] ? $short($g['from']) : $short($g['from']) . '–' . $short($g['to'])) . ' ' . $g['key'], $groups));
}

/**
 * Upcoming pending/confirmed bookings that fall outside the given hours.
 * $providerId null = clinic hours (providers with their own hours are skipped); set = that provider only.
 */
function bookings_outside_hours(int $clinicId, ?int $providerId, array $hours, int $slotMinutes): array
{
    $sql = "SELECT b.id, b.ref, b.first_name, b.last_name, b.status, DATE_FORMAT(b.appt_date, '%Y-%m-%d') d, TIME_FORMAT(b.appt_time, '%H:%i') t, p.name provider_name
              FROM bookings b JOIN providers p ON p.id = b.provider_id
             WHERE b.clinic_id = ? AND b.status IN ('pending','confirmed') AND b.appt_date >= CURDATE() AND "
        . ($providerId ? 'b.provider_id = ?' : 'NOT EXISTS (SELECT 1 FROM working_hours w WHERE w.provider_id = b.provider_id)')
        . ' ORDER BY b.appt_date, b.appt_time';
    $st = db()->prepare($sql);
    $st->execute($providerId ? [$clinicId, $providerId] : [$clinicId]);
    $out = [];
    foreach ($st->fetchAll() as $b) {
        $day = (int) date('N', strtotime($b['d']));
        $end = date('H:i', strtotime("2000-01-01 {$b['t']}") + $slotMinutes * 60);
        $inside = false;
        foreach ($hours[$day] ?? [] as [$o, $c]) {
            if ($b['t'] >= $o && $end <= $c) { $inside = true; break; }
        }
        if (!$inside) $out[] = $b;
    }
    return $out;
}

/** Upcoming pending/confirmed bookings on days that a new day off would cover. */
function bookings_on_days_off(string $from, string $to, ?int $clinicId, ?int $providerId): array
{
    $where = ["b.status IN ('pending','confirmed')", 'b.appt_date BETWEEN ? AND ?'];
    $params = [$from, $to];
    if ($providerId) { $where[] = 'b.provider_id = ?'; $params[] = $providerId; }
    elseif ($clinicId) { $where[] = 'b.clinic_id = ?'; $params[] = $clinicId; }
    $st = db()->prepare("SELECT b.id, b.ref, b.first_name, b.last_name, b.status, DATE_FORMAT(b.appt_date, '%Y-%m-%d') d, TIME_FORMAT(b.appt_time, '%H:%i') t, p.name provider_name, c.name clinic_name
                           FROM bookings b JOIN providers p ON p.id = b.provider_id JOIN clinics c ON c.id = b.clinic_id
                          WHERE " . implode(' AND ', $where) . ' ORDER BY b.appt_date, b.appt_time');
    $st->execute($params);
    return $st->fetchAll();
}

/** A short list of bookings with links, for warnings. */
function affected_list(array $rows, int $max = 12): string
{
    $html = '<ul style="margin:8px 0 0;padding-left:20px">';
    foreach (array_slice($rows, 0, $max) as $b) {
        $html .= '<li><a href="booking.php?id=' . (int) $b['id'] . '">' . h(date('D, M j', strtotime($b['d'])) . ' ' . time_label($b['t'])) . '</a> · '
            . h($b['first_name'] . ' ' . $b['last_name']) . ' · ' . h($b['provider_name']) . ' · ' . h(STATUS_LABELS[$b['status']]) . '</li>';
    }
    if (count($rows) > $max) $html .= '<li>…and ' . (count($rows) - $max) . ' more</li>';
    return $html . '</ul>';
}

/** The hours editor (one row per weekday with open/closed, times and an optional break). */
function hours_editor(array $hours, array $errors = []): string
{
    ob_start();
    ?>
    <table class="list hours">
      <thead><tr><th style="width:140px">Day</th><th>Open</th><th>Hours</th><th>Lunch break</th></tr></thead>
      <tbody>
      <?php foreach (WEEKDAYS as $n => $name):
        $p = $hours[$n] ?? [];
        $open = (bool) $p;
        $from = $p[0][0] ?? '09:00';
        $to = $p ? end($p)[1] : '16:00';
        $hasBreak = count($p) > 1;
        $bfrom = $hasBreak ? $p[0][1] : '12:00';
        $bto = $hasBreak ? $p[1][0] : '13:00';
      ?>
        <tr data-day="<?= $n ?>"<?= isset($errors[$n]) ? ' class="has-error"' : '' ?>>
          <td><b><?= h($name) ?></b></td>
          <td><label class="check" style="margin:0"><input type="checkbox" name="open_<?= $n ?>" value="1"<?= $open ? ' checked' : '' ?> data-toggle="open"> Open</label></td>
          <td><span data-when="open">
            <input type="time" name="from_<?= $n ?>" value="<?= h($from) ?>" step="900" aria-label="<?= h($name) ?> opens"> to
            <input type="time" name="to_<?= $n ?>" value="<?= h($to) ?>" step="900" aria-label="<?= h($name) ?> closes">
          </span><span class="muted" data-when="closed">Closed</span></td>
          <td><span data-when="open">
            <label class="check" style="margin:0;display:inline-flex"><input type="checkbox" name="break_<?= $n ?>" value="1"<?= $hasBreak ? ' checked' : '' ?> data-toggle="break"> Break</label>
            <span data-when="break"> <input type="time" name="bfrom_<?= $n ?>" value="<?= h($bfrom) ?>" step="900" aria-label="<?= h($name) ?> break starts"> to
            <input type="time" name="bto_<?= $n ?>" value="<?= h($bto) ?>" step="900" aria-label="<?= h($name) ?> break ends"></span>
          </span></td>
        </tr>
        <?php if (isset($errors[$n])): ?><tr><td colspan="4" style="color:var(--red-dark);padding-top:0"><?= h($errors[$n]) ?></td></tr><?php endif; ?>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="hint">Times go in 15-minute steps. The last appointment must end by closing time, so with 30-minute slots and a 4:00 PM close the last slot is 3:30 PM.</p>
    <script>
    // Show the time fields only for open days, and the break fields only when "Break" is ticked
    document.querySelectorAll('table.hours tr[data-day]').forEach(tr => {
      const sync = () => {
        const open = tr.querySelector('[data-toggle=open]').checked, brk = tr.querySelector('[data-toggle=break]').checked;
        tr.querySelectorAll('[data-when=open]').forEach(e => e.hidden = !open);
        tr.querySelector('[data-when=closed]').hidden = open;
        tr.querySelector('[data-when=break]').hidden = !brk;
      };
      tr.addEventListener('change', sync); sync();
    });
    </script>
    <?php
    return (string) ob_get_clean();
}
