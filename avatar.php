<?php
/**
 * avatar.php - streams the logged-in user's profile picture from the database.
 * Usage: <img src="avatar.php?v=TIMESTAMP">  (v only busts the browser cache)
 */
require_once 'includes/bootstrap.php';
require_once 'includes/avatar.php';
$uid = require_login();

$s = $pdo->prepare('SELECT mime, data, UNIX_TIMESTAMP(updated_at) AS ts FROM user_avatars WHERE user_id = ?');
$s->execute([$uid]);
$a = $s->fetch();
session_write_close();                                  // don't block other requests while we stream

if (!$a || !in_array($a['mime'], AVATAR_TYPES, true)) { http_response_code(404); exit; }

$etag = '"' . $a['ts'] . '"';
header_remove('Pragma'); header_remove('Expires');      // undo the session "no-cache" headers
header('Cache-Control: private, max-age=86400');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
header('Content-Type: ' . $a['mime']);
header('Content-Length: ' . strlen($a['data']));
header('X-Content-Type-Options: nosniff');
echo $a['data'];
