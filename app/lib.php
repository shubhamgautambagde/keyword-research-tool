<?php
declare(strict_types=1);

/* Keyword Research Tool — core library.
   Production: MySQL 8 via config.php (PDO prepared statements).
   Without config.php: clearly-labelled SQLite DEMO with fictional sample data.
   IMPORTANT honesty rule: search volume / CPC / competition are NEVER invented.
   They only ever come from (a) user CSV import, (b) user manual entry, or
   (c) seeded rows explicitly labelled "Sample data (fictional...)".
   Generated keyword suggestions are local rule-based expansions, labelled
   "generated". Missing metrics stay NULL and display as "unknown".
   No keyword-data provider API is connected (see README). */

function app_root(): string { return dirname(__DIR__); }
function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function now_utc(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }
function fmt_utc(DateTimeImmutable $d): string { return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
function valid_tz(string $tz): bool { return in_array($tz, timezone_identifiers_list(), true); }

function load_config(): ?array {
    $f = app_root() . '/config.php';
    if (is_file($f)) { $c = require $f; if (is_array($c)) return $c; }
    return null;
}
function is_demo(): bool { return load_config() === null; }

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = load_config();
    if ($cfg && ($cfg['driver'] ?? '') === 'mysql') {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'], (int)($cfg['port'] ?? 3306), $cfg['database']);
        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
    // Labelled SQLite DEMO fallback (no config.php present).
    $path = getenv('APP_DB_PATH') ?: (app_root() . '/storage/demo.sqlite');
    $fresh = !is_file($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    if ($fresh) { create_schema_sqlite($pdo); seed_demo($pdo); }
    return $pdo;
}

function create_schema_sqlite(PDO $pdo): void {
    $sql = [
    "CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'member', plan TEXT NOT NULL DEFAULT 'free', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS keyword_projects (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, description TEXT DEFAULT '', location TEXT DEFAULT '', language TEXT DEFAULT 'en', currency TEXT DEFAULT 'INR', status TEXT NOT NULL DEFAULT 'active', created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_projects_user ON keyword_projects(user_id, status)",
    "CREATE TABLE IF NOT EXISTS seed_keywords (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, seed TEXT NOT NULL, normalized TEXT NOT NULL, location TEXT DEFAULT '', language TEXT DEFAULT 'en', created_at TEXT NOT NULL, UNIQUE(project_id, normalized))",
    "CREATE TABLE IF NOT EXISTS keyword_groups (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, name TEXT NOT NULL, description TEXT DEFAULT '', is_auto INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, UNIQUE(project_id, name))",
    "CREATE TABLE IF NOT EXISTS keywords (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, seed_id INTEGER, group_id INTEGER, keyword TEXT NOT NULL, normalized TEXT NOT NULL, intent TEXT NOT NULL DEFAULT 'informational', source TEXT NOT NULL DEFAULT 'generated', status TEXT NOT NULL DEFAULT 'active', volume INTEGER, cpc REAL, competition REAL, serp_features TEXT DEFAULT '', metric_source TEXT DEFAULT '', metric_date TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(project_id, normalized))",
    "CREATE INDEX IF NOT EXISTS idx_kw_project ON keywords(project_id, status)",
    "CREATE INDEX IF NOT EXISTS idx_kw_intent ON keywords(project_id, intent)",
    "CREATE TABLE IF NOT EXISTS keyword_metrics (id INTEGER PRIMARY KEY AUTOINCREMENT, keyword_id INTEGER NOT NULL, volume INTEGER, cpc REAL, competition REAL, serp_features TEXT DEFAULT '', source_label TEXT DEFAULT '', source_date TEXT, created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_metrics_kw ON keyword_metrics(keyword_id, id)",
    "CREATE TABLE IF NOT EXISTS saved_lists (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, project_id INTEGER, name TEXT NOT NULL, description TEXT DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS saved_keywords (list_id INTEGER NOT NULL, keyword_id INTEGER NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY(list_id, keyword_id))",
    "CREATE TABLE IF NOT EXISTS provider_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, provider TEXT NOT NULL, purpose TEXT DEFAULT '', status TEXT NOT NULL DEFAULT 'not_connected', detail TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS contact_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL, message TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'stored_not_emailed', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT DEFAULT '', action TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, ip_hash TEXT NOT NULL, created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_rate ON rate_limits(bucket, ip_hash, created_at)",
    ];
    foreach ($sql as $s) $pdo->exec($s);
}

function fetch_one(PDO $pdo, string $sql, array $p = []): ?array {
    $st = $pdo->prepare($sql); $st->execute($p); $r = $st->fetch(); return $r ?: null;
}
function fetch_all(PDO $pdo, string $sql, array $p = []): array {
    $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll();
}
function setting(PDO $pdo, string $k, string $default = ''): string {
    $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?'); $st->execute([$k]);
    $v = $st->fetchColumn(); return $v === false ? $default : (string)$v;
}
function set_setting(PDO $pdo, string $k, string $v): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k,$v]);
    } else {
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k,$v]);
    }
}
function audit(PDO $pdo, string $actor, string $action, string $detail = ''): void {
    $pdo->prepare('INSERT INTO audit_logs (actor,action,detail,created_at) VALUES (?,?,?,?)')
        ->execute([$actor, $action, substr($detail, 0, 500), fmt_utc(now_utc())]);
}
function tx_begin(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('BEGIN IMMEDIATE');
    else $pdo->beginTransaction();
}
function tx_commit(PDO $pdo): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('COMMIT');
    else $pdo->commit();
}
function tx_rollback(PDO $pdo): void {
    try {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('ROLLBACK');
        elseif ($pdo->inTransaction()) $pdo->rollBack();
    } catch (Throwable) {}
}
function rate_limit_ok(PDO $pdo, string $bucket, string $ip, int $maxPerHour): bool {
    $hash = hash('sha256', $ip);
    $since = fmt_utc(now_utc()->modify('-1 hour'));
    $c = fetch_one($pdo, 'SELECT COUNT(*) AS c FROM rate_limits WHERE bucket=? AND ip_hash=? AND created_at>?', [$bucket, $hash, $since]);
    if ((int)$c['c'] >= $maxPerHour) return false;
    $pdo->prepare('INSERT INTO rate_limits (bucket,ip_hash,created_at) VALUES (?,?,?)')->execute([$bucket, $hash, fmt_utc(now_utc())]);
    return true;
}

