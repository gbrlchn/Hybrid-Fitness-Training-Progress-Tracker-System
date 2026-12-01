<?php
/**
 * profile.php - profile picture + goal questions.
 * Used for onboarding (new users) and for editing later.
 */
require_once 'includes/bootstrap.php';
require_once 'includes/avatar.php';
$uid = require_login();

$existing = get_profile($pdo, $uid);
$isNew    = $existing === null;
$errors   = [];
$defaults = ['height_cm' => '', 'weight_kg' => '', 'target_weight_kg' => '',
             'gender' => '', 'goal_type' => 'general_fitness', 'days_per_week' => 4, 'weekly_cardio_min_goal' => ''];
$f = array_merge($defaults, array_intersect_key($existing ?? [], $defaults));   // only the fields this form uses
$f['gender'] = (string)($f['gender'] ?? '');
// Weekly split (Mon-Sun), chosen by the user.
$split = get_schedule($pdo, $uid);       // no default plan: empty until the user chooses
$acc = ['username' => (string)$_SESSION['username'], 'email' => (string)($_SESSION['email'] ?? ''),
        'nickname' => (string)($_SESSION['nickname'] ?? '')];
$accErrors = [];

/** Validate a numeric field within [min,max]; returns float or null. */
$num = function (mixed $v, float $min, float $max): ?float {
    $x = filter_var($v, FILTER_VALIDATE_FLOAT);
    return ($x !== false && $x >= $min && $x <= $max) ? (float)$x : null;
};

