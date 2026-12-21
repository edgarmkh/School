<?php
// Settings. The agent key and the data live OUTSIDE the website folder, one level up
// (next to public_html on Hostinger), so Git deploys never overwrite or expose them:
//
//   ../school-tracker-private/agent-key.txt   the secret the agent sends in X-Agent-Key
//   ../school-tracker-private/items.json      the shared list (created automatically)
//
// If the folder above the site isn't writable, it falls back to ./data/ (blocked by data/.htaccess).

const APP_TZ = 'Asia/Dubai';

function private_dir(): string {
    $up = dirname(__DIR__) . '/school-tracker-private';
    if (is_dir($up) || @mkdir($up, 0750, true)) return $up;
    $local = __DIR__ . '/data';
    if (!is_dir($local)) mkdir($local, 0750, true);
    return $local;
}

define('PRIVATE_DIR', private_dir());
define('DATA_FILE', PRIVATE_DIR . '/items.json');

// The key file is created on first use with a random key; copy it from there into the agent's settings.
$keyFile = PRIVATE_DIR . '/agent-key.txt';
if (!file_exists($keyFile)) {
    file_put_contents($keyFile, bin2hex(random_bytes(24)) . "\n");
    @chmod($keyFile, 0640);
}
define('AGENT_KEY', trim(file_get_contents($keyFile)));