/* ---------------- Plans / entitlements (sample pricing) ---------------- */
function plan_limits(string $plan): array {
    // Sample limits matching the labelled sample pricing page. Payments are
    // NOT connected; an admin sets plans manually until a gateway is added.
    return match ($plan) {
        'pro'    => ['projects' => 50,  'keywords_per_project' => 20000, 'lists' => 100],
        'agency' => ['projects' => 500, 'keywords_per_project' => 100000, 'lists' => 1000],
        default  => ['projects' => 5,   'keywords_per_project' => 2000,  'lists' => 10],
    };
}

/* ---------------- Keyword text logic (pure, unit-tested) ---------------- */
function normalize_keyword(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/[^\p{L}\p{N}\s\-]/u', ' ', $s) ?? '';
    $s = preg_replace('/\s+/u', ' ', $s) ?? '';
    return trim($s, " -");
}
function kw_tokens(string $s): array {
    $n = normalize_keyword($s);
    return $n === '' ? [] : explode(' ', $n);
}
function stopwords(): array {
    return ['the','a','an','and','or','of','to','for','in','on','with','is','are','how','what','why','when','where','which','can','do','does','i','my','your','me','near','best','top'];
}
/** Dedupe key: folds simple plurals so "coffee beans" ~ "coffee bean". */
function dedupe_key(string $s): string {
    $out = [];
    foreach (kw_tokens($s) as $t) {
        if (mb_strlen($t) > 3 && str_ends_with($t, 'ies')) $t = mb_substr($t, 0, -3) . 'y';
        elseif (mb_strlen($t) > 3 && str_ends_with($t, 'ses')) $t = mb_substr($t, 0, -2);
        elseif (mb_strlen($t) > 2 && str_ends_with($t, 's') && !str_ends_with($t, 'ss')) $t = mb_substr($t, 0, -1);
        $out[] = $t;
    }
    return implode(' ', $out);
}
function classify_intent(string $keyword): string {
    $k = ' ' . normalize_keyword($keyword) . ' ';
    $has = function (array $words) use ($k): bool {
        foreach ($words as $w) if (str_contains($k, ' ' . $w . ' ') || str_contains($k, ' ' . $w . 's ')) return true;
        return false;
    };
    if ($has(['login','log in','sign in','official site','official website','homepage','website','contact number','customer care','app download','download app']))
        return 'navigational';
    if ($has(['buy','price','prices','cost','near me','order','book','booking','hire','discount','coupon','offer','offers','for sale','cheap','rent','rental','purchase','deal','deals','quote','enquiry','inquiry']))
        return 'transactional';
    if ($has(['best','top','review','reviews','vs','versus','alternative','alternatives','compare','comparison','rated','recommendation','recommendations']))
        return 'commercial';
    if ($has(['how','what','why','when','where','which','guide','tips','meaning','example','examples','tutorial','learn','benefits','difference','checklist','ideas','history','definition']))
        return 'informational';
    if ($has(['services','service','software','tool','tools','agency','company','provider','solution','solutions','platform']))
        return 'commercial';
    return 'informational';
}
function intent_label(string $i): string {
    return ['informational'=>'Informational','transactional'=>'Transactional',
            'navigational'=>'Navigational','commercial'=>'Commercial'][$i] ?? ucfirst($i);
}

