-- Adds nicknames and database-stored profile pictures.
-- Run ONCE on an existing hybrid_fitness database (fresh installs: use schema.sql instead).
USE hybrid_fitness;

ALTER TABLE users ADD COLUMN nickname VARCHAR(50) NULL AFTER username;

CREATE TABLE IF NOT EXISTS user_avatars (
  user_id    INT UNSIGNED PRIMARY KEY,
  mime       VARCHAR(30)  NOT NULL,
  data       MEDIUMBLOB   NOT NULL,
  updated_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_avatar_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
