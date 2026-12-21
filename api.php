<?php
// School tracker API. One shared list, stored in data/items.json.
// Follows /mnt/project-files/school-agent/data-contract.md (version 1).
//
//   GET   /api/items[?since=ISO&status=open]  list items (open to anyone with the link)
//   POST  /api/items                          agent only (X-Agent-Key header): array of items, upsert by id
//   PATCH /api/items/<id>                     page: {"status": "...", "child": "...", "due_date": "YYYY-MM-DD", "by": "name"}
//
// Housekeeping runs on every list request: completed/dismissed items are deleted 30 days after
// the later of their last date and their status change. Open items stay open, even past their date. New items whose dates are all past are skipped.
//
// .htaccess rewrites /api/items[/<id>] to api.php?id=<id>. api.php works directly too
// (api.php, api.php?id=<id>) for hosts without rewrites.

require __DIR__ . '/config.php';
require __DIR__ . '/lib_files.php';
date_default_timezone_set(APP_TZ);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

const STATUSES = ['open', 'completed', 'dismissed'];
const CHILDREN = ['year5', 'year2', 'both', 'unclear'];
const CONFIDENCE = ['high', 'medium', 'low'];
const KEEP_DAYS = 30;
const TYPES = ['event', 'deadline', 'form', 'payment', 'bring', 'dress_up', 'holiday', 'info'];

function out($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, int $code = 400): void { out(['ok' => false, 'error' => $msg], $code); }

function now_iso(): string { return gmdate('Y-m-d\TH:i:s\Z'); }

// Open the data file with an exclusive lock and return [handle, items].
function load_locked(): array {
    if (!is_dir(dirname(DATA_FILE))) mkdir(dirname(DATA_FILE), 0750, true);
    $fh = fopen(DATA_FILE, 'c+');
    if (!$fh) fail('Cannot open data file', 500);
    flock($fh, LOCK_EX);
    $items = json_decode(stream_get_contents($fh) ?: '[]', true);
    return [$fh, is_array($items) ? $items : []];
}