/**
 * Local rule-based seed expansion. This generates SUGGESTIONS only — it does
 * not query any search engine and produces no volume/CPC data.
 * $cats: subset of ['questions','transactional','commercial','informational',
 * 'longtail','alphabet','location']. Returns list of
 * ['keyword'=>..., 'intent'=>..., 'category'=>...], deduplicated (incl.
 * plural variants), seed itself excluded.
 */
function expand_seed(string $seed, array $cats, string $location = ''): array {
    $seed = normalize_keyword($seed);
    if ($seed === '') return [];
    $loc = normalize_keyword($location);
    $gen = []; // [keyword, category]
    $add = function (string $kw, string $cat) use (&$gen): void { $gen[] = [normalize_keyword($kw), $cat]; };

    if (in_array('questions', $cats, true)) {
        foreach (['how to choose','how to use','how does','what is','what are the benefits of','why is',
                  'when to use','where to buy','which is the best','can i use','how much does','how to start'] as $p) {
            // Grammar is approximate by design; user edits/deletes freely.
            $suffix = str_ends_with($p, 'does') || str_ends_with($p, 'is') ? ' work' : '';
            $add("$p $seed$suffix", 'questions');
        }
        foreach (['faq','questions and answers'] as $s) $add("$seed $s", 'questions');
    }
    if (in_array('transactional', $cats, true)) {
        foreach (['buy','order','book','hire'] as $p) $add("$p $seed online", 'transactional');
        foreach (['price','cost','price list','near me','for sale','discount','coupon code','offers',
                  'cheap','best price','buy online','shop online','free trial','quote'] as $s)
            $add("$seed $s", 'transactional');
        $add("cheap $seed", 'transactional');
    }
    if (in_array('commercial', $cats, true)) {
        foreach (['best','top','best rated'] as $p) $add("$p $seed", 'commercial');
        foreach (['reviews','review','vs alternatives','alternatives','comparison','compare',
                  'pros and cons','which to choose'] as $s) $add("$seed $s", 'commercial');
    }
    if (in_array('informational', $cats, true)) {
        foreach (['guide','tips','tutorial','examples','meaning','benefits','checklist','ideas',
                  'how it works','beginner guide','step by step','best practices','mistakes to avoid'] as $s)
            $add("$seed $s", 'informational');
        $add("what is $seed", 'informational');
        $add("how to $seed", 'informational');
    }
    if (in_array('longtail', $cats, true)) {
        foreach (['for beginners','for small business','for students','for home','for professionals',
                  'for startups','with examples','without experience','step by step guide',
                  'complete guide','ultimate guide','free','online','services','software','tools',
                  'template','checklist pdf','course','training','consultant','agency'] as $s)
            $add("$seed $s", 'longtail');
        foreach (['best','affordable','professional','custom'] as $p) $add("$p $seed services", 'longtail');
    }
    if (in_array('location', $cats, true) && $loc !== '') {
        foreach (["in $loc", "$loc", "near $loc", "best in $loc", "price in $loc", "services in $loc"] as $s)
            $add("$seed $s", 'location');
        $add("best $seed in $loc", 'location');
    }
    if (in_array('alphabet', $cats, true)) {
        foreach (range('a', 'z') as $ch) $add("$seed $ch", 'alphabet');
        foreach (['how','what','why','best','buy'] as $p)
            foreach (range('a', 'e') as $ch) $add("$p $seed $ch", 'alphabet');
    }
    $seen = [dedupe_key($seed) => true];
    $out = [];
    foreach ($gen as [$kw, $cat]) {
        if ($kw === '' || mb_strlen($kw) > 190) continue;
        $dk = dedupe_key($kw);
        if (isset($seen[$dk])) continue;
        $seen[$dk] = true;
        $out[] = ['keyword' => $kw, 'intent' => classify_intent($kw), 'category' => $cat];
    }
    return $out;
}

/* ---------------- Scoring (only from user/sample-supplied metrics) ---------------- */
/**
 * Difficulty 0-100 (higher = harder), or NULL when there is no metric data —
 * missing metrics are reported as unknown, never estimated from nothing.
 * Inputs: competition 0..1 and/or monthly volume, plus keyword length.
 */
