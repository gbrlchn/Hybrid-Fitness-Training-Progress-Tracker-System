<?php
/**
 * avatar.php (helpers) - validate, normalise and prepare profile pictures for database storage.
 * Pictures are center-cropped to a square, resized to 256x256 and re-encoded as JPEG with GD,
 * which keeps rows small (~20-40 KB) and strips anything that is not real image data.
 */
const AVATAR_MAX_UPLOAD = 2 * 1024 * 1024;            // 2 MB uploaded file
const AVATAR_SIZE       = 256;                        // stored size in pixels
const AVATAR_TYPES      = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png',
                           IMAGETYPE_GIF  => 'image/gif',  IMAGETYPE_WEBP => 'image/webp'];

/**
 * @param array|null $file one entry of $_FILES
 * @return array|null  null  = no file chosen
 *                     ['error' => string]            = rejected
 *                     ['mime' => string, 'data' => string(binary)] = ready to store
 */
function process_avatar_upload(?array $file): ?array {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'Picture is too large (max 2 MB).' : 'Upload failed. Please try again.'];
    }
    if (!is_uploaded_file($file['tmp_name']))  return ['error' => 'Invalid upload.'];
    if ($file['size'] > AVATAR_MAX_UPLOAD)     return ['error' => 'Picture is too large (max 2 MB).'];

    $info = @getimagesize($file['tmp_name']);           // reads the real header, ignores the file name
    if (!$info || !isset(AVATAR_TYPES[$info[2]])) return ['error' => 'Please upload a JPG, PNG, GIF or WebP image.'];
    if ($info[0] < 1 || $info[1] < 1 || $info[0] > 6000 || $info[1] > 6000) return ['error' => 'Image dimensions must be at most 6000 x 6000 px.'];

    $raw = file_get_contents($file['tmp_name']);
    if (!function_exists('imagecreatefromstring')) {    // GD not enabled: store the validated original, but keep it small
        if (strlen($raw) > 500 * 1024) return ['error' => 'Picture must be under 500 KB (the GD extension is not enabled on this server).'];
        return ['mime' => AVATAR_TYPES[$info[2]], 'data' => $raw];
    }
    $src = @imagecreatefromstring($raw);
    if (!$src) return ['error' => 'Could not read that image. Try a different file.'];

    // Respect phone-camera rotation when the EXIF extension is available
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif  = @exif_read_data($file['tmp_name']);
        $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($angle && ($rot = imagerotate($src, $angle, 0))) $src = $rot;
    }
    $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
    $dst = imagecreatetruecolor(AVATAR_SIZE, AVATAR_SIZE);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));              // transparent PNG/GIF -> white
    imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), AVATAR_SIZE, AVATAR_SIZE, $side, $side);
    ob_start(); imagejpeg($dst, null, 85); $jpg = ob_get_clean();
    return ['mime' => 'image/jpeg', 'data' => $jpg];
}
