<?php
/**
 * bootstrap.php - session, DB, and shared helpers. Include first on every page.
 */
declare(strict_types=1);

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax']);
require_once __DIR__ . '/db_connect.php';

/** Fallback for PHP builds without the mbstring extension (XAMPP has it enabled by default). */
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $len = null): string { return substr($s, $start, $len); }
}
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper(string $s): string { return strtoupper($s); }
}

const GENDERS = ['male' => 'Male', 'female' => 'Female', 'non_binary' => 'Non-binary', 'prefer_not_to_say' => 'Prefer not to say'];
/** Suggestions offered for each day of the weekly split (users can also type their own). */
const SPLIT_OPTIONS = ['Gym', 'Calisthenics', 'Cardio', 'Rest'];
const WEEKDAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
const WORKOUT_TYPES = ['calisthenics', 'weightlifting', 'cardio'];
/** Cardio activities offered in the logger. Pace (min/km) is shown for PACE_ACTIVITIES, average speed (km/h) for the rest. */
const CARDIO_ACTIVITIES = ['Running', 'Walking', 'Cycling', 'Swimming', 'Rowing', 'Jump rope', 'HIIT', 'Other'];
const PACE_ACTIVITIES   = ['Running', 'Walking'];

/** Escape for HTML output (prevents XSS). */
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

/** Redirect to login unless authenticated; returns the user id. */
function require_login(): int {
    if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
    if (!array_key_exists('avatar_v', $_SESSION)) {       // sessions that started before profile pictures existed
        global $pdo;
        refresh_user_session($pdo, (int)$_SESSION['user_id']);
    }
    return (int)$_SESSION['user_id'];
}

/** CSRF protection for every POST form. */
function csrf_token(): string {
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}
function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}
function csrf_check(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(403); exit('Invalid CSRF token.');
    }
}

/** One-shot flash message: flash('text') to set, flash() to read+clear. */
function flash(?string $msg = null): ?string {
    if ($msg !== null) { $_SESSION['flash'] = $msg; return null; }
    $m = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $m;
}

/** 3725 -> "1:02:05" */
function format_duration(?int $s): string {
    if (!$s) return '—';
    return sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
}

/** Pace in min:sec per km, derived from distance + duration. */
function format_pace(?float $km, ?int $sec): string {
    if (!$km || !$sec) return '—';
    $p = (int)round($sec / $km);
    return sprintf('%d:%02d /km', intdiv($p, 60), $p % 60);
}

/** Average speed in km/h, derived from distance + duration. */
function format_speed(?float $km, ?int $sec): string {
    if (!$km || !$sec) return '—';
    return number_format($km / ($sec / 3600), 1) . ' km/h';
}

/** Pace for running/walking, speed for other distance-based cardio. */
function cardio_rate(string $activity, ?float $km, ?int $sec): string {
    return in_array($activity, PACE_ACTIVITIES, true) ? format_pace($km, $sec) : format_speed($km, $sec);
}

/** "5 km in 0:28:30 (5:42 /km)" or just the duration when no distance was logged. */
function cardio_summary(array $r): string {
    $dur = format_duration((int)$r['duration_seconds']);
    $km  = (float)$r['distance_km'];
    if ($km <= 0) return $dur;
    return rtrim(rtrim(number_format($km, 2), '0'), '.') . " km in $dur ("
         . cardio_rate((string)$r['exercise_name'], $km, (int)$r['duration_seconds']) . ')';
}

/** Personal-best text for a grouped cardio activity (used by history.php). */
function cardio_best(array $p): string {
    $parts = ['Longest ' . format_duration((int)$p['longest_sec'])];
    if ((float)$p['longest_km'] > 0) {
        $parts[] = (float)$p['longest_km'] . ' km';
        $parts[] = in_array($p['exercise_name'], PACE_ACTIVITIES, true)
            ? 'best pace ' . format_pace(1.0, (int)round((float)$p['best_pace']))
            : 'top speed ' . number_format((float)$p['best_speed'], 1) . ' km/h';
    }
    return implode(' · ', $parts);
}