function difficulty_score(?int $volume, ?float $competition, string $keyword): ?int {
    if ($volume === null && $competition === null) return null;
    $words = max(1, count(kw_tokens($keyword)));
    $lengthPart = [1 => 15, 2 => 10, 3 => 5][$words] ?? 0;
    if ($competition !== null && $volume !== null) {
        $score = 55 * max(0.0, min(1.0, $competition))
               + 30 * min(1.0, log10($volume + 1) / 6)
               + $lengthPart;
    } elseif ($competition !== null) {
        $score = 85 * max(0.0, min(1.0, $competition)) + $lengthPart;
    } else {
        $score = 85 * min(1.0, log10(($volume ?? 0) + 1) / 6) + $lengthPart;
    }
    return (int)round(max(0.0, min(100.0, $score)));
}
/**
 * Opportunity 0-100 (higher = more attractive), or NULL when volume is
 * unknown. Rewards volume + CPC + buying intent, penalises difficulty.
 */
function opportunity_score(?int $volume, ?float $cpc, ?int $difficulty, string $intent): ?int {
    if ($volume === null) return null;
    $base = 100 * min(1.0, log10($volume + 1) / 6);
    $diff = $difficulty ?? 50;
    $mult = ['transactional' => 1.2, 'commercial' => 1.1, 'informational' => 0.9, 'navigational' => 0.6][$intent] ?? 1.0;
    $cpcBonus = $cpc !== null ? min(10.0, $cpc) : 0.0;
    $score = $base * (1 - $diff / 200) * $mult + $cpcBonus;
    return (int)round(max(0.0, min(100.0, $score)));
}
function score_label(?int $score, string $kind): string {
    if ($score === null) return 'unknown';
    if ($kind === 'difficulty') return $score >= 70 ? 'hard' : ($score >= 40 ? 'medium' : 'easy');
    return $score >= 60 ? 'high' : ($score >= 35 ? 'medium' : 'low');
}
/** Decorate a keyword row with difficulty/opportunity (computed, not stored). */
function with_scores(array $row): array {
    $vol = isset($row['volume']) && $row['volume'] !== null && $row['volume'] !== '' ? (int)$row['volume'] : null;
    $cpc = isset($row['cpc']) && $row['cpc'] !== null && $row['cpc'] !== '' ? (float)$row['cpc'] : null;
    $comp = isset($row['competition']) && $row['competition'] !== null && $row['competition'] !== '' ? (float)$row['competition'] : null;
    $row['volume'] = $vol; $row['cpc'] = $cpc; $row['competition'] = $comp;
    $row['difficulty'] = difficulty_score($vol, $comp, (string)$row['keyword']);
    $row['opportunity'] = opportunity_score($vol, $cpc, $row['difficulty'], (string)$row['intent']);
    $row['word_count'] = count(kw_tokens((string)$row['keyword']));
    return $row;
}

/* ---------------- SERP features (user-entered / imported flags) ---------------- */
function serp_feature_options(): array {
    return ['featured_snippet','people_also_ask','video','images','shopping','local_pack',
            'knowledge_panel','sitelinks','reviews','faq','news','maps'];
}
function parse_serp_features(string $s): array {
    $allowed = serp_feature_options();
    $out = [];
    foreach (preg_split('/[;|]+/', $s) ?: [] as $part) {
        $f = str_replace([' ', '-'], '_', mb_strtolower(trim($part)));
        if ($f !== '' && in_array($f, $allowed, true) && !in_array($f, $out, true)) $out[] = $f;
    }
    // Also accept comma lists inside a quoted CSV cell.
    if (!$out && str_contains($s, ',')) {
        foreach (explode(',', $s) as $part) {
            $f = str_replace([' ', '-'], '_', mb_strtolower(trim($part)));
            if ($f !== '' && in_array($f, $allowed, true) && !in_array($f, $out, true)) $out[] = $f;
        }
    }
    return $out;
}

/* ---------------- Clustering by shared tokens ---------------- */
/**
 * Group keywords by their most-shared significant token (seed tokens and
 * stopwords excluded, so clusters reflect themes like "price", "guide",
 * "near"). Keywords with no shared token land in "Other / long-tail".
 * Returns [groupName => [keyword, ...], ...] sorted by size desc.
 */
function cluster_keywords(array $keywords, array $seedTokens = []): array {
    $exclude = array_flip(array_merge(stopwords(), array_map('normalize_keyword', $seedTokens)));
    $freq = [];
    $tokensOf = [];
    foreach ($keywords as $kw) {
        $toks = [];
        foreach (kw_tokens($kw) as $t) {
            if (isset($exclude[$t]) || mb_strlen($t) < 3 || is_numeric($t)) continue;
            if (!in_array($t, $toks, true)) $toks[] = $t;
        }
        $tokensOf[$kw] = $toks;
        foreach ($toks as $t) $freq[$t] = ($freq[$t] ?? 0) + 1;
    }
    $groups = [];
    foreach ($keywords as $kw) {
        $best = null; $bestFreq = 1; // token must be shared by >=2 keywords
        foreach ($tokensOf[$kw] as $t) {
            if (($freq[$t] ?? 0) > $bestFreq) { $best = $t; $bestFreq = $freq[$t]; }
        }
        $name = $best === null ? 'Other / long-tail' : ucfirst($best);
        $groups[$name][] = $kw;
    }
    uasort($groups, fn($a, $b) => count($b) <=> count($a));
    return $groups;
}

