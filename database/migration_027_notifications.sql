-- Migration 027 — Push Notifications (admin → teachers/students)
-- The backend also auto-creates these on first use (notifEnsureSchema), but run this on the
-- live database so the tables exist before the first send.
-- NOTE: the old `notifications` table (SMS/email log) is a DIFFERENT, pre-existing table — do not touch it.
--
-- Optional cleanup: the first (failed) send attempt created an empty leftover table named
-- `notification_recipients`. It is unused now. To remove it, uncomment and run:
-- DROP TABLE IF EXISTS notification_recipients;

CREATE TABLE IF NOT EXISTS push_notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    body TEXT NOT NULL,
    link VARCHAR(500) NULL,
    target_type VARCHAR(32) NOT NULL,
    target_label VARCHAR(150) NOT NULL,
    created_by INT NOT NULL,
    recipient_count INT NOT NULL DEFAULT 0,
    device_count INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_created (created_at),
    CONSTRAINT fk_pnotif_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_notification_recipients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    notification_id INT NOT NULL,
    user_id INT NOT NULL,
    read_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_notif_user (notification_id, user_id),
    KEY idx_user_read (user_id, read_at),
    CONSTRAINT fk_pnrec_notif FOREIGN KEY (notification_id) REFERENCES push_notifications(id) ON DELETE CASCADE,
    CONSTRAINT fk_pnrec_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