function save_unlock($fh, array $items): void {
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode(array_values($items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
}

function unlock($fh): void { flock($fh, LOCK_UN); fclose($fh); }

function read_items(): array {
    if (!file_exists(DATA_FILE)) return [];
    $fh = fopen(DATA_FILE, 'r');
    flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    unlock($fh);
    $items = json_decode($raw ?: '[]', true);
    return is_array($items) ? $items : [];
}

function body() {
    $b = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($b)) fail('Body must be JSON');
    return $b;
}

function str($v, int $max = 2000): ?string {
    if ($v === null || $v === '' || !is_scalar($v)) return null;
    $s = trim((string)$v);
    return $s === '' ? null : mb_substr($s, 0, $max);
}

function date_or_null($v): ?string {
    $d = str($v, 10);
    return ($d && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
}

function time_or_null($v): ?string {
    $t = str($v, 5);
    return ($t && preg_match('/^\d{2}:\d{2}$/', $t)) ? $t : null;
}

// Only accept links into Gmail itself.
function gmail_url($v): ?string {
    $u = str($v, 500);
    return ($u && str_starts_with($u, 'https://mail.google.com/')) ? $u : null;
}

function pick($v, array $allowed, string $default): string {
    $s = strtolower(str($v) ?? '');
    return in_array($s, $allowed, true) ? $s : $default;
}

// Clean an incoming agent item. Returns [item, error].
function clean_item(array $in): array {
    $id = str($in['id'] ?? null, 200);
    $title = str($in['title'] ?? null, 300);
    if (!$id) return [null, 'missing id'];
    if (!$title) return [null, "item $id: missing title"];
    $child = pick($in['child'] ?? null, CHILDREN, 'unclear');
    $conf = pick($in['confidence'] ?? null, CONFIDENCE, 'medium');
    $src = is_array($in['source'] ?? null) ? $in['source'] : [];
    $atts = [];
    foreach ((is_array($src['attachments'] ?? null) ? $src['attachments'] : []) as $a) {
        if (!is_array($a)) continue;
        $atts[] = [
            'name' => str($a['name'] ?? null, 200),
            'summary' => str($a['summary'] ?? null, 1000),
            'readable' => ($a['readable'] ?? true) !== false,
        ];
    }
    $needs = array_key_exists('needs_check', $in)
        ? (bool)$in['needs_check']
        : ($child === 'unclear' || $conf === 'low');
    return [[
        'id' => $id,
        'title' => $title,
        'child' => $child,
        'child_reason' => str($in['child_reason'] ?? null, 500),
        'type' => pick($in['type'] ?? null, TYPES, 'info'),
        'event_date' => date_or_null($in['event_date'] ?? null),
        'event_time' => time_or_null($in['event_time'] ?? null),
        'due_date' => date_or_null($in['due_date'] ?? null),
        'remind_on' => date_or_null($in['remind_on'] ?? null),
        'prepare' => str($in['prepare'] ?? null, 4000),
        'confidence' => $conf,
        'needs_check' => $needs,
        'check_reason' => str($in['check_reason'] ?? null, 500),
        'confidence_reason' => str($in['confidence_reason'] ?? $in['unsure_about'] ?? null, 500),
        'source' => [
            'gmail_message_id' => str($src['gmail_message_id'] ?? null, 100),
            'gmail_url' => gmail_url($src['gmail_url'] ?? null),
            'subject' => str($src['subject'] ?? null, 300),
            'from' => str($src['from'] ?? null, 200),
            'received_at' => str($src['received_at'] ?? null, 40),
            'attachments' => $atts,
            'body_text' => str($src['body_text'] ?? null, 100000),
        ],
    ], null];
}


// ---- Housekeeping ----
// An item's last date: the later of its event date and due date (null if it has neither).
function last_date(array $it): ?string {
    $d = array_filter([$it['event_date'] ?? null, $it['due_date'] ?? null]);
    if (!$d) return null;
    sort($d);
    return end($d);
}

function today(): string { return date('Y-m-d'); }

// Open items always stay open until a person marks them done or dismissed.
// Completed and dismissed items are deleted 30 days after the later of their
//    last date and the day their status changed, so the list stays about what's coming.
function housekeep(array $items, bool &$changed): array {
    $today = today();
    $cutoff = date('Y-m-d', strtotime("$today -" . KEEP_DAYS . ' days'));
    $keep = [];
    foreach ($items as $it) {
        $last = last_date($it);
        // Items stay open until a person ticks them, even past their date.
        // (Undo the old auto-expiry for any item it moved.)
        if ($it['status'] === 'dismissed' && ($it['status_by'] ?? null) === 'expired') {
            $it['status'] = 'open';
            $it['status_by'] = null;
            $it['status_changed_at'] = now_iso();
            $it['updated_at'] = now_iso();
            $changed = true;
        }
        if ($it['status'] !== 'open') {
            $changedDay = substr((string)($it['status_changed_at'] ?? ''), 0, 10) ?: $today;
            $ref = max($changedDay, $last ?? '');
            if ($ref < $cutoff) { $changed = true; continue; }
        }
        $keep[] = $it;
    }
    return $keep;
}

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) && $_GET['id'] !== '' ? rawurldecode($_GET['id']) : null;

// ---- GET /api/items ----
if ($method === 'GET') {
    [$fh, $items] = load_locked();
    $changed = false;
    $before = $items;
    $items = housekeep($items, $changed);
    if ($changed) {
        save_unlock($fh, $items);
        // Delete stored files of emails that no longer have any item.
        $left = array_flip(array_filter(array_map(fn($i) => $i['source']['gmail_message_id'] ?? null, $items)));
        foreach ($before as $old) {
            $m = safe_msg_id($old['source']['gmail_message_id'] ?? '');
            if ($m && !isset($left[$m])) delete_files($m);
        }
    } else unlock($fh);
    $status = $_GET['status'] ?? null;
    $since = isset($_GET['since']) ? strtotime($_GET['since']) : null;
    if (isset($_GET['since']) && $since === false) fail('since must be an ISO time');
    $items = array_values(array_filter($items, function ($it) use ($status, $since, $id) {
        if ($id !== null && $it['id'] !== $id) return false;
        if ($status && $it['status'] !== $status) return false;
        if (($_GET['feedback'] ?? '') === 'waiting'
            && !array_filter($it['feedback'] ?? [], fn($f) => $f['status'] === 'waiting')) return false;
        if ($since && strtotime($it['updated_at']) < $since) return false;
        return true;
    }));
    // Link stored files: attachments get a url when their file is here; extra files are listed too.
    foreach ($items as &$it) {
        $m = safe_msg_id($it['source']['gmail_message_id'] ?? '');
        $files = $m ? list_files($m) : [];
        $byName = [];
        foreach ($files as $f) $byName[$f['name']] = $f;
        foreach ($it['source']['attachments'] as &$a) {
            $n = safe_file_name($a['name'] ?? '');
            if ($n && isset($byName[$n])) { $a['url'] = $byName[$n]['url']; unset($byName[$n]); }
        }
        unset($a);
        if (isset($byName[BODY_FILE])) {
            if (empty($it['source']['body_text'])) $it['source']['body_url'] = $byName[BODY_FILE]['url'];
            unset($byName[BODY_FILE]);
        }
        foreach ($byName as $f) $it['source']['attachments'][] = ['name' => $f['name'], 'summary' => null, 'readable' => true, 'url' => $f['url']];
    }
    unset($it);
    out(['ok' => true, 'items' => $items, 'server_time' => now_iso()]);
}

// ---- POST /api/items (agent) ----
if ($method === 'POST' && $id === null) {
    $key = $_SERVER['HTTP_X_AGENT_KEY'] ?? '';
    if (!hash_equals(AGENT_KEY, $key)) fail('Wrong or missing X-Agent-Key', 401);
    $b = body();
    $incoming = array_is_list($b) ? $b : ($b['items'] ?? null);
    if (!is_array($incoming)) fail('Body must be an array of items');
    if (count($incoming) > 500) fail('At most 500 items per call');

    [$fh, $items] = load_locked();
    $byId = [];
    foreach ($items as $i => $it) $byId[$it['id']] = $i;
    $created = []; $updated = []; $skipped = []; $errors = [];
    foreach ($incoming as $raw) {
        if (!is_array($raw)) { $errors[] = 'item is not an object'; continue; }
        [$item, $err] = clean_item($raw);
        if ($err) { $errors[] = $err; continue; }
        $now = now_iso();
        if (isset($byId[$item['id']])) {
            $old = $items[$byId[$item['id']]];
            // The agent refreshes details but never overrides what a person decided.
            $merged = array_merge($old, $item);
            $merged['status'] = $old['status'];
            $merged['status_changed_at'] = $old['status_changed_at'] ?? null;
            $merged['status_by'] = $old['status_by'] ?? null;
            if (!empty($old['child_set_by'])) {
                $merged['child'] = $old['child'];
                $merged['needs_check'] = $old['needs_check'];
            }
            $merged['child_set_by'] = $old['child_set_by'] ?? null;
            if (!empty($old['date_set_by'])) {
                // A date a person set on the page wins over the agent's.
                $merged['due_date'] = $old['due_date'];
            }
            $merged['date_set_by'] = $old['date_set_by'] ?? null;
            if (!empty($old['checked_by'])) $merged['needs_check'] = false;
            $merged['checked_by'] = $old['checked_by'] ?? null;
            $merged['created_at'] = $old['created_at'];
            $merged['updated_at'] = $now;
            $items[$byId[$item['id']]] = $merged;
            $updated[] = $item['id'];
        } elseif (last_date($item) && last_date($item) < today()) {
            // Already over: don't add it.
            $skipped[] = $item['id'];
        } else {
            $item += [
                'status' => 'open', 'status_changed_at' => null, 'status_by' => null,
                'child_set_by' => null, 'created_at' => $now, 'updated_at' => $now,
            ];
            $items[] = $item;
            $byId[$item['id']] = count($items) - 1;
            $created[] = $item['id'];
        }
    }
    save_unlock($fh, $items);
    out(['ok' => true, 'created' => $created, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors]);
}

// ---- Feedback for the agent ----
//   POST /api/items/<id>  {"feedback": "text"}                         page: adds a note (status "waiting")
//   POST /api/items/<id>  {"feedback_id": "...", "feedback_status": "applied", "reply": "..."}   agent (X-Agent-Key)
//   GET  /api/items?feedback=waiting                                   items that have waiting feedback
const MAX_FEEDBACK = 20;
if (($method === 'PATCH' || $method === 'POST') && $id !== null) {
    $b0 = json_decode(file_get_contents('php://input') ?: '', true);
    if (is_array($b0) && (array_key_exists('feedback', $b0) || array_key_exists('feedback_id', $b0))) {
        $isAgent = hash_equals(AGENT_KEY, $_SERVER['HTTP_X_AGENT_KEY'] ?? '');
        if (array_key_exists('feedback_id', $b0) && !$isAgent) fail('Only the agent can update feedback', 401);
        [$fh, $items] = load_locked();
        foreach ($items as $i => $it) {
            if ($it['id'] !== $id) continue;
            $fb = $it['feedback'] ?? [];
            if (array_key_exists('feedback', $b0)) {
                $text = str($b0['feedback'], 2000);
                if (!$text) { unlock($fh); fail('feedback is empty'); }
                if (count($fb) >= MAX_FEEDBACK) { unlock($fh); fail('too many notes on this item'); }
                $fb[] = ['id' => 'fb-' . bin2hex(random_bytes(4)), 'text' => $text, 'at' => now_iso(), 'status' => 'waiting', 'reply' => null, 'done_at' => null];
            } else {
                $st = in_array($b0['feedback_status'] ?? '', ['waiting', 'applied', 'not_applied'], true) ? $b0['feedback_status'] : 'applied';
                $hit = false;
                foreach ($fb as &$f) if ($f['id'] === $b0['feedback_id']) {
                    $f['status'] = $st; $f['reply'] = str($b0['reply'] ?? null, 1000); $f['done_at'] = now_iso(); $hit = true;
                }
                unset($f);
                if (!$hit) { unlock($fh); fail('no such feedback_id', 404); }
            }
            $it['feedback'] = $fb;
            $it['updated_at'] = now_iso();
            $items[$i] = $it;
            save_unlock($fh, $items);
            out(['ok' => true, 'item' => $it]);
        }
        unlock($fh);
        fail('no such item', 404);
    }
}

// ---- PATCH /api/items/<id> (page) ----
// POST with an id is accepted too, for hosts that block PATCH.
if (($method === 'PATCH' || $method === 'POST') && $id !== null) {
    $b = body();
    $by = str($b['by'] ?? null, 40) ?? 'someone';
    if (isset($b['status']) && !in_array($b['status'], STATUSES, true)) fail('bad status');
    if (isset($b['child']) && !in_array($b['child'], CHILDREN, true)) fail('bad child');
    $hasDate = array_key_exists('due_date', $b);
    $hasCheck = array_key_exists('needs_check', $b);
    if ($hasDate && $b['due_date'] !== null && !date_or_null($b['due_date'])) fail('due_date must be YYYY-MM-DD');
    if (!isset($b['status']) && !isset($b['child']) && !$hasDate && !$hasCheck) fail('send status, child, due_date or needs_check');

    [$fh, $items] = load_locked();
    foreach ($items as $i => $it) {
        if ($it['id'] !== $id) continue;
        $now = now_iso();
        if (isset($b['status']) && $b['status'] !== $it['status']) {
            $it['status'] = $b['status'];
            $it['status_by'] = $b['status'] === 'open' ? null : $by;
            $it['status_changed_at'] = $now;
        }
        if (isset($b['child'])) {
            $it['child'] = $b['child'];
            $it['child_set_by'] = $by;
            if ($b['child'] !== 'unclear') $it['needs_check'] = false;
        }
        if ($hasDate) {
            $it['due_date'] = date_or_null($b['due_date']);
            $it['date_set_by'] = $by;
            if ($it['due_date']) $it['needs_check'] = false;
        }
        if ($hasCheck) {
            $it['needs_check'] = (bool)$b['needs_check'];
            if (!$it['needs_check']) $it['checked_by'] = $by;
        }
        $it['updated_at'] = $now;
        $items[$i] = $it;
        save_unlock($fh, $items);
        out(['ok' => true, 'item' => $it]);
    }
    unlock($fh);
    fail('no such item', 404);
}

fail('Unsupported request', 405);