/* ---------------- CSV import / export ---------------- */
/** Parse CSV text into rows keyed by canonical fields. Header row required.
    Aliases: keyword|term|query, volume|search volume|avg monthly searches,
    cpc|avg cpc, competition|competition index, serp_features|serp features,
    group|cluster, intent. Returns ['rows'=>[...], 'errors'=>[...]]. */
function parse_keyword_csv(string $text): array {
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
    $lines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
    $lines = array_values(array_filter($lines, fn($l) => trim($l) !== ''));
    if (!$lines) return ['rows' => [], 'errors' => ['CSV is empty.']];
    $header = str_getcsv(array_shift($lines));
    $aliases = [
        'keyword' => ['keyword','term','query','keywords'],
        'volume' => ['volume','search volume','avg monthly searches','monthly searches','searches'],
        'cpc' => ['cpc','avg cpc','average cpc','cost per click'],
        'competition' => ['competition','competition index','comp'],
        'serp_features' => ['serp_features','serp features','serp','features'],
        'group' => ['group','cluster','group name'],
        'intent' => ['intent'],
    ];
    $col = [];
    foreach ($header as $i => $h) {
        $hn = mb_strtolower(trim((string)$h));
        foreach ($aliases as $field => $names) if (in_array($hn, $names, true)) $col[$field] = $i;
    }
    if (!isset($col['keyword']))
        return ['rows' => [], 'errors' => ['CSV header must include a "keyword" column. Got: ' . implode(', ', $header)]];
    $rows = []; $errors = [];
    foreach ($lines as $n => $line) {
        $cells = str_getcsv($line);
        $get = fn(string $f): string => isset($col[$f]) ? trim((string)($cells[$col[$f]] ?? '')) : '';
        $kw = normalize_keyword($get('keyword'));
        if ($kw === '') { $errors[] = 'Row ' . ($n + 2) . ': empty keyword, skipped.'; continue; }
        $volRaw = str_replace([',', ' '], '', $get('volume'));
        $cpcRaw = str_replace([',', '₹', '$', ' '], '', $get('cpc'));
        $compRaw = str_replace(['%', ' '], '', $get('competition'));
        $volume = null; $cpc = null; $comp = null;
        if ($volRaw !== '') {
            if (!is_numeric($volRaw) || (float)$volRaw < 0) { $errors[] = "Row " . ($n + 2) . " ($kw): invalid volume '$volRaw', treated as unknown."; }
            else $volume = (int)round((float)$volRaw);
        }
        if ($cpcRaw !== '') {
            if (!is_numeric($cpcRaw) || (float)$cpcRaw < 0) { $errors[] = "Row " . ($n + 2) . " ($kw): invalid CPC '$cpcRaw', treated as unknown."; }
            else $cpc = round((float)$cpcRaw, 2);
        }
        if ($compRaw !== '') {
            if (!is_numeric($compRaw)) { $errors[] = "Row " . ($n + 2) . " ($kw): invalid competition '$compRaw', treated as unknown."; }
            else {
                $comp = (float)$compRaw;
                if ($comp > 1) $comp = $comp / 100; // accept 0-100 index
                $comp = max(0.0, min(1.0, $comp));
            }
        }
        $intent = mb_strtolower($get('intent'));
        if (!in_array($intent, ['informational','transactional','navigational','commercial'], true))
            $intent = classify_intent($kw);
        $rows[] = ['keyword' => $kw, 'volume' => $volume, 'cpc' => $cpc, 'competition' => $comp,
                   'serp_features' => parse_serp_features($get('serp_features')),
                   'group' => trim($get('group')), 'intent' => $intent];
    }
    return ['rows' => $rows, 'errors' => $errors];
}
/** Neutralise spreadsheet formula injection in exported cells. */
function csv_safe(string $v): string {
    return ($v !== '' && str_contains('=+-@', $v[0])) ? "'" . $v : $v;
}
function keywords_to_csv(array $rows): string {
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, ['keyword','intent','group','source','volume','cpc','competition','difficulty','opportunity','serp_features','metric_source','metric_date']);
    foreach ($rows as $r) {
        $r = with_scores($r);
        fputcsv($fh, [csv_safe((string)$r['keyword']), $r['intent'], csv_safe((string)($r['group_name'] ?? '')),
            $r['source'], $r['volume'] ?? '', $r['cpc'] ?? '', $r['competition'] ?? '',
            $r['difficulty'] ?? '', $r['opportunity'] ?? '',
            implode(';', parse_serp_features((string)($r['serp_features'] ?? ''))),
            csv_safe((string)($r['metric_source'] ?? '')), $r['metric_date'] ?? '']);
    }
    rewind($fh);
    $csv = stream_get_contents($fh) ?: '';
    fclose($fh);
    return $csv;
}