/* ---- Profile picture: saved immediately (own request), independent of every other form ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'avatar') {
    csrf_check();
    header('Content-Type: application/json');
    if (($_POST['action'] ?? '') === 'remove') {
        $pdo->prepare('DELETE FROM user_avatars WHERE user_id = ?')->execute([$uid]);
    } else {
        $up = process_avatar_upload($_FILES['avatar'] ?? null);
        if ($up === null || isset($up['error'])) {
            http_response_code(422);
            exit(json_encode(['error' => $up['error'] ?? 'No picture received. Please try again.']));
        }
        try {
            $st = $pdo->prepare('INSERT INTO user_avatars (user_id, mime, data) VALUES (?,?,?)
                                 ON DUPLICATE KEY UPDATE mime = VALUES(mime), data = VALUES(data)');
            $st->bindValue(1, $uid, PDO::PARAM_INT);
            $st->bindValue(2, $up['mime']);
            $st->bindValue(3, $up['data'], PDO::PARAM_LOB);
            $st->execute();
        } catch (PDOException $ex) {
            error_log($ex->getMessage());
            http_response_code(500);
            exit(json_encode(['error' => 'Could not save the picture. Check that the database allows uploads this size (max_allowed_packet).']));
        }
    }
    refresh_user_session($pdo, $uid);
    exit(json_encode(['ok' => true, 'v' => (int)($_SESSION['avatar_v'] ?? 0)]));
}

/* ---- Account settings (username, email, password, nickname) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'account') {
    csrf_check();
    $acc = ['username' => trim((string)($_POST['username'] ?? '')),
            'email'    => trim((string)($_POST['email'] ?? '')),
            'nickname' => trim((string)($_POST['nickname'] ?? ''))];

    if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $acc['username'])) $accErrors[] = 'Username: 3-30 letters, numbers or underscores.';
    if (!filter_var($acc['email'], FILTER_VALIDATE_EMAIL) || strlen($acc['email']) > 120) $accErrors[] = 'Enter a valid email.';
    if ($acc['nickname'] !== '' && !preg_match('/^[\p{L}\p{N} ._\'-]{2,30}$/u', $acc['nickname'])) {
        $accErrors[] = 'Nickname: 2-30 letters, numbers, spaces or . _ - \'';
    }
    $newPw = (string)($_POST['new_password'] ?? '');
    $curPw = (string)($_POST['current_password'] ?? '');
    if ($newPw !== '') {
        if (strlen($newPw) < 8)                                $accErrors[] = 'New password must be at least 8 characters.';
        if ($newPw !== (string)($_POST['confirm_password'] ?? '')) $accErrors[] = 'New passwords do not match.';
    }
    // Sensitive changes (username, email, password) need the current password.
    $sensitive = $newPw !== '' || strcasecmp($acc['username'], (string)$_SESSION['username']) !== 0
                              || strcasecmp($acc['email'], (string)($_SESSION['email'] ?? '')) !== 0;
    if (!$accErrors && $sensitive) {
        $h = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $h->execute([$uid]);
        if (!password_verify($curPw, (string)$h->fetchColumn())) $accErrors[] = 'Enter your current password to change your username, email or password.';
    }
    if (!$accErrors) {
        $dup = $pdo->prepare('SELECT username, email FROM users WHERE (username = ? OR email = ?) AND id <> ?');
        $dup->execute([$acc['username'], $acc['email'], $uid]);
        foreach ($dup->fetchAll() as $row) {
            if (strcasecmp($row['username'], $acc['username']) === 0) $accErrors[] = 'That username is already taken.';
            if (strcasecmp($row['email'], $acc['email']) === 0)       $accErrors[] = 'That email is already registered.';
        }
    }
    if (!$accErrors) {
        // blank nickname -> NULL, so the username is shown instead
        $pdo->prepare('UPDATE users SET username = ?, email = ?, nickname = ? WHERE id = ?')
            ->execute([$acc['username'], $acc['email'], $acc['nickname'] !== '' ? $acc['nickname'] : null, $uid]);
        if ($newPw !== '') {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($newPw, PASSWORD_DEFAULT), $uid]);
            session_regenerate_id(true);
        }
        refresh_user_session($pdo, $uid);
        flash($newPw !== '' ? 'Account and password updated.' : 'Account updated.');
        header('Location: profile.php'); exit;
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach ($defaults as $k => $_) $f[$k] = trim((string)($_POST[$k] ?? ''));
    $split = array_filter(array_map(fn($v) => mb_substr(trim((string)$v), 0, 100), (array)($_POST['focus'] ?? [])), fn($v) => $v !== '');

    // --- goal questions ---
    $height = $num($f['height_cm'], 100, 250);
    $weight = $num($f['weight_kg'], 30, 300);
    $target = $f['target_weight_kg'] === '' ? null : $num($f['target_weight_kg'], 30, 300);
    $days   = filter_var($f['days_per_week'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 7]]);
    $goal   = $f['goal_type'];
    $cardio = $f['weekly_cardio_min_goal'] === '' ? (int)(GOAL_DEFAULT_CARDIO_MIN[$goal] ?? 0)
            : filter_var($f['weekly_cardio_min_goal'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3000]]);

    if ($height === null) $errors[] = 'Height must be between 100 and 250 cm.';
    if ($weight === null) $errors[] = 'Weight must be between 30 and 300 kg.';
    if ($f['target_weight_kg'] !== '' && $target === null) $errors[] = 'Target weight must be between 30 and 300 kg.';
    if ($days === false)  $errors[] = 'Choose 1-7 training days per week.';
    if (!isset(GOALS[$goal])) $errors[] = 'Choose a main goal.';
    if (!isset(GENDERS[$f['gender']])) $errors[] = 'Please choose your gender (or "Prefer not to say").';
    if ($cardio === false) $errors[] = 'Weekly cardio goal must be 0-3000 minutes.';

    // --- profile picture ---
    $avatar = process_avatar_upload($_FILES['avatar'] ?? null);        // null = nothing uploaded
    if ($avatar && isset($avatar['error'])) $errors[] = $avatar['error'];

    if (!$errors) {
        $restart = (int)($isNew || isset($_POST['restart']));
        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO user_profiles (user_id, height_cm, weight_kg, start_weight_kg, target_weight_kg, goal_type, days_per_week, weekly_cardio_min_goal, gender)
             VALUES (?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE gender = VALUES(gender), height_cm = VALUES(height_cm), weight_kg = VALUES(weight_kg),
               target_weight_kg = VALUES(target_weight_kg), goal_type = VALUES(goal_type),
               days_per_week = VALUES(days_per_week), weekly_cardio_min_goal = VALUES(weekly_cardio_min_goal),
               start_weight_kg = IF(? = 1, VALUES(weight_kg), start_weight_kg)'
        )->execute([$uid, $height, $weight, $weight, $target, $goal, $days, $cardio, $f['gender'], $restart]);

        save_schedule($pdo, $uid, $split);

        if ($avatar) {                                                  // new picture -> save in the database (BLOB)
            $st = $pdo->prepare('INSERT INTO user_avatars (user_id, mime, data) VALUES (?,?,?)
                                 ON DUPLICATE KEY UPDATE mime = VALUES(mime), data = VALUES(data)');
            $st->bindValue(1, $uid, PDO::PARAM_INT);
            $st->bindValue(2, $avatar['mime']);
            $st->bindValue(3, $avatar['data'], PDO::PARAM_LOB);
            $st->execute();
        } elseif (isset($_POST['remove_avatar'])) {
            $pdo->prepare('DELETE FROM user_avatars WHERE user_id = ?')->execute([$uid]);
        }
        $pdo->commit();

        refresh_user_session($pdo, $uid);                               // header + greeting pick up the changes
        flash($isNew ? 'Goals set. Let’s get to work.' : 'Profile updated.');
        header('Location: ' . ($isNew ? 'dashboard.php' : 'profile.php')); exit;
    }
}

$hasAvatar = !empty($_SESSION['avatar_v']);
$pageTitle = $isNew ? 'Set your goals' : 'Profile';
include 'includes/header.php';
?>
<h1><?= $isNew ? 'Let’s set up your profile' : 'Your profile' ?></h1>
<p class="hint"><?= $isNew ? 'Add a photo and answer a few quick questions. You can change any of this later.' : 'Update your photo, account details, stats and targets anytime.' ?></p>

<form method="post" enctype="multipart/form-data" class="card stack" id="profile-form">
  <?= csrf_field() ?>
  <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

  <!-- Profile header: big round photo, name + details beside it -->
  <div class="profile-head">
    <div class="profile-row">
      <label class="profile-photo" for="avatar-input" title="Click to change photo" tabindex="0" role="button" aria-label="Change profile photo">
        <span class="avatar avatar-xl avatar-ph" id="avatar-ph" <?= $hasAvatar ? 'hidden' : '' ?>><?= e(mb_strtoupper(mb_substr(display_name(), 0, 1))) ?></span>
        <img class="avatar avatar-xl" id="avatar-img" alt="Your profile picture" <?= $hasAvatar ? 'src="avatar.php?v=' . (int)$_SESSION['avatar_v'] . '"' : 'hidden' ?>>
        <span class="photo-badge" aria-hidden="true"><svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/></svg></span>
      </label>
      <input type="file" id="avatar-input" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" hidden>

      <div class="profile-info">
        <h2 class="profile-name"><?= e(display_name()) ?></h2>
        <p class="profile-stats">
          <?= e(GOALS[$f['goal_type']] ?? 'General fitness') ?>
          <?php if ($f['weight_kg'] !== ''): ?> &middot; <?= e((string)(float)$f['weight_kg']) ?> kg<?= $f['target_weight_kg'] !== '' ? ' &rarr; ' . e((string)(float)$f['target_weight_kg']) . ' kg' : '' ?><?php endif; ?>
        </p>
        <p class="profile-meta">
          <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg>
          <span>@<?= e($_SESSION['username']) ?></span>
          <i>&middot;</i><button type="button" class="plink" data-dialog="account-dialog">Account settings</button>
          <span id="avatar-remove-wrap" <?= $hasAvatar ? '' : 'hidden' ?>><i>&middot;</i> <button type="button" class="plink plink-danger" id="avatar-remove">Remove photo</button></span>
        </p>
      </div>
    </div>
  </div>

  <hr class="sep">

  <p class="field-title">Gender <small>helps us keep ranges and advice accurate</small></p>
  <div class="goal-picker" role="radiogroup" aria-label="Gender">
    <?php foreach (GENDERS as $key => $label): ?>
      <label class="pill">
        <input type="radio" name="gender" value="<?= $key ?>" <?= $f['gender'] === $key ? 'checked' : '' ?> required>
        <span><em><?= e($label) ?></em></span>
      </label>
    <?php endforeach; ?>
  </div>

  <p class="field-title">Main goal</p>
  <div class="goal-picker" role="radiogroup" aria-label="Main goal">
    <?php foreach (GOALS as $key => $label): ?>
      <label class="pill">
        <input type="radio" name="goal_type" value="<?= $key ?>" data-min="<?= GOAL_DEFAULT_CARDIO_MIN[$key] ?>" <?= $f['goal_type'] === $key ? 'checked' : '' ?>>
        <span><em><?= e($label) ?></em></span>
      </label>
    <?php endforeach; ?>
  </div>

  <div class="grid2">
    <label>Height (cm) <input type="number" name="height_cm" step="0.1" min="100" max="250" inputmode="decimal" placeholder="e.g. 170 (in cm)" data-unit="cm" data-what="height" value="<?= e($f['height_cm']) ?>" required></label>
    <label>Current weight (kg) <input type="number" name="weight_kg" step="0.1" min="30" max="300" inputmode="decimal" placeholder="e.g. 65" data-unit="kg" data-what="weight" value="<?= e($f['weight_kg']) ?>" required></label>
    <label>Target weight (kg, optional) <input type="number" name="target_weight_kg" step="0.1" min="30" max="300" inputmode="decimal" placeholder="e.g. 60" data-unit="kg" data-what="target weight" value="<?= e($f['target_weight_kg']) ?>"></label>
    <label>Training days per week
      <select name="days_per_week">
        <?php for ($i = 1; $i <= 7; $i++): ?>
          <option value="<?= $i ?>" <?= (int)$f['days_per_week'] === $i ? 'selected' : '' ?>><?= $i ?> day<?= $i > 1 ? 's' : '' ?></option>
        <?php endfor; ?>
      </select>
    </label>
    <label>Weekly cardio goal (minutes)
      <input type="number" name="weekly_cardio_min_goal" id="cardio-goal" step="5" min="0" max="3000"
             value="<?= e($f['weekly_cardio_min_goal']) ?>" placeholder="Auto from your goal">
    </label>
  </div>

  <hr class="sep">

  <section class="split-setup">
    <h2>Your weekly split</h2>
    <p class="hint">Click a day's arrow to pick Gym, Calisthenics, Cardio or Rest, or type your own. Leave a day empty if you haven't decided. You can change it any time.</p>
    <div class="split-grid">
      <?php foreach (WEEKDAYS as $d => $name): ?>
        <label><?= $name ?>
          <input name="focus[<?= $d ?>]" list="split-options" maxlength="100" value="<?= e($split[$d] ?? '') ?>" placeholder="Choose or type…" autocomplete="off">
        </label>
      <?php endforeach; ?>
    </div>
    <datalist id="split-options">
      <?php foreach (SPLIT_OPTIONS as $opt): ?>
        <option value="<?= e($opt) ?>">
      <?php endforeach; ?>
    </datalist>
  </section>

  <?php if (!$isNew): ?>
    <label class="check"><input type="checkbox" name="restart"> Restart weight progress from my current weight</label>
  <?php endif; ?>

  <div class="row-between">
    <button class="btn btn-accent"><?= $isNew ? 'Save &amp; continue' : 'Save changes' ?></button>
    <?php if (!$isNew): ?><a class="link" href="dashboard.php">Cancel</a><?php endif; ?>
  </div>
</form>

<!-- Account settings: username, email, password, nickname (separate form, so it never mixes with the goals form) -->
<dialog class="pdialog" id="account-dialog" <?= $accErrors ? 'data-open' : '' ?>>
  <form method="post" class="stack">
    <?= csrf_field() ?>
    <input type="hidden" name="form" value="account">
    <div class="pd-head">
      <div><h3>Account settings</h3><p class="hint">Change how you sign in and how we address you.</p></div>
    </div>
    <?php foreach ($accErrors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>
    <label>Username
      <input name="username" value="<?= e($acc['username']) ?>" minlength="3" maxlength="30" pattern="[A-Za-z0-9_]{3,30}" required autocomplete="username">
    </label>
    <label>Email
      <input type="email" name="email" value="<?= e($acc['email']) ?>" maxlength="120" required autocomplete="email">
    </label>
    <label>Nickname (optional)
      <input name="nickname" value="<?= e($acc['nickname']) ?>" maxlength="30" placeholder="Leave blank to use your username" autocomplete="nickname">
    </label>
    <h4>Change password <span class="hint" style="text-transform:none;letter-spacing:0">(optional)</span></h4>
    <label>New password (min 8)
      <input type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep your current one">
    </label>
    <label>Confirm new password
      <input type="password" name="confirm_password" autocomplete="new-password">
    </label>
    <label>Current password
      <input type="password" name="current_password" autocomplete="current-password" placeholder="Needed to change username, email or password">
    </label>
    <div class="row-between">
      <button class="btn btn-accent">Save account</button>
      <button class="link" type="submit" formmethod="dialog" formnovalidate>Cancel</button>
    </div>
  </form>
</dialog>
<?php include 'includes/footer.php'; ?>
