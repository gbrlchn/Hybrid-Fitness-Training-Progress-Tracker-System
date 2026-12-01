-- 1) Adds gender to profiles.  2) Removes the weekly split that older versions auto-filled for every new account,
--    so each user plans their own days (only splits that are still exactly the old default are removed).
-- Run ONCE on an existing hybrid_fitness database (fresh installs: use schema.sql instead).
USE hybrid_fitness;

ALTER TABLE user_profiles
  ADD COLUMN gender ENUM('male','female','non_binary','prefer_not_to_say') NULL AFTER user_id;

DELETE FROM weekly_schedule WHERE user_id IN (
  SELECT user_id FROM (
    SELECT user_id FROM weekly_schedule GROUP BY user_id
    HAVING COUNT(*) = 7
       AND SUM(day_of_week = 1 AND focus = 'Upper Body (Gym)') + SUM(day_of_week = 2 AND focus = 'Calisthenics')
         + SUM(day_of_week = 3 AND focus = 'Cardio')           + SUM(day_of_week = 4 AND focus = 'Upper Body (Gym)')
         + SUM(day_of_week = 5 AND focus = 'Calisthenics')     + SUM(day_of_week = 6 AND focus = 'Long Cardio')
         + SUM(day_of_week = 7 AND focus = 'Rest') = 7
  ) AS legacy
);