/* ---------------- Project / keyword services ---------------- */
function own_project(PDO $pdo, int $userId, int $projectId): ?array {
    return fetch_one($pdo, 'SELECT * FROM keyword_projects WHERE id=? AND user_id=?', [$projectId, $userId]);
}
function own_list(PDO $pdo, int $userId, int $listId): ?array {
    return fetch_one($pdo, 'SELECT * FROM saved_lists WHERE id=? AND user_id=?', [$listId, $userId]);
}
function project_keywords(PDO $pdo, int $projectId): array {
    $rows = fetch_all($pdo,
        'SELECT k.*, g.name AS group_name FROM keywords k
         LEFT JOIN keyword_groups g ON g.id = k.group_id
         WHERE k.project_id=? AND k.status=\'active\' ORDER BY k.keyword', [$projectId]);
    return array_map('with_scores', $rows);
}
function ensure_group(PDO $pdo, int $projectId, string $name, int $isAuto = 0): int {
    $name = substr(trim($name), 0, 120);
    $g = fetch_one($pdo, 'SELECT id FROM keyword_groups WHERE project_id=? AND name=?', [$projectId, $name]);
    if ($g) return (int)$g['id'];
    $pdo->prepare('INSERT INTO keyword_groups (project_id,name,is_auto,created_at) VALUES (?,?,?,?)')
        ->execute([$projectId, $name, $isAuto, fmt_utc(now_utc())]);
    return (int)$pdo->lastInsertId();
}
/** Insert generated suggestions; skips exact + plural-variant duplicates.
    Returns ['added'=>n,'skipped'=>n]. Caller enforces plan cap. */
