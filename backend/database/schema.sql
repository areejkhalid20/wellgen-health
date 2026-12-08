-- WellGen booking system: database tables
-- Works on MySQL 8 and MariaDB (XAMPP on your laptop, most cPanel hosts).
-- Run once on an empty database:  mysql -u root wellgen_booking < schema.sql

SET NAMES utf8mb4;

-- ------------------------------------------------------------ clinics
CREATE TABLE clinics (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug          VARCHAR(60)  NOT NULL UNIQUE,          -- same slug as the website (thr-dallas)
  name          VARCHAR(120) NOT NULL,
  address       VARCHAR(255) NOT NULL DEFAULT '',
  phone         VARCHAR(30)  NOT NULL DEFAULT '',
  email         VARCHAR(190) NOT NULL DEFAULT '',      -- clinic inbox (for later per-clinic emails)
  slot_minutes  SMALLINT UNSIGNED NOT NULL DEFAULT 30,
  timezone      VARCHAR(40)  NOT NULL DEFAULT 'America/Chicago',
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ providers
CREATE TABLE providers (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  slug              VARCHAR(80)  NOT NULL UNIQUE,      -- same slug as the website
  name              VARCHAR(120) NOT NULL,
  credentials       VARCHAR(60)  NOT NULL DEFAULT '',
  clinic_id         INT UNSIGNED NULL,
  accepts_bookings  TINYINT(1)   NOT NULL DEFAULT 1,
  active            TINYINT(1)   NOT NULL DEFAULT 1,
  CONSTRAINT fk_provider_clinic FOREIGN KEY (clinic_id) REFERENCES clinics(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ opening hours
-- One row per clinic per weekday (1 = Monday … 7 = Sunday). No row = closed that day.
-- provider_id set = that provider's own hours, used instead of the clinic's.
CREATE TABLE working_hours (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clinic_id    INT UNSIGNED NOT NULL,
  provider_id  INT UNSIGNED NULL,
  weekday      TINYINT UNSIGNED NOT NULL,               -- 1..7
  open_time    TIME NOT NULL,                           -- first slot starts here
  close_time   TIME NOT NULL,                           -- last slot must END by here
  CONSTRAINT fk_hours_clinic   FOREIGN KEY (clinic_id)   REFERENCES clinics(id)   ON DELETE CASCADE,
  CONSTRAINT fk_hours_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE,
  INDEX idx_hours (clinic_id, provider_id, weekday)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ days off
-- clinic_id only = whole clinic closed; provider_id = that provider off; neither = all clinics closed (holiday).
CREATE TABLE blocked_dates (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  clinic_id    INT UNSIGNED NULL,
  provider_id  INT UNSIGNED NULL,
  blocked_on   DATE NOT NULL,
  reason       VARCHAR(160) NOT NULL DEFAULT '',
  CONSTRAINT fk_block_clinic   FOREIGN KEY (clinic_id)   REFERENCES clinics(id)   ON DELETE CASCADE,
  CONSTRAINT fk_block_provider FOREIGN KEY (provider_id) REFERENCES providers(id) ON DELETE CASCADE,
  INDEX idx_block_date (blocked_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ bookings
CREATE TABLE bookings (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ref           CHAR(8)      NOT NULL UNIQUE,            -- short booking code shown to patient and staff, e.g. K7P2Q9XM
  clinic_id     INT UNSIGNED NOT NULL,
  provider_id   INT UNSIGNED NOT NULL,
  appt_date     DATE         NOT NULL,
  appt_time     TIME         NOT NULL,
  status        ENUM('pending','confirmed','declined','cancelled','completed','no_show','expired') NOT NULL DEFAULT 'pending',
  first_name    VARCHAR(80)  NOT NULL,
  last_name     VARCHAR(80)  NOT NULL,
  email         VARCHAR(190) NOT NULL,
  phone         VARCHAR(30)  NOT NULL,
  reason        VARCHAR(500) NOT NULL DEFAULT '',        -- health detail: shown in the admin panel only, never in emails
  sms_opt_in    TINYINT(1)   NOT NULL DEFAULT 0,
  staff_note    VARCHAR(500) NOT NULL DEFAULT '',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  confirmed_at  DATETIME     NULL,

  -- THE DOUBLE-BOOKING RULE:
  -- This column holds "provider|date|time" only while a booking is pending or confirmed, otherwise NULL.
  -- The UNIQUE index lets the database itself refuse a second active booking for the same slot,
  -- even if two patients press submit at the same moment. Declined/cancelled/expired rows become NULL and free the slot.
  slot_key      VARCHAR(40) AS (
                  CASE WHEN status IN ('pending','confirmed')
                       THEN CONCAT(provider_id, '|', appt_date, '|', appt_time) END
                ) STORED,
  UNIQUE KEY uq_active_slot (slot_key),

  CONSTRAINT fk_booking_clinic   FOREIGN KEY (clinic_id)   REFERENCES clinics(id),
  CONSTRAINT fk_booking_provider FOREIGN KEY (provider_id) REFERENCES providers(id),
  INDEX idx_booking_day (clinic_id, appt_date),
  INDEX idx_booking_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ call-back leads
CREATE TABLE leads (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name       VARCHAR(160) NOT NULL,
  email           VARCHAR(190) NOT NULL,
  mobile          VARCHAR(30)  NOT NULL,
  landline        VARCHAR(30)  NOT NULL DEFAULT '',
  preferred_date  DATE         NULL,
  preferred_slot  VARCHAR(40)  NOT NULL DEFAULT '',
  status          ENUM('new','called','booked','not_interested') NOT NULL DEFAULT 'new',
  staff_note      VARCHAR(500) NOT NULL DEFAULT '',
  created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_lead_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ admin users
CREATE TABLE admin_users (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(120) NOT NULL,
  email          VARCHAR(190) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,                 -- PHP password_hash() (bcrypt/argon2), never plain or MD5
  role           ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  clinic_id      INT UNSIGNED NULL,                      -- staff limited to one clinic; NULL = all clinics
  active         TINYINT(1)   NOT NULL DEFAULT 1,
  failed_logins  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until   DATETIME     NULL,
  last_login_at  DATETIME     NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_admin_clinic FOREIGN KEY (clinic_id) REFERENCES clinics(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ who did what
CREATE TABLE activity_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id    INT UNSIGNED NULL,                         -- NULL = done by the system (e.g. auto-expiry)
  entity      ENUM('booking','lead','setting','user') NOT NULL,
  entity_id   INT UNSIGNED NOT NULL,
  action      VARCHAR(40)  NOT NULL,                     -- created, confirmed, declined, cancelled, expired, …
  details     VARCHAR(500) NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_log_admin FOREIGN KEY (admin_id) REFERENCES admin_users(id) ON DELETE SET NULL,
  INDEX idx_log_entity (entity, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ emails sent
CREATE TABLE email_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_id  INT UNSIGNED NULL,
  lead_id     INT UNSIGNED NULL,
  template    VARCHAR(40)  NOT NULL,                     -- request_received, admin_new_booking, confirmed, …
  recipient   VARCHAR(190) NOT NULL,
  status      ENUM('sent','failed') NOT NULL,
  error       VARCHAR(500) NOT NULL DEFAULT '',
  created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_email_booking (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------ spam limit
-- One row per form submission (hashed IP, never the raw address). Used to cap submissions per minute.
CREATE TABLE submissions (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip_hash     CHAR(64)    NOT NULL,
  form        VARCHAR(20) NOT NULL,                      -- booking | callback
  created_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_sub (ip_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
