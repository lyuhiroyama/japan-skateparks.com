-- Adds a moderation queue for public submissions (edits + new park suggestions).
-- Safe to run on an existing DB.

USE japan_skateparks;

CREATE TABLE IF NOT EXISTS submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    submission_type ENUM('edit','new') NOT NULL,
    skatepark_id INT NULL,
    park_name VARCHAR(255) NULL,
    park_name_ja VARCHAR(255) NULL,
    prefecture_id INT NULL,
    city VARCHAR(100) NULL,
    message TEXT NOT NULL,
    image_path VARCHAR(255) NULL,
    contact_email VARCHAR(255) NULL,
    submitter_ip VARCHAR(45) NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reviewed_at TIMESTAMP NULL,
    FOREIGN KEY (skatepark_id)   REFERENCES skateparks(id)   ON DELETE SET NULL,
    FOREIGN KEY (prefecture_id)  REFERENCES prefectures(id)  ON DELETE SET NULL,
    INDEX idx_status_created (status, created_at)
);