/** Human-readable one-line summary of any log row. */
function summarize_log(array $r): string {
    return match ($r['workout_type']) {
        'calisthenics'  => "{$r['sets']} × {$r['reps']} reps",
        'weightlifting' => "{$r['sets']} × {$r['reps']} @ " . (float)$r['weight_kg'] . ' kg',
        'cardio'        => cardio_summary($r),
        default         => '',
    };
}

/** Minimal inline SVG icons (stroke style, inherits currentColor). */
function icon(string $name): string {
    $paths = [
        'calisthenics'  => '<path d="M3 4h18M7 4v3M17 4v3"/><circle cx="12" cy="10.5" r="2.5"/><path d="M12 13v5M9 21l3-3 3 3"/>',
        'weightlifting' => '<path d="M6 7v10M18 7v10M3 9.5v5M21 9.5v5M6 12h12"/>',
        'cardio'        => '<path d="M3 12h4l2.5-6 4 12 2.5-6H21"/>',
    ];
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
         . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/* ---------- Profile & goals ---------- */
const GOALS = [
    'lose_fat'        => 'Lose fat',
    'build_muscle'    => 'Build muscle',
    'endurance'       => 'Improve endurance',
    'general_fitness' => 'General fitness',
];
/** Suggested weekly cardio minutes per goal; user can override. */
const GOAL_DEFAULT_CARDIO_MIN = ['lose_fat' => 150, 'build_muscle' => 60, 'endurance' => 240, 'general_fitness' => 150];

function get_profile(PDO $pdo, int $uid): ?array {
    $s = $pdo->prepare('SELECT * FROM user_profiles WHERE user_id = ?');
    $s->execute([$uid]);
    return $s->fetch() ?: null;
}
function bmi(float $kg, float $cm): float { return $cm > 0 ? $kg / (($cm / 100) ** 2) : 0.0; }
/** The user's weekly split as [day_of_week => focus]. Empty days are simply missing. */
function get_schedule(PDO $pdo, int $uid): array {
    $s = $pdo->prepare('SELECT day_of_week, focus FROM weekly_schedule WHERE user_id = ?');
    $s->execute([$uid]);
    $sch = array_column($s->fetchAll(), 'focus', 'day_of_week');
    // Older versions auto-filled this exact split for every new account; treat it as "not set".
    $legacy = [1 => 'Upper Body (Gym)', 2 => 'Calisthenics', 3 => 'Cardio', 4 => 'Upper Body (Gym)', 5 => 'Calisthenics', 6 => 'Long Cardio', 7 => 'Rest'];
    ksort($sch);
    return $sch === $legacy ? [] : $sch;
}
/** Saves a posted split (focus[day] => text). Blank days are removed. */
function save_schedule(PDO $pdo, int $uid, array $posted): void {
    $up  = $pdo->prepare('INSERT INTO weekly_schedule (user_id, day_of_week, focus) VALUES (?,?,?) ON DUPLICATE KEY UPDATE focus = VALUES(focus)');
    $del = $pdo->prepare('DELETE FROM weekly_schedule WHERE user_id = ? AND day_of_week = ?');
    foreach (WEEKDAYS as $d => $_) {
        $focus = mb_substr(trim((string)($posted[$d] ?? '')), 0, 100);
        if ($focus === '') $del->execute([$uid, $d]); else $up->execute([$uid, $d, $focus]);
    }
}
/** WHO adult categories. BMI is a rough indicator only. */
function bmi_label(float $b): string {
    return $b < 18.5 ? 'Underweight' : ($b < 25 ? 'Healthy range' : ($b < 30 ? 'Overweight' : 'Obese range'));
}
/** 0-100 progress from start weight toward target (works for losing or gaining). */
function weight_progress(float $start, float $cur, float $target): int {
    if (abs($target - $start) < 0.05) return 100;
    return (int)max(0, min(100, round(($cur - $start) / ($target - $start) * 100)));
}

/* ---------- Account display (nickname + profile picture) ---------- */

/** Cache username, email, nickname and avatar version in the session (called after login / profile save). */
function refresh_user_session(PDO $pdo, int $uid): void {
    $s = $pdo->prepare('SELECT u.username, u.email, u.nickname, UNIX_TIMESTAMP(a.updated_at) AS av
                        FROM users u LEFT JOIN user_avatars a ON a.user_id = u.id WHERE u.id = ?');
    $s->execute([$uid]);
    if ($u = $s->fetch()) {
        $_SESSION['username'] = $u['username'];
        $_SESSION['email']    = $u['email'];
        $_SESSION['nickname'] = $u['nickname'];
        $_SESSION['avatar_v'] = (int)$u['av'];             // 0 = no picture; otherwise cache-busting version
    }
}
/** Nickname if the user set one, otherwise the username. */
function display_name(): string {
    return !empty($_SESSION['nickname']) ? (string)$_SESSION['nickname'] : (string)($_SESSION['username'] ?? '');
}
/** Round avatar: the stored picture, or a coloured circle with the first letter. $size = sm | lg */
function avatar_html(string $size = 'sm'): string {
    if (!empty($_SESSION['avatar_v'])) {
        return '<img class="avatar avatar-' . $size . '" src="avatar.php?v=' . (int)$_SESSION['avatar_v'] . '" alt="">';
    }
    return '<span class="avatar avatar-' . $size . ' avatar-ph" aria-hidden="true">' . e(mb_strtoupper(mb_substr(display_name(), 0, 1))) . '</span>';
}

/* ---------- Database version check ---------- */

/**
 * Stops with a friendly page when the database is older than the code
 * (i.e. a migration_00X.sql file has not been imported yet). Cached per session once it passes.
 */
function check_schema(PDO $pdo): void {
    if (!empty($_SESSION['schema_ok'])) return;
    $have = [];
    $q = $pdo->query("SELECT table_name AS t, column_name AS c, column_type AS ty FROM information_schema.columns
                      WHERE table_schema = DATABASE() AND table_name IN ('users','user_profiles','workout_logs','user_avatars')");
    foreach ($q as $r) $have[$r['t'] . '.' . $r['c']] = $r['ty'];

    $todo = [];
    if (!isset($have['user_profiles.user_id']))                                    $todo['migration_001_profiles.sql'] = 'goal setup (user profiles)';
    if (!isset($have['user_profiles.weekly_cardio_min_goal'])
        || !str_contains($have['workout_logs.workout_type'] ?? '', "'cardio'"))    $todo['migration_002_cardio.sql'] = 'running renamed to cardio';
    if (!isset($have['users.nickname']) || !isset($have['user_avatars.user_id']))  $todo['migration_003_profile_picture.sql'] = 'nickname and profile picture';

    if (!isset($have['user_profiles.gender']))                                     $todo['migration_004_gender_split.sql'] = 'gender + removes the auto-filled weekly split';

    if (!$todo) { $_SESSION['schema_ok'] = true; return; }

    http_response_code(503);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Database update needed</title><link rel="stylesheet" href="assets/css/style.css"></head><body><main class="container">'
       . '<section class="card narrow" style="max-width:560px"><h1>Database update needed</h1>'
       . '<p>The code has been updated, but your database has not been updated to match yet. Import these files <b>in this order</b>:</p><ol class="advice">';
    foreach ($todo as $file => $why) echo '<li><b>database/' . e($file) . '</b><span>' . e($why) . '</span></li>';
    echo '</ol><p class="hint">phpMyAdmin &rarr; select the <b>hybrid_fitness</b> database &rarr; <b>Import</b> &rarr; choose the file &rarr; <b>Go</b>. '
       . 'Your existing accounts and workouts are kept. Then reload this page.</p>'
       . '<a class="btn btn-accent" href="">Reload</a></section></main></body></html>';
    exit;
}
check_schema($pdo);
