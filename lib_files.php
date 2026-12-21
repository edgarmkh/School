<?php
// Shared helpers for stored email files (used by files.php and api.php).

const MAX_FILE_BYTES = 25 * 1024 * 1024;
const BODY_FILE = '_email.txt';

function safe_msg_id($v): ?string {
    $v = is_string($v) ? trim($v) : '';
    return preg_match('/^[A-Za-z0-9_-]{1,100}$/', $v) ? $v : null;
}

// Keep a readable file name but nothing that could leave the folder or hide as a dotfile.
function safe_file_name($v): ?string {
    $v = is_string($v) ? basename(str_replace('\\', '/', trim($v))) : '';
    $v = preg_replace('/[\x00-\x1f\x7f\/\\\\:*?"<>|]+/u', '_', $v);
    $v = trim(mb_substr($v, 0, 150), ' .');
    if ($v === '' || $v[0] === '.') return null;
    return $v;
}

function files_root(): string { return PRIVATE_DIR . '/files'; }

function files_dir(string $msg, bool $create = false): string {
    $d = files_root() . '/' . $msg;
    if ($create && !is_dir($d)) mkdir($d, 0750, true);
    return $d;
}

function file_url(string $msg, string $name): string {
    return 'files.php?msg=' . rawurlencode($msg) . '&name=' . rawurlencode($name);
}

function list_files(string $msg): array {
    $d = files_dir($msg);
    if (!is_dir($d)) return [];
    $out = [];
    foreach (scandir($d) as $f) {
        if ($f[0] === '.' || !is_file("$d/$f")) continue;
        $out[] = ['name' => $f, 'bytes' => filesize("$d/$f"), 'url' => file_url($msg, $f)];
    }
    return $out;
}

// [content type, show inline?]. Anything that could run script is served as a download.
function file_type(string $name): array {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $inline = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'heic' => 'image/heic', 'txt' => 'text/plain; charset=utf-8',
    ];
    if (isset($inline[$ext])) return [$inline[$ext], true];
    $download = [
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'ics' => 'text/calendar',
    ];
    return [$download[$ext] ?? 'application/octet-stream', false];
}

function delete_files(string $msg): void {
    $d = files_dir($msg);
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) if ($f !== '.' && $f !== '..') @unlink("$d/$f");
    @rmdir($d);
}
