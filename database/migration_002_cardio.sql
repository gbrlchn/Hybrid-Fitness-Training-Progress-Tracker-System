-- Renames the "running" workout type to the broader "cardio" (running, cycling, swimming, ...).
-- Run ONCE on an existing hybrid_fitness database (fresh installs: use schema.sql instead).
USE hybrid_fitness;

-- 1) Workout logs: running -> cardio (activity name kept in exercise_name)
ALTER TABLE workout_logs MODIFY workout_type ENUM('calisthenics','weightlifting','running','cardio') NOT NULL;
UPDATE workout_logs SET workout_type = 'cardio', exercise_name = 'Running' WHERE workout_type = 'running';
ALTER TABLE workout_logs MODIFY workout_type ENUM('calisthenics','weightlifting','cardio') NOT NULL;

-- 2) Weekly goal: kilometres -> cardio minutes per week (reset to the default for each user's goal)
ALTER TABLE user_profiles CHANGE weekly_km_goal weekly_cardio_min_goal SMALLINT UNSIGNED NOT NULL DEFAULT 0;
UPDATE user_profiles SET weekly_cardio_min_goal =
  CASE goal_type WHEN 'lose_fat' THEN 150 WHEN 'build_muscle' THEN 60 WHEN 'endurance' THEN 240 ELSE 150 END;

-- 3) Default weekly-split labels
UPDATE weekly_schedule SET focus = 'Cardio'      WHERE focus = 'Run';
UPDATE weekly_schedule SET focus = 'Long Cardio' WHERE focus = 'Long Run';
