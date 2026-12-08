-- Checks the double-booking rule. Run it in phpMyAdmin (http://localhost/phpmyadmin → wellgen_booking → SQL tab),
-- one block at a time, and compare with the expected result in each comment.
-- It cleans up after itself at the end.

-- 1. A booking for provider 1 on 15 Dec at 10:30.  Expected: works.
INSERT INTO bookings (ref, clinic_id, provider_id, appt_date, appt_time, first_name, last_name, email, phone)
VALUES ('TEST0001', 1, 1, '2026-12-15', '10:30', 'Test', 'One', 'one@example.com', '000');

-- 2. Same provider, same date and time.  Expected: ERROR "Duplicate entry … for key uq_active_slot".
INSERT INTO bookings (ref, clinic_id, provider_id, appt_date, appt_time, first_name, last_name, email, phone)
VALUES ('TEST0002', 1, 1, '2026-12-15', '10:30', 'Test', 'Two', 'two@example.com', '000');

-- 3. A different provider at the same time.  Expected: works.
INSERT INTO bookings (ref, clinic_id, provider_id, appt_date, appt_time, first_name, last_name, email, phone)
VALUES ('TEST0003', 1, 2, '2026-12-15', '10:30', 'Test', 'Three', 'three@example.com', '000');

-- 4. Decline the first booking, then book its slot again.  Expected: works (the slot was released).
UPDATE bookings SET status = 'declined' WHERE ref = 'TEST0001';
INSERT INTO bookings (ref, clinic_id, provider_id, appt_date, appt_time, first_name, last_name, email, phone)
VALUES ('TEST0004', 1, 1, '2026-12-15', '10:30', 'Test', 'Four', 'four@example.com', '000');

-- 5. See the result: TEST0001 declined (slot_key empty), TEST0003 and TEST0004 pending.
SELECT ref, provider_id, appt_time, status, slot_key FROM bookings WHERE ref LIKE 'TEST%';

-- 6. Clean up.
DELETE FROM bookings WHERE ref LIKE 'TEST%';