function add_generated_keywords(PDO $pdo, int $projectId, ?int $seedId, array $suggestions, int $cap): array {
    $existing = fetch_all($pdo, 'SELECT normalized FROM keywords WHERE project_id=?', [$projectId]);
    $seen = [];
    foreach ($existing as $r) $seen[dedupe_key($r['normalized'])] = true;
    $count = (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM keywords WHERE project_id=?', [$projectId])['c'];
    $now = fmt_utc(now_utc()); $added = 0; $skipped = 0;
    $ins = $pdo->prepare('INSERT INTO keywords (project_id,seed_id,keyword,normalized,intent,source,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($suggestions as $s) {
        $dk = dedupe_key($s['keyword']);
        if (isset($seen[$dk]) || $count + $added >= $cap) { $skipped++; continue; }
        $seen[$dk] = true;
        $ins->execute([$projectId, $seedId, $s['keyword'], normalize_keyword($s['keyword']), $s['intent'], 'generated', $now, $now]);
        $added++;
    }
    return ['added' => $added, 'skipped' => $skipped];
}
/** Import parsed CSV rows: upsert keyword + metrics with a source label and
    date (metrics are cached per source/date in keyword_metrics history).
    Returns ['inserted'=>n,'updated'=>n,'skipped'=>n]. */
function import_keyword_rows(PDO $pdo, int $projectId, array $rows, string $sourceLabel, string $sourceDate, int $cap): array {
    $existing = [];
    foreach (fetch_all($pdo, 'SELECT id, normalized FROM keywords WHERE project_id=?', [$projectId]) as $r)
        $existing[dedupe_key($r['normalized'])] = (int)$r['id'];
    $count = count($existing);
    $now = fmt_utc(now_utc()); $inserted = 0; $updated = 0; $skipped = 0;
    $seenInFile = [];
    foreach ($rows as $r) {
        $dk = dedupe_key($r['keyword']);
        if (isset($seenInFile[$dk])) { $skipped++; continue; } // duplicate variant in file
        $seenInFile[$dk] = true;
        $groupId = $r['group'] !== '' ? ensure_group($pdo, $projectId, $r['group']) : null;
        $serp = implode(';', $r['serp_features']);
        if (isset($existing[$dk])) {
            $id = $existing[$dk];
            // Only overwrite metrics the import actually provides; blanks stay unknown/existing.
            $cur = fetch_one($pdo, 'SELECT * FROM keywords WHERE id=?', [$id]);
            $pdo->prepare('UPDATE keywords SET intent=?, group_id=COALESCE(?,group_id), volume=?, cpc=?, competition=?,
                           serp_features=?, metric_source=?, metric_date=?, status=\'active\', updated_at=? WHERE id=?')
                ->execute([$r['intent'], $groupId,
                    $r['volume'] ?? $cur['volume'], $r['cpc'] ?? $cur['cpc'], $r['competition'] ?? $cur['competition'],
                    $serp !== '' ? $serp : $cur['serp_features'],
                    $sourceLabel, $sourceDate, $now, $id]);
            $updated++;
        } else {
            if ($count + $inserted >= $cap) { $skipped++; continue; }
            $pdo->prepare('INSERT INTO keywords (project_id,group_id,keyword,normalized,intent,source,volume,cpc,competition,serp_features,metric_source,metric_date,created_at,updated_at)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$projectId, $groupId, $r['keyword'], normalize_keyword($r['keyword']), $r['intent'], 'imported',
                    $r['volume'], $r['cpc'], $r['competition'], $serp, $sourceLabel, $sourceDate, $now, $now]);
            $id = (int)$pdo->lastInsertId();
            $existing[$dk] = $id;
            $inserted++;
        }
        $pdo->prepare('INSERT INTO keyword_metrics (keyword_id,volume,cpc,competition,serp_features,source_label,source_date,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, $r['volume'], $r['cpc'], $r['competition'], $serp, $sourceLabel, $sourceDate, $now]);
    }
    return ['inserted' => $inserted, 'updated' => $updated, 'skipped' => $skipped];
}
/** Re-cluster a project: replaces auto groups, preserves manual group names
    only where a keyword was manually grouped (is_auto=0 groups untouched,
    but auto assignment overwrites group_id for keywords in auto/no group). */
function recluster_project(PDO $pdo, int $projectId): array {
    $seeds = fetch_all($pdo, 'SELECT seed FROM seed_keywords WHERE project_id=?', [$projectId]);
    $seedTokens = [];
    foreach ($seeds as $s) $seedTokens = array_merge($seedTokens, kw_tokens($s['seed']));
    $rows = fetch_all($pdo, 'SELECT k.id, k.keyword, k.group_id, g.is_auto FROM keywords k
                             LEFT JOIN keyword_groups g ON g.id=k.group_id
                             WHERE k.project_id=? AND k.status=\'active\'', [$projectId]);
    $byKeyword = [];
    foreach ($rows as $r) $byKeyword[$r['keyword']] = $r;
    $clusters = cluster_keywords(array_keys($byKeyword), $seedTokens);
    tx_begin($pdo);
    try {
        $pdo->prepare('UPDATE keywords SET group_id=NULL WHERE project_id=? AND group_id IN (SELECT id FROM keyword_groups WHERE project_id=? AND is_auto=1)')
            ->execute([$projectId, $projectId]);
        $pdo->prepare('DELETE FROM keyword_groups WHERE project_id=? AND is_auto=1')->execute([$projectId]);
        foreach ($clusters as $name => $kws) {
            $gid = ensure_group($pdo, $projectId, $name, 1);
            // If a manual group already has this name, ensure_group returns it; mark nothing.
            foreach ($kws as $kw) {
                $r = $byKeyword[$kw];
                if ($r['group_id'] !== null && (int)($r['is_auto'] ?? 1) === 0) continue; // keep manual
                $pdo->prepare('UPDATE keywords SET group_id=?, updated_at=? WHERE id=?')
                    ->execute([$gid, fmt_utc(now_utc()), $r['id']]);
            }
        }
        tx_commit($pdo);
    } catch (Throwable $ex) { tx_rollback($pdo); throw $ex; }
    return array_map('count', $clusters);
}
function project_stats(array $keywords): array {
    $withVol = array_filter($keywords, fn($k) => $k['volume'] !== null);
    $opps = array_filter(array_column($keywords, 'opportunity'), fn($v) => $v !== null);
    $diffs = array_filter(array_column($keywords, 'difficulty'), fn($v) => $v !== null);
    $intents = ['informational' => 0, 'transactional' => 0, 'navigational' => 0, 'commercial' => 0];
    foreach ($keywords as $k) if (isset($intents[$k['intent']])) $intents[$k['intent']]++;
    return [
        'total' => count($keywords),
        'with_metrics' => count($withVol),
        'total_volume' => array_sum(array_column($withVol, 'volume')),
        'avg_opportunity' => $opps ? round(array_sum($opps) / count($opps)) : null,
        'avg_difficulty' => $diffs ? round(array_sum($diffs) / count($diffs)) : null,
        'intents' => $intents,
    ];
}
function run_cron(PDO $pdo): array {
    $del = $pdo->prepare('DELETE FROM rate_limits WHERE created_at < ?');
    $del->execute([fmt_utc(now_utc()->modify('-2 days'))]);
    return ['rate_limits_pruned' => $del->rowCount()];
}

/* ---------------- Demo seed (fictional, labelled sample) ---------------- */
function seed_demo(PDO $pdo): void {
    $now = fmt_utc(now_utc());
    foreach (['business_name' => 'KeywordScope (Sample)', 'timezone' => 'Asia/Kolkata',
              'currency' => 'INR', 'contact_email' => '', 'sample_data' => '1'] as $k => $v)
        set_setting($pdo, $k, $v);
    $ins = function (string $sql, array $p) use ($pdo) { $pdo->prepare($sql)->execute($p); return (int)$pdo->lastInsertId(); };
    $admin = $ins('INSERT INTO users (name,email,password_hash,role,plan,created_at) VALUES (?,?,?,?,?,?)',
        ['Demo Admin', 'admin@example.com', password_hash('Admin@12345', PASSWORD_DEFAULT), 'admin', 'agency', $now]);
    $member = $ins('INSERT INTO users (name,email,password_hash,role,plan,created_at) VALUES (?,?,?,?,?,?)',
        ['Demo Member', 'member@example.com', password_hash('Member@12345', PASSWORD_DEFAULT), 'member', 'pro', $now]);

    // Sample project 1: generated suggestions + SAMPLE metrics (fictional).
    $p1 = $ins('INSERT INTO keyword_projects (user_id,name,description,location,language,currency,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
        [$member, 'Coffee Shop Marketing (Sample)', 'Fictional sample project. Metrics below are sample data, not real search data.', 'India', 'en', 'INR', $now, $now]);
    $seed1 = $ins('INSERT INTO seed_keywords (project_id,seed,normalized,location,language,created_at) VALUES (?,?,?,?,?,?)',
        [$p1, 'coffee shop marketing', 'coffee shop marketing', 'India', 'en', $now]);
    $sug = expand_seed('coffee shop marketing', ['questions','transactional','commercial','informational','longtail','location'], 'India');
    add_generated_keywords($pdo, $p1, $seed1, $sug, 20000);
    // Attach clearly-labelled SAMPLE metrics to a subset (deterministic values).
    $sampleSource = 'Sample data (fictional — not real search data)';
    $rows = fetch_all($pdo, 'SELECT id, keyword FROM keywords WHERE project_id=? ORDER BY keyword', [$p1]);
    $i = 0;
    foreach ($rows as $r) {
        $i++;
        if ($i % 3 !== 0) continue; // leave 2/3 with unknown metrics, on purpose
        $volume = 100 + (($i * 137) % 9000);
        $cpc = round(5 + (($i * 29) % 120) / 2, 2);
        $comp = round((($i * 17) % 90) / 100, 2);
        $serp = $i % 6 === 0 ? 'featured_snippet;people_also_ask' : ($i % 9 === 0 ? 'video;images' : '');
        $pdo->prepare('UPDATE keywords SET volume=?,cpc=?,competition=?,serp_features=?,metric_source=?,metric_date=?,updated_at=? WHERE id=?')
            ->execute([$volume, $cpc, $comp, $serp, $sampleSource, gmdate('Y-m-d'), $now, $r['id']]);
        $pdo->prepare('INSERT INTO keyword_metrics (keyword_id,volume,cpc,competition,serp_features,source_label,source_date,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$r['id'], $volume, $cpc, $comp, $serp, $sampleSource, gmdate('Y-m-d'), $now]);
    }
    recluster_project($pdo, $p1);
    $list = $ins('INSERT INTO saved_lists (user_id,project_id,name,description,created_at,updated_at) VALUES (?,?,?,?,?,?)',
        [$member, $p1, 'Priority picks (Sample)', 'Sample saved list.', $now, $now]);
    $top = fetch_all($pdo, 'SELECT id FROM keywords WHERE project_id=? AND volume IS NOT NULL ORDER BY volume DESC LIMIT 8', [$p1]);
    foreach ($top as $t)
        $pdo->prepare('INSERT INTO saved_keywords (list_id,keyword_id,created_at) VALUES (?,?,?)')->execute([$list, $t['id'], $now]);

    // Sample project 2: suggestions only, all metrics unknown (honest empty state).
    $p2 = $ins('INSERT INTO keyword_projects (user_id,name,description,location,language,currency,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
        [$member, 'Home Fitness (Sample)', 'Sample project with no metrics imported yet — volumes show as unknown.', 'India', 'en', 'INR', $now, $now]);
    $seed2 = $ins('INSERT INTO seed_keywords (project_id,seed,normalized,location,language,created_at) VALUES (?,?,?,?,?,?)',
        [$p2, 'home workout', 'home workout', 'India', 'en', $now]);
    add_generated_keywords($pdo, $p2, $seed2,
        expand_seed('home workout', ['questions','commercial','informational','longtail'], 'India'), 20000);
    recluster_project($pdo, $p2);
    audit($pdo, 'system', 'demo_seeded', 'SQLite demo with fictional sample data');
}
