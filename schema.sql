-- ============================================================
--  CRS: full database for a NEW install (empty database)
--  Already have data? Use migrate_roles.sql instead.
-- ============================================================

CREATE TABLE users (
  id          CHAR(36)     NOT NULL DEFAULT (UUID()) PRIMARY KEY,
  role        ENUM('admin', 'ministry', 'cr') NOT NULL DEFAULT 'cr',
  full_name   VARCHAR(100) NOT NULL,
  reg_number  VARCHAR(30)  NULL UNIQUE,   -- CRs and Ministry log in with this
  username    VARCHAR(50)  NULL UNIQUE,   -- Admins log in with this
  level       VARCHAR(20)  NULL,
  stream      CHAR(1)      NULL,
  password    VARCHAR(255) NOT NULL,
  created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_login_id CHECK (reg_number IS NOT NULL OR username IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE reports (
  id          CHAR(36)     NOT NULL DEFAULT (UUID()) PRIMARY KEY,
  cr_id       CHAR(36)     NOT NULL,      -- the user who reported (any role)
  venue       VARCHAR(50)  NOT NULL,
  report_date DATE         NOT NULL,      -- the day the venue is free (today .. 6 days ahead)
  start_time  TIME         NOT NULL,
  end_time    TIME         NOT NULL,
  reason      VARCHAR(100) NOT NULL,
  created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_reports_date (report_date),        -- the venue board lists one day at a time
  CONSTRAINT fk_reports_user FOREIGN KEY (cr_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bookings (
  id          CHAR(36)     NOT NULL DEFAULT (UUID()) PRIMARY KEY,
  cr_id       CHAR(36)     NOT NULL,      -- the user who booked (any role)
  report_id   CHAR(36)     NOT NULL UNIQUE,
  booked_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_bookings_user   FOREIGN KEY (cr_id)     REFERENCES users(id)   ON DELETE CASCADE,
  CONSTRAINT fk_bookings_report FOREIGN KEY (report_id) REFERENCES reports(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
  id            CHAR(36)    NOT NULL DEFAULT (UUID()) PRIMARY KEY,
  identifier    VARCHAR(50) NOT NULL,
  ip            VARCHAR(45) NOT NULL,
  attempted_at  TIMESTAMP   DEFAULT CURRENT_TIMESTAMP,
  INDEX (identifier),
  INDEX (ip)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
