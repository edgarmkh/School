<?php
// Email text and attachments, kept per email in school-tracker-private/files/<gmail_message_id>/.
//
//   POST     /api/files?msg=<gmail_message_id>  (or ?item_id=<item id>)   agent only (X-Agent-Key).
//            multipart/form-data with field "file" (curl -F file=@path), or raw bytes as the body with &name=<file name>.
//            The plain email text can go in the item as source.body_text instead.
//   GET      /api/files?msg=<gmail_message_id>&name=<file name>   opens the file (inline for PDFs, images and text)
//   GET      /api/files?msg=<gmail_message_id>                     lists the files for that email
//
// Files are deleted by the 30-day clean-up in api.php once no item from that email is left.

require __DIR__ . '/config.php';
require __DIR__ . '/lib_files.php';
header('X-Robots-Tag: noindex, nofollow');

function jfail(string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

// Files belong to an email (so items split from one email share them). item_id works too:
// it is turned into that item's gmail_message_id.
$msg = safe_msg_id($_GET['msg'] ?? '');
if (!$msg && isset($_GET['item_id'])) {
    $items = json_decode(@file_get_contents(DATA_FILE) ?: '[]', true) ?: [];
    foreach ($items as $it) if ($it['id'] === $_GET['item_id']) { $msg = safe_msg_id($it['source']['gmail_message_id'] ?? ''); break; }
    if (!$msg) jfail('no item with that item_id, or it has no source.gmail_message_id', 404);
}
if (!$msg) jfail('send msg=<gmail_message_id> (letters, digits, - and _) or item_id=<item id>');
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'PUT' || $method === 'POST') {
    if (!hash_equals(AGENT_KEY, $_SERVER['HTTP_X_AGENT_KEY'] ?? '')) jfail('Wrong or missing X-Agent-Key', 401);
    $dir = files_dir($msg, true);
    // multipart/form-data with field "file", or the raw bytes as the body with ?name=
    if (!empty($_FILES['file'])) {
        $f = $_FILES['file'];
        if ($f['error'] !== UPLOAD_ERR_OK) jfail('upload failed (error ' . $f['error'] . ')', $f['error'] === UPLOAD_ERR_INI_SIZE ? 413 : 400);
        if ($f['size'] > MAX_FILE_BYTES) jfail('file too large (max ' . (MAX_FILE_BYTES >> 20) . ' MB)', 413);
        $name = safe_file_name($_GET['name'] ?? $_POST['name'] ?? $f['name']);
        if (!$name) jfail('file name not allowed');
        move_uploaded_file($f['tmp_name'], "$dir/$name");
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'msg' => $msg, 'name' => $name, 'bytes' => $f['size'], 'url' => file_url($msg, $name)], JSON_UNESCAPED_SLASHES);
        exit;
    }
    $name = safe_file_name($_GET['name'] ?? '');
    if (!$name) jfail('send multipart field "file", or the raw bytes with ?name=<file name>');
    $in = fopen('php://input', 'rb');
    $tmp = $dir . '/.upload-' . bin2hex(random_bytes(6));
    $out = fopen($tmp, 'wb');
    $size = stream_copy_to_stream($in, $out, MAX_FILE_BYTES + 1);
    fclose($out);
    if ($size === false || $size === 0) { @unlink($tmp); jfail('empty body: send the file bytes as the request body'); }
    if ($size > MAX_FILE_BYTES) { @unlink($tmp); jfail('file too large (max ' . (MAX_FILE_BYTES >> 20) . ' MB)', 413); }
    rename($tmp, "$dir/$name");
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'msg' => $msg, 'name' => $name, 'bytes' => $size, 'url' => file_url($msg, $name)], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($method !== 'GET' && $method !== 'HEAD') jfail('Use GET, PUT or POST', 405);

if (!isset($_GET['name'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => true, 'files' => list_files($msg)], JSON_UNESCAPED_SLASHES);
    exit;
}

$name = safe_file_name($_GET['name']);
$path = $name ? files_dir($msg) . '/' . $name : null;
if (!$path || !is_file($path)) jfail('no such file', 404);

[$type, $inline] = file_type($name);
header('Content-Type: ' . $type);
header('X-Content-Type-Options: nosniff');
// Chrome won't show a PDF under a sandbox policy, so only plain text gets the strict one.
if (str_starts_with($type, 'text/')) header("Content-Security-Policy: default-src 'none'; sandbox");
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=3600');
header(($inline ? 'Content-Disposition: inline' : 'Content-Disposition: attachment') . "; filename*=UTF-8''" . rawurlencode($name));
readfile($path);
