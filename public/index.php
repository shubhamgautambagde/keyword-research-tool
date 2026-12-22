<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib.php';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
session_start();
if (!empty($_SESSION['uid']) && time() - (int)($_SESSION['last_activity'] ?? time()) > 7200) {
    $_SESSION = []; session_destroy(); session_start();
}
$_SESSION['last_activity'] = time();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self' data:");

$pdo = db();
$route = $_GET['r'] ?? 'home';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function check_csrf(): void {
    if (!hash_equals(csrf_token(), $_POST['csrf'] ?? '')) { http_response_code(419); exit('Invalid CSRF token. Go back and retry.'); }
}
function flash(string $msg, string $type = 'ok'): void { $_SESSION['flash'][] = [$type, $msg]; }
function redirect(string $r, array $q = []): never {
    header('Location: index.php?r=' . $r . ($q ? '&' . http_build_query($q) : '')); exit;
}
function current_user(PDO $pdo): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = fetch_one($pdo, 'SELECT id,name,email,role,plan,is_active FROM users WHERE id=?', [(int)$_SESSION['uid']]);
    return ($u && (int)$u['is_active'] === 1) ? $u : null;
}
$user = current_user($pdo);
function require_login(?array $user): array { if (!$user) redirect('login'); return $user; }
function require_admin(?array $user): array {
    if (!$user) redirect('login');
    if ($user['role'] !== 'admin') { http_response_code(403); exit('Forbidden: admin only.'); }
    return $user;
}
function brand(PDO $pdo): string { return setting($pdo, 'business_name', 'KeywordScope'); }
function not_found(string $what = 'Record'): never { http_response_code(404); exit($what . ' not found.'); }

function fmt_volume(?int $v): string { return $v === null ? '<span class="mut">unknown</span>' : number_format($v); }
function fmt_cpc(?float $v, string $cur): string { return $v === null ? '<span class="mut">unknown</span>' : e($cur) . ' ' . number_format($v, 2); }
function fmt_comp(?float $v): string { return $v === null ? '<span class="mut">unknown</span>' : round($v * 100) . '%'; }
function score_badge(?int $score, string $kind): string {
    if ($score === null) return '<span class="mut">unknown</span>';
    return '<span class="tag ' . e(score_label($score, $kind)) . '">' . $score . ' ' . e(score_label($score, $kind)) . '</span>';
}
function intent_tag(string $i): string { return '<span class="tag intent-' . e($i) . '">' . e(intent_label($i)) . '</span>'; }
function serp_tags(string $s): string {
    $f = parse_serp_features($s);
    if (!$f) return '<span class="mut">—</span>';
    $h = '';
    foreach ($f as $x) $h .= '<span class="tag serp">' . e(str_replace('_', ' ', $x)) . '</span> ';
    return $h;
}
function source_note(array $k): string {
    if (($k['metric_source'] ?? '') === '') return '<span class="mut">no metrics yet</span>';
    return '<small>' . e($k['metric_source']) . ($k['metric_date'] ? ' · ' . e($k['metric_date']) : '') . '</small>';
}
function options_html(array $opts, string $sel): string {
    $h = '';
    foreach ($opts as $v => $label)
        $h .= '<option value="' . e($v) . '"' . ((string)$v === $sel ? ' selected' : '') . '>' . e($label) . '</option>';
    return $h;
}

function layout(PDO $pdo, ?array $user, string $title, string $body): void {
    $demo = is_demo();
    $nav = '<a href="index.php">Home</a><a href="index.php?r=features">Features</a>'
         . '<a href="index.php?r=pricing">Pricing</a><a href="index.php?r=faq">FAQ</a>';
    if ($user) {
        $nav .= '<a href="index.php?r=dashboard">Dashboard</a><a href="index.php?r=projects">Projects</a>'
              . '<a href="index.php?r=lists">Saved lists</a><a href="index.php?r=compare">Compare</a>'
              . '<a href="index.php?r=providers">Data providers</a>';
        if ($user['role'] === 'admin') $nav .= '<a href="index.php?r=admin">Admin</a>';
        $nav .= '<a href="index.php?r=profile">' . e($user['name']) . ' (' . e($user['plan']) . ')</a>'
              . '<form method="post" action="index.php?r=logout" class="inline">' . csrf_field()
              . '<button class="linkbtn">Log out</button></form>';
    } else {
        $nav .= '<a href="index.php?r=login">Log in</a><a class="btn small" href="index.php?r=register">Register</a>';
    }
    $flashes = '';
    foreach ($_SESSION['flash'] ?? [] as [$t, $m]) $flashes .= '<div class="flash ' . e($t) . '">' . e($m) . '</div>';
    $_SESSION['flash'] = [];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . e($title) . ' — ' . e(brand($pdo)) . '</title>'
       . '<meta name="description" content="Keyword research: expand seed keywords, classify intent, cluster terms, import your own volume/CPC data, score opportunity and export.">'
       . '<link rel="stylesheet" href="assets/style.css"></head><body>'
       . '<header><a class="brand" href="index.php">' . e(brand($pdo)) . '</a><nav>' . $nav . '</nav></header><main>'
       . ($demo ? '<div class="banner">DEMO MODE (SQLite fallback, fictional sample data &amp; sample pricing). '
                . 'Production uses MySQL — run <a href="install.php">install.php</a>. '
                . 'Keyword-data APIs (Google Keyword Planner/Ads, third-party SERP), payments and email are <strong>NOT connected</strong>; '
                . 'volumes shown are labelled sample data or your own imports — never live search data.</div>' : '')
       . $flashes . $body
       . '</main><footer><a href="index.php?r=privacy">Privacy</a> · <a href="index.php?r=terms">Terms</a> · '
       . '<a href="index.php?r=contact">Contact</a><br><small>Generated suggestions are local rule-based expansions. '
       . 'Search volume/CPC only come from your imports or labelled sample data.</small></footer>'
       . '<script src="assets/app.js" defer></script></body></html>';
}

/* ---------------- Public pages ---------------- */
function expand_form_html(string $seed = '', string $location = ''): string {
    $cats = ['questions' => 'Questions', 'transactional' => 'Transactional', 'commercial' => 'Commercial / comparison',
             'informational' => 'Informational', 'longtail' => 'Long-tail', 'location' => 'Location', 'alphabet' => 'Alphabet (a–z)'];
    $checks = '';
    foreach ($cats as $v => $label)
        $checks .= '<label class="check"><input type="checkbox" name="cats[]" value="' . e($v) . '"'
                 . ($v !== 'alphabet' ? ' checked' : '') . '> ' . e($label) . '</label>';
    return '<form method="post" action="index.php?r=expand_guest" class="card">' . csrf_field()
        . '<label>Seed keyword <input name="seed" required maxlength="120" value="' . e($seed) . '" placeholder="e.g. coffee shop marketing"></label>'
        . '<label>Location (optional, for location variants) <input name="location" maxlength="80" value="' . e($location) . '" placeholder="e.g. India"></label>'
        . '<fieldset><legend>Suggestion types</legend>' . $checks . '</fieldset>'
        . '<button class="btn">Generate suggestions</button>'
        . '<p><small>Free guest tool. Suggestions are generated locally by modifier/question/long-tail rules — '
        . 'no search engine is queried and no volume data is shown, because no keyword-data provider is connected. '
        . 'Register to save projects, import your own metrics and export.</small></p></form>';
}
function page_home(PDO $pdo, ?array $user): void {
    $body = '<section class="hero"><h1>Keyword research without invented numbers</h1>'
        . '<p>Expand a seed keyword into question, transactional, commercial and long-tail suggestions, '
        . 'classify search intent, cluster terms by theme, then import your own volume/CPC/competition data '
        . '(e.g. a Keyword Planner export) to score difficulty and opportunity honestly.</p></section>'
        . '<h2>Try the seed expander</h2>' . expand_form_html()
        . '<h2>How it works</h2><ol class="steps"><li><strong>Seed + market</strong> — enter a seed, location and language</li>'
        . '<li><strong>Expand &amp; cluster</strong> — local generation, intent labels, token-based clusters</li>'
        . '<li><strong>Import metrics</strong> — your CSV supplies volume/CPC/competition/SERP flags, with source + date kept</li>'
        . '<li><strong>Score, save, export</strong> — difficulty/opportunity from your data; missing metrics stay “unknown”</li></ol>';
    layout($pdo, $user, 'Home', $body);
}
function page_expand_guest(PDO $pdo, ?array $user, string $ip): void {
    if (!rate_limit_ok($pdo, 'guest_expand', $ip, 30)) { flash('Too many requests — please wait a while.', 'err'); redirect('home'); }
    $seed = trim($_POST['seed'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $cats = array_values(array_intersect($_POST['cats'] ?? [], ['questions','transactional','commercial','informational','longtail','location','alphabet']));
    if (normalize_keyword($seed) === '' || !$cats) { flash('Enter a seed keyword and pick at least one suggestion type.', 'err'); redirect('home'); }
    $sug = expand_seed($seed, $cats, $location);
    $rows = '';
    foreach ($sug as $s)
        $rows .= '<tr><td>' . e($s['keyword']) . '</td><td>' . intent_tag($s['intent']) . '</td><td>' . e($s['category'])
               . '</td><td><span class="mut">unknown — import data to score</span></td></tr>';
    $body = '<h1>Suggestions for “' . e(normalize_keyword($seed)) . '”</h1>'
        . '<p>' . count($sug) . ' generated suggestions (deduplicated, incl. plural variants). '
        . 'Volume/CPC are <strong>unknown</strong>: no keyword-data provider is connected, so nothing is invented here.</p>'
        . expand_form_html($seed, $location)
        . '<div class="tablewrap"><table><thead><tr><th>Keyword</th><th>Intent</th><th>Type</th><th>Volume</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody></table></div>'
        . ($user ? '<p><a class="btn" href="index.php?r=projects">Save these in a project</a></p>'
                 : '<p><a class="btn" href="index.php?r=register">Register free to save &amp; score these</a></p>');
    layout($pdo, $user, 'Suggestions', $body);
}
function page_features(PDO $pdo, ?array $user): void {
    $cards = [
        ['Seed expansion', 'Question, transactional, commercial, informational, long-tail, location and alphabet variants generated by transparent local rules.'],
        ['Intent classification', 'Every keyword labelled informational, transactional, navigational or commercial — editable per keyword.'],
        ['Clustering', 'Keywords grouped by shared significant tokens into themes; manual groups are preserved on re-cluster.'],
        ['Your metrics, labelled', 'Import volume/CPC/competition/SERP-feature flags from your own CSV. Source and date are stored with every number; blanks stay unknown.'],
        ['Difficulty & opportunity', 'Scored only from imported/entered metrics. No data, no score — never a made-up estimate dressed as real data.'],
        ['Saved lists & export', 'Shortlist keywords into lists, compare projects, export any selection to CSV with scores and sources.'],
    ];
    $h = '<h1>Features</h1><div class="grid">';
    foreach ($cards as [$t, $d]) $h .= '<article class="card"><h3>' . e($t) . '</h3><p>' . e($d) . '</p></article>';
    $h .= '</div><div class="banner">Not connected: Google Keyword Planner / Google Ads API, third-party keyword &amp; SERP APIs, '
        . 'payments and email. Until the owner connects a provider with their own credentials, metrics come from CSV import or manual entry only.</div>';
    layout($pdo, $user, 'Features', $h);
}
function page_pricing(PDO $pdo, ?array $user): void {
    $plans = [
        ['Free', '₹0', '5 projects · 2,000 keywords/project · 10 saved lists · CSV import/export'],
        ['Pro (sample)', '₹999/mo (sample)', '50 projects · 20,000 keywords/project · 100 saved lists · comparisons'],
        ['Agency (sample)', '₹2,499/mo (sample)', '500 projects · 100,000 keywords/project · 1,000 saved lists'],
    ];
    $h = '<h1>Pricing</h1><p>Sample pricing — replace before go-live. '
       . '<strong>Payments are not connected</strong>, so no plan can be bought online yet; an admin can set a plan manually.</p><div class="grid">';
    foreach ($plans as [$t, $p, $d])
        $h .= '<article class="card"><h3>' . e($t) . '</h3><p><strong>' . e($p) . '</strong></p><p>' . e($d) . '</p></article>';
    layout($pdo, $user, 'Pricing', $h . '</div>');
}
function page_faq(PDO $pdo, ?array $user): void {
    $qa = [
        ['Where does search volume come from?', 'Only from data you import (CSV) or enter manually, or from clearly labelled sample data in the demo. No keyword-data provider is connected yet, so the tool never invents volumes.'],
        ['How are suggestions generated?', 'By local rules: question prefixes, transactional/commercial modifiers, long-tail suffixes, location variants and alphabet expansion, then deduplication (including plural variants) and intent classification.'],
        ['What CSV format should I import?', 'A header row with keyword, and optionally volume, cpc, competition (0–1 or 0–100), serp_features (semicolon-separated), group and intent. A sample file ships in database/sample-import.csv.'],
        ['How is opportunity scored?', 'From your imported volume (log scale), CPC, intent and difficulty. If volume is unknown, opportunity is unknown too.'],
    ];
    $h = '<h1>FAQ</h1>';
    foreach ($qa as [$q, $a]) $h .= '<article class="card"><h3>' . e($q) . '</h3><p>' . e($a) . '</p></article>';
    layout($pdo, $user, 'FAQ', $h);
}
function page_contact(PDO $pdo, ?array $user): void {
    $body = '<h1>Contact</h1><p>Messages are stored in-system for the admin. '
        . '<strong>Email is not connected</strong>, so no email is sent.</p>'
        . '<form method="post" action="index.php?r=contact" class="card narrow">' . csrf_field()
        . '<label>Your name <input name="name" required maxlength="120"></label>'
        . '<label>Email <input name="email" type="email" required maxlength="190"></label>'
        . '<label>Message <textarea name="message" required rows="5" maxlength="3000"></textarea></label>'
        . '<button class="btn">Send message</button></form>';
    layout($pdo, $user, 'Contact', $body);
}
function page_legal(PDO $pdo, ?array $user, string $which): void {
    $title = $which === 'privacy' ? 'Privacy policy' : 'Terms of service';
    layout($pdo, $user, $title, '<h1>' . e($title) . '</h1><div class="card"><p><strong>Placeholder for owner review.</strong> '
        . 'Replace with your reviewed ' . e(strtolower($title)) . ' before go-live. This software stores account details, '
        . 'keyword projects and any metrics you import; it does not sell data or query search engines.</p></div>');
}

/* ---------------- Auth ---------------- */
function page_login(PDO $pdo, ?array $user): void {
    if ($user) redirect('dashboard');
    $demo = is_demo() ? '<p><small>Demo logins: admin@example.com / Admin@12345 · member@example.com / Member@12345</small></p>' : '';
    layout($pdo, $user, 'Log in', '<h1>Log in</h1><form method="post" action="index.php?r=login" class="card narrow">' . csrf_field()
        . '<label>Email <input name="email" type="email" required></label>'
        . '<label>Password <input name="password" type="password" required></label>'
        . '<button class="btn">Log in</button>' . $demo
        . '<p><small>Password reset by email is not connected; ask an admin to reset your password.</small></p></form>');
}
function page_register(PDO $pdo, ?array $user): void {
    if ($user) redirect('dashboard');
    layout($pdo, $user, 'Register', '<h1>Create account</h1><form method="post" action="index.php?r=register" class="card narrow">' . csrf_field()
        . '<label>Name <input name="name" required maxlength="120"></label>'
        . '<label>Email <input name="email" type="email" required maxlength="190"></label>'
        . '<label>Password (10+ characters) <input name="password" type="password" required minlength="10"></label>'
        . '<button class="btn">Register (Free plan)</button></form>');
}
function do_login(PDO $pdo, string $ip): void {
    if (!rate_limit_ok($pdo, 'login', $ip, 10)) { flash('Too many login attempts — wait and retry.', 'err'); redirect('login'); }
    $email = trim($_POST['email'] ?? '');
    $u = fetch_one($pdo, 'SELECT * FROM users WHERE email=?', [$email]);
    if (!$u || (int)$u['is_active'] !== 1 || !password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        flash('Invalid email or password.', 'err'); redirect('login');
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    audit($pdo, $u['email'], 'login');
    redirect('dashboard');
}
function do_register(PDO $pdo, string $ip): void {
    if (!rate_limit_ok($pdo, 'register', $ip, 5)) { flash('Too many registrations from this address — wait and retry.', 'err'); redirect('register'); }
    $name = trim($_POST['name'] ?? ''); $email = trim($_POST['email'] ?? ''); $pass = $_POST['password'] ?? '';
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 10) {
        flash('Enter a name, valid email and a password of 10+ characters.', 'err'); redirect('register');
    }
    if (fetch_one($pdo, 'SELECT id FROM users WHERE email=?', [$email])) {
        flash('An account with that email already exists. Log in instead.', 'err'); redirect('login');
    }
    $pdo->prepare('INSERT INTO users (name,email,password_hash,role,plan,created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), 'member', 'free', fmt_utc(now_utc())]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$pdo->lastInsertId();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    audit($pdo, $email, 'register');
    flash('Welcome! Create your first keyword project.');
    redirect('projects');
}

/* ---------------- Dashboard & projects ---------------- */
function user_projects(PDO $pdo, int $userId): array {
    return fetch_all($pdo,
        'SELECT p.*, (SELECT COUNT(*) FROM keywords k WHERE k.project_id=p.id AND k.status=\'active\') AS kw_count,
                (SELECT COUNT(*) FROM keywords k WHERE k.project_id=p.id AND k.status=\'active\' AND k.volume IS NOT NULL) AS kw_metrics
         FROM keyword_projects p WHERE p.user_id=? ORDER BY p.updated_at DESC', [$userId]);
}
function page_dashboard(PDO $pdo, array $user): void {
    $projects = user_projects($pdo, (int)$user['id']);
    $lists = fetch_all($pdo, 'SELECT * FROM saved_lists WHERE user_id=? ORDER BY updated_at DESC', [(int)$user['id']]);
    $all = [];
    foreach ($projects as $p) $all = array_merge($all, project_keywords($pdo, (int)$p['id']));
    $stats = project_stats($all);
    $limits = plan_limits($user['plan']);
    $top = array_filter($all, fn($k) => $k['opportunity'] !== null);
    usort($top, fn($a, $b) => $b['opportunity'] <=> $a['opportunity']);
    $top = array_slice($top, 0, 8);
    $intentRows = '';
    foreach ($stats['intents'] as $i => $c) $intentRows .= '<tr><td>' . intent_tag($i) . '</td><td>' . $c . '</td></tr>';
    $topRows = '';
    foreach ($top as $k)
        $topRows .= '<tr><td><a href="index.php?r=project&id=' . (int)$k['project_id'] . '">' . e($k['keyword']) . '</a></td>'
            . '<td>' . intent_tag($k['intent']) . '</td><td>' . fmt_volume($k['volume']) . '</td>'
            . '<td>' . score_badge($k['difficulty'], 'difficulty') . '</td><td>' . score_badge($k['opportunity'], 'opportunity') . '</td>'
            . '<td>' . source_note($k) . '</td></tr>';
    $body = '<h1>Dashboard</h1><div class="grid stats">'
        . '<article class="card"><strong>' . count($projects) . ' / ' . $limits['projects'] . '</strong>Projects (' . e($user['plan']) . ' plan)</article>'
        . '<article class="card"><strong>' . $stats['total'] . '</strong>Keywords tracked</article>'
        . '<article class="card"><strong>' . $stats['with_metrics'] . '</strong>With imported metrics</article>'
        . '<article class="card"><strong>' . count($lists) . ' / ' . $limits['lists'] . '</strong>Saved lists</article>'
        . '<article class="card"><strong>' . ($stats['avg_opportunity'] ?? 'unknown') . '</strong>Avg opportunity (known only)</article>'
        . '<article class="card"><strong>' . number_format($stats['total_volume']) . '</strong>Total imported volume</article></div>'
        . '<p><a class="btn" href="index.php?r=project_new">New project</a> <a class="btn ghost" href="index.php?r=projects">All projects</a></p>'
        . '<div class="grid"><article class="card"><h3>Intent breakdown</h3><table><tbody>' . $intentRows . '</tbody></table></article>'
        . '<article class="card"><h3>Data providers</h3><p>Google Keyword Planner/Ads API: <strong>not connected</strong><br>'
        . 'Third-party keyword/SERP APIs: <strong>not connected</strong><br>Payments &amp; email: <strong>not connected</strong></p>'
        . '<p><a href="index.php?r=providers">Provider status &amp; setup notes</a></p></article></div>'
        . '<h2>Top opportunities (from your imported/sample metrics)</h2>'
        . ($topRows ? '<div class="tablewrap"><table><thead><tr><th>Keyword</th><th>Intent</th><th>Volume</th><th>Difficulty</th><th>Opportunity</th><th>Metric source</th></tr></thead><tbody>' . $topRows . '</tbody></table></div>'
                    : '<p>No scored keywords yet — import metrics into a project to see opportunities. Unknown stays unknown until you supply data.</p>');
    layout($pdo, $user, 'Dashboard', $body);
}
function page_projects(PDO $pdo, array $user): void {
    $rows = '';
    foreach (user_projects($pdo, (int)$user['id']) as $p)
        $rows .= '<tr><td><a href="index.php?r=project&id=' . (int)$p['id'] . '">' . e($p['name']) . '</a><br><small>' . e($p['description']) . '</small></td>'
            . '<td>' . e($p['location']) . ' · ' . e($p['language']) . ' · ' . e($p['currency']) . '</td>'
            . '<td>' . (int)$p['kw_count'] . '</td><td>' . (int)$p['kw_metrics'] . '</td>'
            . '<td>' . e(substr($p['updated_at'], 0, 10)) . '</td>'
            . '<td><a href="index.php?r=project_edit&id=' . (int)$p['id'] . '">Edit</a></td></tr>';
    layout($pdo, $user, 'Projects', '<h1>Keyword projects</h1><p><a class="btn" href="index.php?r=project_new">New project</a></p>'
        . ($rows ? '<div class="tablewrap"><table><thead><tr><th>Project</th><th>Market</th><th>Keywords</th><th>With metrics</th><th>Updated</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
                 : '<p>No projects yet. Create one, add a seed keyword, expand it, then import your metrics.</p>'));
}
function project_form_html(?array $p): string {
    return '<form method="post" action="index.php?r=project_save" class="card narrow">' . csrf_field()
        . ($p ? '<input type="hidden" name="id" value="' . (int)$p['id'] . '">' : '')
        . '<label>Project name <input name="name" required maxlength="160" value="' . e($p['name'] ?? '') . '"></label>'
        . '<label>Description <textarea name="description" rows="3" maxlength="1000">' . e($p['description'] ?? '') . '</textarea></label>'
        . '<label>Location / market <input name="location" maxlength="120" value="' . e($p['location'] ?? 'India') . '" placeholder="e.g. India, Maharashtra, United States"></label>'
        . '<label>Language code <input name="language" maxlength="16" value="' . e($p['language'] ?? 'en') . '"></label>'
        . '<label>Currency code (for CPC) <input name="currency" maxlength="8" value="' . e($p['currency'] ?? 'INR') . '"></label>'
        . '<button class="btn">' . ($p ? 'Save project' : 'Create project') . '</button></form>'
        . ($p ? '<form method="post" action="index.php?r=project_delete" data-confirm="Delete this project and all its keywords?">'
              . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
              . '<button class="btn danger">Delete project</button></form>' : '');
}
function do_project_save(PDO $pdo, array $user): void {
    $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    if ($name === '') { flash('Project name is required.', 'err'); redirect('projects'); }
    $vals = [$name, trim($_POST['description'] ?? ''), trim($_POST['location'] ?? ''),
             trim($_POST['language'] ?? 'en') ?: 'en', strtoupper(trim($_POST['currency'] ?? 'INR')) ?: 'INR'];
    if ($id) {
        if (!own_project($pdo, (int)$user['id'], $id)) not_found('Project');
        $pdo->prepare('UPDATE keyword_projects SET name=?,description=?,location=?,language=?,currency=?,updated_at=? WHERE id=? AND user_id=?')
            ->execute([...$vals, fmt_utc(now_utc()), $id, $user['id']]);
        flash('Project saved.');
        redirect('project', ['id' => $id]);
    }
    $limits = plan_limits($user['plan']);
    $count = (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM keyword_projects WHERE user_id=?', [$user['id']])['c'];
    if ($count >= $limits['projects']) {
        flash('Project limit reached for the ' . $user['plan'] . ' plan (' . $limits['projects'] . '). Payments are not connected — ask an admin to change your plan.', 'err');
        redirect('projects');
    }
    $now = fmt_utc(now_utc());
    $pdo->prepare('INSERT INTO keyword_projects (user_id,name,description,location,language,currency,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$user['id'], ...$vals, $now, $now]);
    $newId = (int)$pdo->lastInsertId();
    audit($pdo, $user['email'], 'project_created', $name);
    flash('Project created. Add a seed keyword to expand.');
    redirect('project', ['id' => $newId]);
}

/* ---------------- Project workspace ---------------- */
function filter_keywords(array $keywords, array $f): array {
    $out = [];
    foreach ($keywords as $k) {
        if ($f['q'] !== '' && !str_contains($k['normalized'], normalize_keyword($f['q']))) continue;
        if ($f['intent'] !== '' && $k['intent'] !== $f['intent']) continue;
        if ($f['group'] !== '' && (string)($k['group_id'] ?? '') !== $f['group']) continue;
        if ($f['source'] !== '' && $k['source'] !== $f['source']) continue;
        if ($f['serp'] !== '' && !in_array($f['serp'], parse_serp_features((string)$k['serp_features']), true)) continue;
        if ($f['has_metrics'] === 'yes' && $k['volume'] === null) continue;
        if ($f['has_metrics'] === 'no' && $k['volume'] !== null) continue;
        if ($f['minvol'] !== '' && ($k['volume'] === null || $k['volume'] < (int)$f['minvol'])) continue;
        if ($f['maxdiff'] !== '' && ($k['difficulty'] === null || $k['difficulty'] > (int)$f['maxdiff'])) continue;
        $out[] = $k;
    }
    $sort = in_array($f['sort'], ['keyword','volume','cpc','competition','difficulty','opportunity','word_count'], true) ? $f['sort'] : 'opportunity';
    $dir = $f['dir'] === 'asc' ? 1 : -1;
    usort($out, function ($a, $b) use ($sort, $dir) {
        $av = $a[$sort]; $bv = $b[$sort];
        if ($av === null && $bv === null) return strcmp($a['keyword'], $b['keyword']);
        if ($av === null) return 1;  // unknowns always last
        if ($bv === null) return -1;
        $cmp = is_string($av) ? strcmp($av, $bv) : ($av <=> $bv);
        return $cmp === 0 ? strcmp($a['keyword'], $b['keyword']) : $dir * $cmp;
    });
    return $out;
}
function page_project(PDO $pdo, array $user, int $id): void {
    $p = own_project($pdo, (int)$user['id'], $id) ?? not_found('Project');
    $seeds = fetch_all($pdo, 'SELECT * FROM seed_keywords WHERE project_id=? ORDER BY id', [$id]);
    $groups = fetch_all($pdo, 'SELECT g.*, (SELECT COUNT(*) FROM keywords k WHERE k.group_id=g.id AND k.status=\'active\') AS c
                               FROM keyword_groups g WHERE g.project_id=? ORDER BY c DESC, g.name', [$id]);
    $all = project_keywords($pdo, $id);
    $stats = project_stats($all);
    $f = ['q' => trim($_GET['q'] ?? ''), 'intent' => $_GET['intent'] ?? '', 'group' => $_GET['group'] ?? '',
          'source' => $_GET['source'] ?? '', 'serp' => $_GET['serp'] ?? '', 'has_metrics' => $_GET['has_metrics'] ?? '',
          'minvol' => trim($_GET['minvol'] ?? ''), 'maxdiff' => trim($_GET['maxdiff'] ?? ''),
          'sort' => $_GET['sort'] ?? 'opportunity', 'dir' => $_GET['dir'] ?? 'desc'];
    $filtered = filter_keywords($all, $f);
    $perPage = 50; $pages = max(1, (int)ceil(count($filtered) / $perPage));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $slice = array_slice($filtered, ($page - 1) * $perPage, $perPage);
    $lists = fetch_all($pdo, 'SELECT * FROM saved_lists WHERE user_id=? ORDER BY name', [$user['id']]);

    $seedRows = '';
    foreach ($seeds as $s)
        $seedRows .= '<li>' . e($s['seed']) . ' <small>(' . e($s['location']) . ' · ' . e($s['language']) . ')</small> '
            . '<form method="post" action="index.php?r=seed_delete" class="inline" data-confirm="Remove this seed? Its keywords stay.">'
            . csrf_field() . '<input type="hidden" name="project_id" value="' . $id . '"><input type="hidden" name="seed_id" value="' . (int)$s['id'] . '">'
            . '<button class="linkbtn danger-t">remove</button></form></li>';
    $groupOpts = ['' => 'All groups'];
    foreach ($groups as $g) $groupOpts[(string)$g['id']] = $g['name'] . ' (' . (int)$g['c'] . ')' . ((int)$g['is_auto'] ? ' · auto' : '');
    $serpOpts = ['' => 'Any SERP feature'];
    foreach (serp_feature_options() as $s) $serpOpts[$s] = str_replace('_', ' ', $s);
    $listOpts = ['' => '— new list (name below) —'];
    foreach ($lists as $l) $listOpts[(string)$l['id']] = $l['name'];

    $rows = '';
    foreach ($slice as $k)
        $rows .= '<tr><td><input type="checkbox" name="ids[]" value="' . (int)$k['id'] . '" data-kw="' . e($k['keyword']) . '" aria-label="Select ' . e($k['keyword']) . '"></td>'
            . '<td><a href="index.php?r=keyword&id=' . (int)$k['id'] . '">' . e($k['keyword']) . '</a><br>' . source_note($k) . '</td>'
            . '<td>' . intent_tag($k['intent']) . '</td><td>' . e($k['group_name'] ?? '—') . '</td>'
            . '<td>' . e($k['source']) . '</td><td>' . fmt_volume($k['volume']) . '</td>'
            . '<td>' . fmt_cpc($k['cpc'], $p['currency']) . '</td><td>' . fmt_comp($k['competition']) . '</td>'
            . '<td>' . score_badge($k['difficulty'], 'difficulty') . '</td><td>' . score_badge($k['opportunity'], 'opportunity') . '</td>'
            . '<td>' . serp_tags((string)$k['serp_features']) . '</td></tr>';

    $pager = '';
    if ($pages > 1) {
        $pager = '<div class="pager">';
        for ($i = 1; $i <= $pages; $i++) {
            $q = array_merge($f, ['id' => $id, 'page' => $i]);
            $pager .= $i === $page ? '<strong>' . $i . '</strong>'
                : '<a href="index.php?r=project&' . e(http_build_query($q)) . '">' . $i . '</a>';
        }
        $pager .= '</div>';
    }
    $catChecks = '';
    foreach (['questions','transactional','commercial','informational','longtail','location','alphabet'] as $c)
        $catChecks .= '<label class="check"><input type="checkbox" name="cats[]" value="' . $c . '"' . ($c !== 'alphabet' ? ' checked' : '') . '> ' . ucfirst($c) . '</label>';

    $body = '<h1>' . e($p['name']) . '</h1><p>' . e($p['description']) . '<br><small>Market: ' . e($p['location'])
        . ' · Language: ' . e($p['language']) . ' · CPC currency: ' . e($p['currency']) . '</small></p>'
        . '<div class="grid stats"><article class="card"><strong>' . $stats['total'] . '</strong>Keywords</article>'
        . '<article class="card"><strong>' . $stats['with_metrics'] . '</strong>With volume data</article>'
        . '<article class="card"><strong>' . number_format($stats['total_volume']) . '</strong>Total imported volume</article>'
        . '<article class="card"><strong>' . ($stats['avg_difficulty'] ?? 'unknown') . '</strong>Avg difficulty</article>'
        . '<article class="card"><strong>' . ($stats['avg_opportunity'] ?? 'unknown') . '</strong>Avg opportunity</article>'
        . '<article class="card"><strong>' . count($groups) . '</strong>Groups / clusters</article></div>'
        . '<div class="grid"><article class="card"><h3>Seeds</h3>'
        . ($seedRows ? '<ul>' . $seedRows . '</ul>' : '<p>No seeds yet.</p>')
        . '<form method="post" action="index.php?r=seed_expand">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . $id . '">'
        . '<label>Seed keyword <input name="seed" required maxlength="120" placeholder="e.g. ' . e($p['name']) . '"></label>'
        . '<fieldset><legend>Expand into</legend>' . $catChecks . '</fieldset>'
        . '<button class="btn">Expand seed</button> <small>Local generation only — no provider queried, no volumes invented.</small></form></article>'
        . '<article class="card"><h3>Metrics &amp; tools</h3>'
        . '<p><a class="btn" href="index.php?r=import&id=' . $id . '">Import metrics CSV</a> '
        . '<a class="btn ghost" href="index.php?r=export&type=project&id=' . $id . '">Export all CSV</a></p>'
        . '<form method="post" action="index.php?r=recluster">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . $id . '">'
        . '<button class="btn ghost">Re-cluster by shared tokens</button></form>'
        . '<form method="post" action="index.php?r=keyword_add">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . $id . '">'
        . '<label>Add keyword manually <input name="keyword" maxlength="190" required></label>'
        . '<button class="btn ghost">Add keyword</button></form>'
        . '<p><small>Missing volume/CPC shows as <em>unknown</em> until you import or enter it. '
        . 'Difficulty/opportunity are computed only from supplied metrics.</small></p></article></div>'
        . '<form method="get" class="filters"><input type="hidden" name="r" value="project"><input type="hidden" name="id" value="' . $id . '">'
        . '<label>Search <input name="q" value="' . e($f['q']) . '"></label>'
        . '<label>Intent <select name="intent">' . options_html(['' => 'All intents', 'informational' => 'Informational', 'transactional' => 'Transactional', 'commercial' => 'Commercial', 'navigational' => 'Navigational'], $f['intent']) . '</select></label>'
        . '<label>Group <select name="group">' . options_html($groupOpts, $f['group']) . '</select></label>'
        . '<label>Source <select name="source">' . options_html(['' => 'All sources', 'generated' => 'Generated', 'imported' => 'Imported', 'manual' => 'Manual'], $f['source']) . '</select></label>'
        . '<label>SERP feature <select name="serp">' . options_html($serpOpts, $f['serp']) . '</select></label>'
        . '<label>Metrics <select name="has_metrics">' . options_html(['' => 'Any', 'yes' => 'With volume', 'no' => 'Volume unknown'], $f['has_metrics']) . '</select></label>'
        . '<label>Min volume <input name="minvol" type="number" min="0" value="' . e($f['minvol']) . '"></label>'
        . '<label>Max difficulty <input name="maxdiff" type="number" min="0" max="100" value="' . e($f['maxdiff']) . '"></label>'
        . '<label>Sort by <select name="sort">' . options_html(['opportunity' => 'Opportunity', 'difficulty' => 'Difficulty', 'volume' => 'Volume', 'cpc' => 'CPC', 'competition' => 'Competition', 'keyword' => 'Keyword', 'word_count' => 'Word count'], $f['sort']) . '</select></label>'
        . '<label>Direction <select name="dir">' . options_html(['desc' => 'High → low', 'asc' => 'Low → high'], $f['dir']) . '</select></label>'
        . '<button class="btn">Filter</button></form>'
        . '<p>' . count($filtered) . ' of ' . $stats['total'] . ' keywords shown (unknowns sort last).</p>'
        . '<form method="post" action="index.php?r=bulk"><input type="hidden" name="project_id" value="' . $id . '">' . csrf_field()
        . '<div class="filters"><label>Bulk action <select name="action">'
        . options_html(['save_list' => 'Save to list', 'assign_group' => 'Assign group', 'export' => 'Export selected CSV', 'archive' => 'Archive', 'delete' => 'Delete'], 'save_list')
        . '</select></label><label>List <select name="list_id">' . options_html($listOpts, '') . '</select></label>'
        . '<label>New list name <input name="new_list" maxlength="160"></label>'
        . '<label>Group name <input name="group_name" maxlength="120"></label>'
        . '<button class="btn">Apply to selected</button>'
        . '<button class="btn ghost" type="button" data-copy-selected>Copy selected keywords</button></div>'
        . '<div class="tablewrap"><table><thead><tr><th><input type="checkbox" data-select-all aria-label="Select all"></th>'
        . '<th>Keyword</th><th>Intent</th><th>Group</th><th>Source</th><th>Volume</th><th>CPC</th><th>Competition</th>'
        . '<th>Difficulty</th><th>Opportunity</th><th>SERP features</th></tr></thead><tbody>'
        . ($rows ?: '<tr><td colspan="11">No keywords match. Expand a seed or import a CSV.</td></tr>')
        . '</tbody></table></div></form>' . $pager;
    layout($pdo, $user, $p['name'], $body);
}
function own_keyword(PDO $pdo, array $user, int $keywordId): array {
    $k = fetch_one($pdo, 'SELECT k.*, p.user_id, p.currency, p.name AS project_name, g.name AS group_name
                           FROM keywords k JOIN keyword_projects p ON p.id=k.project_id
                           LEFT JOIN keyword_groups g ON g.id=k.group_id WHERE k.id=?', [$keywordId]);
    if (!$k || (int)$k['user_id'] !== (int)$user['id']) not_found('Keyword');
    return $k;
}
function page_keyword(PDO $pdo, array $user, int $id): void {
    $k = with_scores(own_keyword($pdo, $user, $id));
    $history = fetch_all($pdo, 'SELECT * FROM keyword_metrics WHERE keyword_id=? ORDER BY id DESC LIMIT 20', [$id]);
    $histRows = '';
    foreach ($history as $h)
        $histRows .= '<tr><td>' . e($h['source_date'] ?? '') . '</td><td>' . e($h['source_label']) . '</td>'
            . '<td>' . ($h['volume'] === null ? 'unknown' : number_format((int)$h['volume'])) . '</td>'
            . '<td>' . ($h['cpc'] === null ? 'unknown' : number_format((float)$h['cpc'], 2)) . '</td>'
            . '<td>' . ($h['competition'] === null ? 'unknown' : round((float)$h['competition'] * 100) . '%') . '</td>'
            . '<td>' . serp_tags((string)$h['serp_features']) . '</td></tr>';
    $serpChecks = '';
    $current = parse_serp_features((string)$k['serp_features']);
    foreach (serp_feature_options() as $s)
        $serpChecks .= '<label class="check"><input type="checkbox" name="serp[]" value="' . e($s) . '"'
                     . (in_array($s, $current, true) ? ' checked' : '') . '> ' . e(str_replace('_', ' ', $s)) . '</label>';
    $body = '<p><a href="index.php?r=project&id=' . (int)$k['project_id'] . '">← ' . e($k['project_name']) . '</a></p>'
        . '<h1>' . e($k['keyword']) . '</h1><p>' . intent_tag($k['intent']) . ' · source: ' . e($k['source'])
        . ' · group: ' . e($k['group_name'] ?? '—') . '<br>Difficulty ' . score_badge($k['difficulty'], 'difficulty')
        . ' · Opportunity ' . score_badge($k['opportunity'], 'opportunity') . '<br>' . source_note($k) . '</p>'
        . '<form method="post" action="index.php?r=keyword_save" class="card">' . csrf_field()
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<label>Intent <select name="intent">' . options_html(['informational' => 'Informational', 'transactional' => 'Transactional', 'commercial' => 'Commercial', 'navigational' => 'Navigational'], $k['intent']) . '</select></label>'
        . '<label>Group name (blank = none) <input name="group_name" maxlength="120" value="' . e($k['group_name'] ?? '') . '"></label>'
        . '<label>Monthly volume (blank = unknown) <input name="volume" type="number" min="0" value="' . e($k['volume'] ?? '') . '"></label>'
        . '<label>CPC in ' . e($k['currency']) . ' (blank = unknown) <input name="cpc" type="number" step="0.01" min="0" value="' . e($k['cpc'] ?? '') . '"></label>'
        . '<label>Competition % 0–100 (blank = unknown) <input name="competition_pct" type="number" step="0.1" min="0" max="100" value="'
        . e($k['competition'] === null ? '' : round($k['competition'] * 100, 1)) . '"></label>'
        . '<fieldset><legend>SERP features (observed / imported flags)</legend>' . $serpChecks . '</fieldset>'
        . '<label>Metric source label <input name="metric_source" maxlength="190" value="' . e($k['metric_source'] ?: 'Manual entry') . '"></label>'
        . '<label>Metric date <input name="metric_date" type="date" value="' . e($k['metric_date'] ?? gmdate('Y-m-d')) . '"></label>'
        . '<button class="btn">Save keyword</button></form>'
        . '<form method="post" action="index.php?r=keyword_delete" data-confirm="Delete this keyword?">' . csrf_field()
        . '<input type="hidden" name="id" value="' . $id . '"><button class="btn danger">Delete keyword</button></form>'
        . '<h2>Metric history (by source/date)</h2>'
        . ($histRows ? '<div class="tablewrap"><table><thead><tr><th>Date</th><th>Source</th><th>Volume</th><th>CPC</th><th>Competition</th><th>SERP</th></tr></thead><tbody>' . $histRows . '</tbody></table></div>'
                     : '<p>No metric snapshots yet — import a CSV or enter metrics above.</p>');
    layout($pdo, $user, $k['keyword'], $body);
}
function page_import(PDO $pdo, array $user, int $projectId): void {
    $p = own_project($pdo, (int)$user['id'], $projectId) ?? not_found('Project');
    $body = '<p><a href="index.php?r=project&id=' . $projectId . '">← ' . e($p['name']) . '</a></p>'
        . '<h1>Import metrics CSV</h1>'
        . '<p>Import volume/CPC/competition/SERP flags from your own source (e.g. a Google Keyword Planner export). '
        . 'Existing keywords are updated (blank cells never erase known values); new keywords are added as “imported”. '
        . 'Duplicate and plural-variant rows are deduplicated. Every number keeps the source label and date below.</p>'
        . '<p><a href="index.php?r=import_template">Download CSV template</a> · '
        . 'Columns: <code>keyword,volume,cpc,competition,serp_features,group,intent</code> '
        . '(competition 0–1 or 0–100; serp_features semicolon-separated, e.g. <code>featured_snippet;video</code>).</p>'
        . '<form method="post" enctype="multipart/form-data" action="index.php?r=import" class="card">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . $projectId . '">'
        . '<label>CSV file (max 2 MB) <input type="file" name="csv_file" accept=".csv,.txt,text/csv"></label>'
        . '<label>…or paste CSV <textarea name="csv_text" rows="8" placeholder="keyword,volume,cpc,competition,serp_features,group"></textarea></label>'
        . '<label>Source label <input name="source_label" required maxlength="190" value="CSV import (user-supplied)"></label>'
        . '<label>Source date <input name="source_date" type="date" required value="' . gmdate('Y-m-d') . '"></label>'
        . '<button class="btn">Import</button></form>';
    layout($pdo, $user, 'Import CSV', $body);
}

/* ---------------- Saved lists, compare, profile, providers, admin ---------------- */
function page_lists(PDO $pdo, array $user): void {
    $rows = '';
    foreach (fetch_all($pdo, 'SELECT l.*, (SELECT COUNT(*) FROM saved_keywords s WHERE s.list_id=l.id) AS c
                              FROM saved_lists l WHERE l.user_id=? ORDER BY l.updated_at DESC', [$user['id']]) as $l)
        $rows .= '<tr><td><a href="index.php?r=list&id=' . (int)$l['id'] . '">' . e($l['name']) . '</a><br><small>' . e($l['description']) . '</small></td>'
            . '<td>' . (int)$l['c'] . '</td><td>' . e(substr($l['updated_at'], 0, 10)) . '</td></tr>';
    $body = '<h1>Saved lists</h1>'
        . '<form method="post" action="index.php?r=list_save" class="card narrow">' . csrf_field()
        . '<label>New list name <input name="name" required maxlength="160"></label>'
        . '<label>Description <input name="description" maxlength="500"></label>'
        . '<button class="btn">Create list</button></form>'
        . ($rows ? '<div class="tablewrap"><table><thead><tr><th>List</th><th>Keywords</th><th>Updated</th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
                 : '<p>No lists yet — select keywords in a project and use “Save to list”.</p>');
    layout($pdo, $user, 'Saved lists', $body);
}
function list_keywords(PDO $pdo, int $listId): array {
    $rows = fetch_all($pdo, 'SELECT k.*, g.name AS group_name, p.currency, p.name AS project_name
                             FROM saved_keywords s JOIN keywords k ON k.id=s.keyword_id
                             JOIN keyword_projects p ON p.id=k.project_id
                             LEFT JOIN keyword_groups g ON g.id=k.group_id
                             WHERE s.list_id=? ORDER BY k.keyword', [$listId]);
    return array_map('with_scores', $rows);
}
function page_list(PDO $pdo, array $user, int $id): void {
    $l = own_list($pdo, (int)$user['id'], $id) ?? not_found('List');
    $kws = list_keywords($pdo, $id);
    $stats = project_stats($kws);
    $rows = '';
    foreach ($kws as $k)
        $rows .= '<tr><td><a href="index.php?r=keyword&id=' . (int)$k['id'] . '">' . e($k['keyword']) . '</a><br><small>'
            . e($k['project_name']) . '</small></td><td>' . intent_tag($k['intent']) . '</td><td>' . e($k['group_name'] ?? '—') . '</td>'
            . '<td>' . fmt_volume($k['volume']) . '</td><td>' . score_badge($k['difficulty'], 'difficulty') . '</td>'
            . '<td>' . score_badge($k['opportunity'], 'opportunity') . '</td><td>' . source_note($k) . '</td>'
            . '<td><form method="post" action="index.php?r=list_remove" class="inline">' . csrf_field()
            . '<input type="hidden" name="list_id" value="' . $id . '"><input type="hidden" name="keyword_id" value="' . (int)$k['id'] . '">'
            . '<button class="linkbtn danger-t">remove</button></form></td></tr>';
    $body = '<h1>' . e($l['name']) . '</h1><p>' . e($l['description']) . '</p>'
        . '<div class="grid stats"><article class="card"><strong>' . $stats['total'] . '</strong>Keywords</article>'
        . '<article class="card"><strong>' . number_format($stats['total_volume']) . '</strong>Total imported volume</article>'
        . '<article class="card"><strong>' . ($stats['avg_opportunity'] ?? 'unknown') . '</strong>Avg opportunity</article></div>'
        . '<p><a class="btn" href="index.php?r=export&type=list&id=' . $id . '">Export list CSV</a></p>'
        . '<form method="post" action="index.php?r=list_save" class="card narrow">' . csrf_field()
        . '<input type="hidden" name="id" value="' . $id . '"><label>Name <input name="name" required maxlength="160" value="' . e($l['name']) . '"></label>'
        . '<label>Description <input name="description" maxlength="500" value="' . e($l['description']) . '"></label>'
        . '<button class="btn ghost">Rename</button></form>'
        . '<form method="post" action="index.php?r=list_delete" data-confirm="Delete this list? Keywords stay in their projects.">' . csrf_field()
        . '<input type="hidden" name="id" value="' . $id . '"><button class="btn danger">Delete list</button></form>'
        . ($rows ? '<div class="tablewrap"><table><thead><tr><th>Keyword</th><th>Intent</th><th>Group</th><th>Volume</th><th>Difficulty</th><th>Opportunity</th><th>Source</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>'
                 : '<p>This list is empty.</p>');
    layout($pdo, $user, $l['name'], $body);
}
function page_compare(PDO $pdo, array $user): void {
    $projects = user_projects($pdo, (int)$user['id']);
    $opts = ['' => '— choose project —'];
    foreach ($projects as $p) $opts[(string)$p['id']] = $p['name'];
    $aId = (int)($_GET['a'] ?? 0); $bId = (int)($_GET['b'] ?? 0);
    $body = '<h1>Compare projects</h1><form method="get" class="filters"><input type="hidden" name="r" value="compare">'
        . '<label>Project A <select name="a">' . options_html($opts, (string)$aId) . '</select></label>'
        . '<label>Project B <select name="b">' . options_html($opts, (string)$bId) . '</select></label>'
        . '<button class="btn">Compare</button></form>';
    if ($aId && $bId && $aId !== $bId) {
        $pa = own_project($pdo, (int)$user['id'], $aId) ?? not_found('Project');
        $pb = own_project($pdo, (int)$user['id'], $bId) ?? not_found('Project');
        $ka = project_keywords($pdo, $aId); $kb = project_keywords($pdo, $bId);
        $sa = project_stats($ka); $sb = project_stats($kb);
        $setA = array_column($ka, 'normalized'); $setB = array_column($kb, 'normalized');
        $overlap = array_values(array_intersect($setA, $setB));
        $metric = function (string $label, $va, $vb): string {
            return '<tr><td>' . e($label) . '</td><td>' . e($va ?? 'unknown') . '</td><td>' . e($vb ?? 'unknown') . '</td></tr>';
        };
        $body .= '<div class="tablewrap"><table><thead><tr><th>Metric</th><th>' . e($pa['name']) . '</th><th>' . e($pb['name']) . '</th></tr></thead><tbody>'
            . $metric('Keywords', $sa['total'], $sb['total'])
            . $metric('With volume data', $sa['with_metrics'], $sb['with_metrics'])
            . $metric('Total imported volume', number_format($sa['total_volume']), number_format($sb['total_volume']))
            . $metric('Avg difficulty', $sa['avg_difficulty'], $sb['avg_difficulty'])
            . $metric('Avg opportunity', $sa['avg_opportunity'], $sb['avg_opportunity'])
            . $metric('Informational', $sa['intents']['informational'], $sb['intents']['informational'])
            . $metric('Transactional', $sa['intents']['transactional'], $sb['intents']['transactional'])
            . $metric('Commercial', $sa['intents']['commercial'], $sb['intents']['commercial'])
            . $metric('Navigational', $sa['intents']['navigational'], $sb['intents']['navigational'])
            . '</tbody></table></div>'
            . '<h2>Overlap (' . count($overlap) . ' shared keywords)</h2>'
            . ($overlap ? '<p>' . e(implode(', ', array_slice($overlap, 0, 50))) . (count($overlap) > 50 ? ' …' : '') . '</p>'
                        : '<p>No shared keywords between these projects.</p>')
            . '<p><small>Volumes are only as real as the data you imported; check each project\'s metric sources.</small></p>';
    } elseif ($aId && $aId === $bId) {
        $body .= '<p>Choose two different projects.</p>';
    }
    layout($pdo, $user, 'Compare', $body);
}
function page_profile(PDO $pdo, array $user): void {
    $limits = plan_limits($user['plan']);
    $body = '<h1>Profile</h1><p>' . e($user['email']) . ' · role: ' . e($user['role']) . ' · plan: <strong>' . e($user['plan']) . '</strong>'
        . ' (limits: ' . $limits['projects'] . ' projects, ' . number_format($limits['keywords_per_project']) . ' keywords/project, '
        . $limits['lists'] . ' lists). Payments are not connected — plan changes are done by an admin.</p>'
        . '<form method="post" action="index.php?r=profile_save" class="card narrow">' . csrf_field()
        . '<label>Name <input name="name" required maxlength="120" value="' . e($user['name']) . '"></label>'
        . '<button class="btn">Save profile</button></form>'
        . '<form method="post" action="index.php?r=password_save" class="card narrow">' . csrf_field()
        . '<label>Current password <input name="current" type="password" required></label>'
        . '<label>New password (10+ characters) <input name="new" type="password" required minlength="10"></label>'
        . '<button class="btn">Change password</button></form>';
    layout($pdo, $user, 'Profile', $body);
}
function page_providers(PDO $pdo, array $user): void {
    $cards = [
        ['Google Keyword Planner / Google Ads API', 'Real search volume, CPC and competition by location/language. Needs the owner\'s Google Ads account, developer token and OAuth credentials.'],
        ['Third-party keyword & SERP APIs', 'Suggestions, difficulty and SERP features from a provider you contract with. Needs the owner\'s API key and a check of the provider\'s terms/rate limits.'],
        ['Payments', 'Paid plans via an owner-selected gateway with verified webhooks. No checkout exists until then; sample pricing only.'],
        ['Email', 'Password reset and notifications via the owner\'s SMTP/provider. Until then, admins reset passwords and contact messages stay in-system.'],
    ];
    $h = '<h1>Data providers</h1><p>Nothing below is connected, and nothing pretends to be: no live volumes, '
       . 'rankings or SERP data are fetched or faked. Metrics come from your CSV imports/manual entry, with source labels.</p><div class="grid">';
    foreach ($cards as [$t, $d])
        $h .= '<article class="card"><h3>' . e($t) . '</h3><p><span class="tag hard">not connected</span></p><p>' . e($d) . '</p></article>';
    $h .= '</div><form method="post" action="index.php?r=provider_request" class="card narrow">' . csrf_field()
        . '<h3>Record a connection request</h3><p><small>Stored for the admin as “not_connected” — this does not connect anything or test any key. '
        . 'Never paste API secrets here.</small></p>'
        . '<label>Provider <select name="provider">' . options_html([
            'google_keyword_planner' => 'Google Keyword Planner / Ads API',
            'third_party_keyword_api' => 'Third-party keyword API',
            'serp_api' => 'SERP API', 'payments' => 'Payments', 'email' => 'Email'], '') . '</select></label>'
        . '<label>Purpose <input name="purpose" maxlength="300" placeholder="e.g. monthly volume for India/en"></label>'
        . '<button class="btn">Record request</button></form>';
    layout($pdo, $user, 'Data providers', $h);
}
function page_admin(PDO $pdo, array $user): void {
    $counts = [
        'Users' => (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM users')['c'],
        'Projects' => (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM keyword_projects')['c'],
        'Keywords' => (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM keywords')['c'],
        'Saved lists' => (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM saved_lists')['c'],
        'Provider requests (not connected)' => (int)fetch_one($pdo, "SELECT COUNT(*) AS c FROM provider_requests WHERE status='not_connected'")['c'],
        'Contact messages (stored, not emailed)' => (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM contact_messages')['c'],
    ];
    $body = '<h1>Admin</h1><div class="grid stats">';
    foreach ($counts as $k => $v) $body .= '<article class="card"><strong>' . $v . '</strong>' . e($k) . '</article>';
    $body .= '</div><h2>Users, roles &amp; plans</h2><div class="tablewrap"><table><thead><tr><th>User</th><th>Role</th><th>Plan</th><th>Active</th><th>Reset password</th><th></th></tr></thead><tbody>';
    foreach (fetch_all($pdo, 'SELECT * FROM users ORDER BY id') as $u)
        $body .= '<tr><td>' . e($u['name']) . '<br><small>' . e($u['email']) . '</small></td>'
            . '<td><form method="post" action="index.php?r=admin_user">' . csrf_field()
            . '<input type="hidden" name="id" value="' . (int)$u['id'] . '">'
            . '<select name="role">' . options_html(['member' => 'member', 'admin' => 'admin'], $u['role']) . '</select></td>'
            . '<td><select name="plan">' . options_html(['free' => 'free', 'pro' => 'pro', 'agency' => 'agency'], $u['plan']) . '</select></td>'
            . '<td><label class="check"><input type="checkbox" name="is_active" value="1"' . ((int)$u['is_active'] ? ' checked' : '') . '> active</label></td>'
            . '<td><input name="new_password" type="password" placeholder="optional, 10+ chars"></td>'
            . '<td><button class="btn small">Save</button></form></td></tr>';
    $body .= '</tbody></table></div><h2>Site settings</h2>'
        . '<form method="post" action="index.php?r=admin_settings" class="card narrow">' . csrf_field()
        . '<label>Brand / site name <input name="business_name" maxlength="120" value="' . e(brand($pdo)) . '"></label>'
        . '<label>Default currency <input name="currency" maxlength="8" value="' . e(setting($pdo, 'currency', 'INR')) . '"></label>'
        . '<label>Timezone <input name="timezone" maxlength="64" value="' . e(setting($pdo, 'timezone', 'Asia/Kolkata')) . '"></label>'
        . '<label>Contact email (display only; email not connected) <input name="contact_email" maxlength="190" value="' . e(setting($pdo, 'contact_email')) . '"></label>'
        . '<button class="btn">Save settings</button></form>';
    $body .= '<h2>Provider requests</h2>';
    $reqs = fetch_all($pdo, 'SELECT * FROM provider_requests ORDER BY id DESC LIMIT 20');
    if ($reqs) {
        $body .= '<div class="tablewrap"><table><thead><tr><th>When</th><th>Provider</th><th>Purpose</th><th>Status</th></tr></thead><tbody>';
        foreach ($reqs as $r) $body .= '<tr><td>' . e($r['created_at']) . '</td><td>' . e($r['provider']) . '</td><td>' . e($r['purpose']) . '</td><td>' . e($r['status']) . '</td></tr>';
        $body .= '</tbody></table></div>';
    } else $body .= '<p>None recorded.</p>';
    $body .= '<h2>Contact messages</h2>';
    $msgs = fetch_all($pdo, 'SELECT * FROM contact_messages ORDER BY id DESC LIMIT 20');
    if ($msgs) {
        foreach ($msgs as $m) $body .= '<article class="card"><strong>' . e($m['name']) . '</strong> &lt;' . e($m['email']) . '&gt; '
            . '<small>' . e($m['created_at']) . ' · ' . e($m['status']) . '</small><p>' . e($m['message']) . '</p></article>';
    } else $body .= '<p>None.</p>';
    $body .= '<h2>Audit log</h2><div class="tablewrap"><table><thead><tr><th>When (UTC)</th><th>Actor</th><th>Action</th><th>Detail</th></tr></thead><tbody>';
    foreach (fetch_all($pdo, 'SELECT * FROM audit_logs ORDER BY id DESC LIMIT 30') as $a)
        $body .= '<tr><td>' . e($a['created_at']) . '</td><td>' . e($a['actor']) . '</td><td>' . e($a['action']) . '</td><td>' . e($a['detail']) . '</td></tr>';
    $body .= '</tbody></table></div>';
    layout($pdo, $user, 'Admin', $body);
}

/* ---------------- Actions ---------------- */
function send_csv(string $filename, string $csv): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $csv; exit;
}
function do_export(PDO $pdo, array $user): void {
    $type = $_GET['type'] ?? ''; $id = (int)($_GET['id'] ?? 0);
    if ($type === 'project') {
        $p = own_project($pdo, (int)$user['id'], $id) ?? not_found('Project');
        send_csv('keywords-project-' . $id . '.csv', keywords_to_csv(project_keywords($pdo, $id)));
    }
    if ($type === 'list') {
        own_list($pdo, (int)$user['id'], $id) ?? not_found('List');
        send_csv('keywords-list-' . $id . '.csv', keywords_to_csv(list_keywords($pdo, $id)));
    }
    not_found('Export');
}
function do_seed_expand(PDO $pdo, array $user): void {
    $projectId = (int)($_POST['project_id'] ?? 0);
    $p = own_project($pdo, (int)$user['id'], $projectId) ?? not_found('Project');
    $seed = normalize_keyword($_POST['seed'] ?? '');
    $cats = array_values(array_intersect($_POST['cats'] ?? [], ['questions','transactional','commercial','informational','longtail','location','alphabet']));
    if ($seed === '' || !$cats) { flash('Enter a seed and pick at least one expansion type.', 'err'); redirect('project', ['id' => $projectId]); }
    $existing = fetch_one($pdo, 'SELECT id FROM seed_keywords WHERE project_id=? AND normalized=?', [$projectId, $seed]);
    if ($existing) $seedId = (int)$existing['id'];
    else {
        $pdo->prepare('INSERT INTO seed_keywords (project_id,seed,normalized,location,language,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$projectId, $seed, $seed, $p['location'], $p['language'], fmt_utc(now_utc())]);
        $seedId = (int)$pdo->lastInsertId();
    }
    $cap = plan_limits($user['plan'])['keywords_per_project'];
    $res = add_generated_keywords($pdo, $projectId, $seedId, expand_seed($seed, $cats, (string)$p['location']), $cap);
    $clusters = recluster_project($pdo, $projectId);
    $pdo->prepare('UPDATE keyword_projects SET updated_at=? WHERE id=?')->execute([fmt_utc(now_utc()), $projectId]);
    audit($pdo, $user['email'], 'seed_expanded', "$seed +{$res['added']} -{$res['skipped']} dup/cap");
    flash("Expanded “$seed”: {$res['added']} suggestions added, {$res['skipped']} duplicates/over-cap skipped, "
        . count($clusters) . ' clusters. Volumes remain unknown until you import metrics.');
    redirect('project', ['id' => $projectId]);
}
function do_import(PDO $pdo, array $user): void {
    $projectId = (int)($_POST['project_id'] ?? 0);
    own_project($pdo, (int)$user['id'], $projectId) ?? not_found('Project');
    $text = trim($_POST['csv_text'] ?? '');
    if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        if ((int)$_FILES['csv_file']['size'] > 2 * 1024 * 1024) { flash('CSV file exceeds 2 MB.', 'err'); redirect('import', ['id' => $projectId]); }
        $ext = strtolower(pathinfo($_FILES['csv_file']['name'] ?? '', PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt'], true)) { flash('Only .csv/.txt uploads are accepted.', 'err'); redirect('import', ['id' => $projectId]); }
        $text = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
    }
    if ($text === '') { flash('Upload a CSV file or paste CSV text.', 'err'); redirect('import', ['id' => $projectId]); }
    $source = trim($_POST['source_label'] ?? '') ?: 'CSV import (user-supplied)';
    $date = $_POST['source_date'] ?? gmdate('Y-m-d');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = gmdate('Y-m-d');
    $parsed = parse_keyword_csv($text);
    if (!$parsed['rows']) {
        flash('Nothing imported. ' . implode(' ', array_slice($parsed['errors'], 0, 3)), 'err');
        redirect('import', ['id' => $projectId]);
    }
    $cap = plan_limits($user['plan'])['keywords_per_project'];
    tx_begin($pdo);
    try {
        $res = import_keyword_rows($pdo, $projectId, $parsed['rows'], substr($source, 0, 190), $date, $cap);
        tx_commit($pdo);
    } catch (Throwable $ex) { tx_rollback($pdo); flash('Import failed: ' . $ex->getMessage(), 'err'); redirect('import', ['id' => $projectId]); }
    recluster_project($pdo, $projectId);
    audit($pdo, $user['email'], 'csv_import', "project $projectId +{$res['inserted']} ~{$res['updated']} -{$res['skipped']} src=$source");
    $msg = "Import complete: {$res['inserted']} inserted, {$res['updated']} updated, {$res['skipped']} skipped (duplicates/over-cap). Source: $source ($date).";
    if ($parsed['errors']) $msg .= ' Warnings: ' . implode(' ', array_slice($parsed['errors'], 0, 3));
    flash($msg, $parsed['errors'] ? 'err' : 'ok');
    redirect('project', ['id' => $projectId]);
}
function do_bulk(PDO $pdo, array $user): void {
    $projectId = (int)($_POST['project_id'] ?? 0);
    own_project($pdo, (int)$user['id'], $projectId) ?? not_found('Project');
    $ids = array_values(array_unique(array_map('intval', $_POST['ids'] ?? [])));
    if (!$ids) { flash('Select at least one keyword first.', 'err'); redirect('project', ['id' => $projectId]); }
    // Ownership/IDOR: only ids that belong to this user's project survive.
    $in = implode(',', array_fill(0, count($ids), '?'));
    $valid = array_column(fetch_all($pdo, "SELECT id FROM keywords WHERE project_id=? AND id IN ($in)", [$projectId, ...$ids]), 'id');
    $valid = array_map('intval', $valid);
    if (!$valid) { flash('None of the selected keywords belong to this project.', 'err'); redirect('project', ['id' => $projectId]); }
    $action = $_POST['action'] ?? '';
    if ($action === 'export') {
        $rows = fetch_all($pdo, 'SELECT k.*, g.name AS group_name FROM keywords k LEFT JOIN keyword_groups g ON g.id=k.group_id
                                 WHERE k.project_id=? AND k.id IN (' . implode(',', array_fill(0, count($valid), '?')) . ') ORDER BY k.keyword',
                          [$projectId, ...$valid]);
        send_csv('keywords-selected.csv', keywords_to_csv($rows));
    }
    if ($action === 'save_list') {
        $listId = (int)($_POST['list_id'] ?? 0);
        if ($listId) { own_list($pdo, (int)$user['id'], $listId) ?? not_found('List'); }
        else {
            $name = trim($_POST['new_list'] ?? '');
            if ($name === '') { flash('Choose a list or enter a new list name.', 'err'); redirect('project', ['id' => $projectId]); }
            $limits = plan_limits($user['plan']);
            $count = (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM saved_lists WHERE user_id=?', [$user['id']])['c'];
            if ($count >= $limits['lists']) { flash('Saved-list limit reached for your plan.', 'err'); redirect('project', ['id' => $projectId]); }
            $now = fmt_utc(now_utc());
            $pdo->prepare('INSERT INTO saved_lists (user_id,project_id,name,created_at,updated_at) VALUES (?,?,?,?,?)')
                ->execute([$user['id'], $projectId, $name, $now, $now]);
            $listId = (int)$pdo->lastInsertId();
        }
        $added = 0;
        foreach ($valid as $kid) {
            if (fetch_one($pdo, 'SELECT 1 AS x FROM saved_keywords WHERE list_id=? AND keyword_id=?', [$listId, $kid])) continue;
            $pdo->prepare('INSERT INTO saved_keywords (list_id,keyword_id,created_at) VALUES (?,?,?)')
                ->execute([$listId, $kid, fmt_utc(now_utc())]);
            $added++;
        }
        flash("$added keyword(s) saved to list.");
        redirect('list', ['id' => $listId]);
    }
    if ($action === 'assign_group') {
        $name = trim($_POST['group_name'] ?? '');
        if ($name === '') { flash('Enter a group name.', 'err'); redirect('project', ['id' => $projectId]); }
        $gid = ensure_group($pdo, $projectId, $name, 0);
        foreach ($valid as $kid)
            $pdo->prepare('UPDATE keywords SET group_id=?, updated_at=? WHERE id=? AND project_id=?')
                ->execute([$gid, fmt_utc(now_utc()), $kid, $projectId]);
        flash(count($valid) . " keyword(s) assigned to group “$name” (manual group, preserved on re-cluster).");
        redirect('project', ['id' => $projectId]);
    }
    if ($action === 'archive' || $action === 'delete') {
        foreach ($valid as $kid) {
            if ($action === 'archive')
                $pdo->prepare("UPDATE keywords SET status='archived', updated_at=? WHERE id=? AND project_id=?")
                    ->execute([fmt_utc(now_utc()), $kid, $projectId]);
            else {
                $pdo->prepare('DELETE FROM saved_keywords WHERE keyword_id=?')->execute([$kid]);
                $pdo->prepare('DELETE FROM keyword_metrics WHERE keyword_id=?')->execute([$kid]);
                $pdo->prepare('DELETE FROM keywords WHERE id=? AND project_id=?')->execute([$kid, $projectId]);
            }
        }
        flash(count($valid) . ' keyword(s) ' . ($action === 'archive' ? 'archived.' : 'deleted.'));
        redirect('project', ['id' => $projectId]);
    }
    flash('Unknown bulk action.', 'err');
    redirect('project', ['id' => $projectId]);
}

/* ---------------- Router ---------------- */
if ($method === 'POST') {
    check_csrf();
    switch ($route) {
        case 'login': do_login($pdo, $ip);
        case 'register': do_register($pdo, $ip);
        case 'logout':
            $_SESSION = []; session_destroy(); header('Location: index.php'); exit;
        case 'expand_guest': page_expand_guest($pdo, $user, $ip); exit;
        case 'contact':
            if (!rate_limit_ok($pdo, 'contact', $ip, 5)) { flash('Too many messages — wait and retry.', 'err'); redirect('contact'); }
            $name = trim($_POST['name'] ?? ''); $email = trim($_POST['email'] ?? ''); $msg = trim($_POST['message'] ?? '');
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $msg === '') {
                flash('Enter your name, a valid email and a message.', 'err'); redirect('contact');
            }
            $pdo->prepare('INSERT INTO contact_messages (name,email,message,created_at) VALUES (?,?,?,?)')
                ->execute([$name, $email, substr($msg, 0, 3000), fmt_utc(now_utc())]);
            flash('Message stored for the admin. (Email is not connected, so nothing was emailed.)');
            redirect('contact');
        case 'project_save': do_project_save($pdo, require_login($user));
        case 'project_delete':
            $u = require_login($user); $id = (int)($_POST['id'] ?? 0);
            own_project($pdo, (int)$u['id'], $id) ?? not_found('Project');
            $kids = array_column(fetch_all($pdo, 'SELECT id FROM keywords WHERE project_id=?', [$id]), 'id');
            tx_begin($pdo);
            try {
                foreach ($kids as $kid) {
                    $pdo->prepare('DELETE FROM saved_keywords WHERE keyword_id=?')->execute([$kid]);
                    $pdo->prepare('DELETE FROM keyword_metrics WHERE keyword_id=?')->execute([$kid]);
                }
                $pdo->prepare('DELETE FROM keywords WHERE project_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM seed_keywords WHERE project_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM keyword_groups WHERE project_id=?')->execute([$id]);
                $pdo->prepare('UPDATE saved_lists SET project_id=NULL WHERE project_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM keyword_projects WHERE id=? AND user_id=?')->execute([$id, $u['id']]);
                tx_commit($pdo);
            } catch (Throwable $ex) { tx_rollback($pdo); throw $ex; }
            audit($pdo, $u['email'], 'project_deleted', (string)$id);
            flash('Project deleted.');
            redirect('projects');
        case 'seed_expand': do_seed_expand($pdo, require_login($user));
        case 'seed_delete':
            $u = require_login($user); $pid = (int)($_POST['project_id'] ?? 0);
            own_project($pdo, (int)$u['id'], $pid) ?? not_found('Project');
            $pdo->prepare('UPDATE keywords SET seed_id=NULL WHERE seed_id=? AND project_id=?')->execute([(int)$_POST['seed_id'], $pid]);
            $pdo->prepare('DELETE FROM seed_keywords WHERE id=? AND project_id=?')->execute([(int)$_POST['seed_id'], $pid]);
            flash('Seed removed (keywords kept).');
            redirect('project', ['id' => $pid]);
        case 'recluster':
            $u = require_login($user); $pid = (int)($_POST['project_id'] ?? 0);
            own_project($pdo, (int)$u['id'], $pid) ?? not_found('Project');
            $clusters = recluster_project($pdo, $pid);
            flash('Re-clustered into ' . count($clusters) . ' groups by shared tokens (manual groups preserved).');
            redirect('project', ['id' => $pid]);
        case 'keyword_add':
            $u = require_login($user); $pid = (int)($_POST['project_id'] ?? 0);
            own_project($pdo, (int)$u['id'], $pid) ?? not_found('Project');
            $kw = normalize_keyword($_POST['keyword'] ?? '');
            if ($kw === '') { flash('Enter a keyword.', 'err'); redirect('project', ['id' => $pid]); }
            if (fetch_one($pdo, 'SELECT id FROM keywords WHERE project_id=? AND normalized=?', [$pid, $kw])) {
                flash('That keyword already exists in this project.', 'err'); redirect('project', ['id' => $pid]);
            }
            $now = fmt_utc(now_utc());
            $pdo->prepare('INSERT INTO keywords (project_id,keyword,normalized,intent,source,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$pid, $kw, $kw, classify_intent($kw), 'manual', $now, $now]);
            flash('Keyword added (metrics unknown until you enter/import them).');
            redirect('project', ['id' => $pid]);
        case 'keyword_save':
            $u = require_login($user); $k = own_keyword($pdo, $u, (int)($_POST['id'] ?? 0));
            $intent = in_array($_POST['intent'] ?? '', ['informational','transactional','commercial','navigational'], true)
                ? $_POST['intent'] : $k['intent'];
            $num = function (string $field): ?float {
                $v = trim($_POST[$field] ?? '');
                return $v === '' ? null : max(0.0, (float)$v);
            };
            $volume = $num('volume'); $volume = $volume === null ? null : (int)round($volume);
            $cpc = $num('cpc'); $cpc = $cpc === null ? null : round($cpc, 2);
            $compPct = $num('competition_pct');
            $comp = $compPct === null ? null : max(0.0, min(1.0, $compPct / 100));
            $serp = implode(';', array_values(array_intersect($_POST['serp'] ?? [], serp_feature_options())));
            $groupName = trim($_POST['group_name'] ?? '');
            $gid = $groupName === '' ? null : ensure_group($pdo, (int)$k['project_id'], $groupName, 0);
            $source = substr(trim($_POST['metric_source'] ?? '') ?: 'Manual entry', 0, 190);
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['metric_date'] ?? '') ? $_POST['metric_date'] : gmdate('Y-m-d');
            $hasMetrics = $volume !== null || $cpc !== null || $comp !== null || $serp !== '';
            $pdo->prepare('UPDATE keywords SET intent=?,group_id=?,volume=?,cpc=?,competition=?,serp_features=?,metric_source=?,metric_date=?,updated_at=? WHERE id=?')
                ->execute([$intent, $gid, $volume, $cpc, $comp, $serp,
                           $hasMetrics ? $source : '', $hasMetrics ? $date : null, fmt_utc(now_utc()), $k['id']]);
            if ($hasMetrics)
                $pdo->prepare('INSERT INTO keyword_metrics (keyword_id,volume,cpc,competition,serp_features,source_label,source_date,created_at) VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([$k['id'], $volume, $cpc, $comp, $serp, $source, $date, fmt_utc(now_utc())]);
            flash('Keyword saved.');
            redirect('keyword', ['id' => (int)$k['id']]);
        case 'keyword_delete':
            $u = require_login($user); $k = own_keyword($pdo, $u, (int)($_POST['id'] ?? 0));
            $pdo->prepare('DELETE FROM saved_keywords WHERE keyword_id=?')->execute([$k['id']]);
            $pdo->prepare('DELETE FROM keyword_metrics WHERE keyword_id=?')->execute([$k['id']]);
            $pdo->prepare('DELETE FROM keywords WHERE id=?')->execute([$k['id']]);
            flash('Keyword deleted.');
            redirect('project', ['id' => (int)$k['project_id']]);
        case 'bulk': do_bulk($pdo, require_login($user));
        case 'import': do_import($pdo, require_login($user));
        case 'list_save':
            $u = require_login($user); $id = (int)($_POST['id'] ?? 0);
            $name = trim($_POST['name'] ?? ''); $desc = trim($_POST['description'] ?? '');
            if ($name === '') { flash('List name is required.', 'err'); redirect('lists'); }
            if ($id) {
                own_list($pdo, (int)$u['id'], $id) ?? not_found('List');
                $pdo->prepare('UPDATE saved_lists SET name=?,description=?,updated_at=? WHERE id=? AND user_id=?')
                    ->execute([$name, $desc, fmt_utc(now_utc()), $id, $u['id']]);
                flash('List saved.'); redirect('list', ['id' => $id]);
            }
            $limits = plan_limits($u['plan']);
            $count = (int)fetch_one($pdo, 'SELECT COUNT(*) AS c FROM saved_lists WHERE user_id=?', [$u['id']])['c'];
            if ($count >= $limits['lists']) { flash('Saved-list limit reached for your plan.', 'err'); redirect('lists'); }
            $now = fmt_utc(now_utc());
            $pdo->prepare('INSERT INTO saved_lists (user_id,name,description,created_at,updated_at) VALUES (?,?,?,?,?)')
                ->execute([$u['id'], $name, $desc, $now, $now]);
            flash('List created.');
            redirect('list', ['id' => (int)$pdo->lastInsertId()]);
        case 'list_delete':
            $u = require_login($user); $id = (int)($_POST['id'] ?? 0);
            own_list($pdo, (int)$u['id'], $id) ?? not_found('List');
            $pdo->prepare('DELETE FROM saved_keywords WHERE list_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM saved_lists WHERE id=? AND user_id=?')->execute([$id, $u['id']]);
            flash('List deleted (keywords kept).');
            redirect('lists');
        case 'list_remove':
            $u = require_login($user); $lid = (int)($_POST['list_id'] ?? 0);
            own_list($pdo, (int)$u['id'], $lid) ?? not_found('List');
            $pdo->prepare('DELETE FROM saved_keywords WHERE list_id=? AND keyword_id=?')->execute([$lid, (int)$_POST['keyword_id']]);
            flash('Removed from list.');
            redirect('list', ['id' => $lid]);
        case 'profile_save':
            $u = require_login($user); $name = trim($_POST['name'] ?? '');
            if ($name === '') { flash('Name is required.', 'err'); redirect('profile'); }
            $pdo->prepare('UPDATE users SET name=? WHERE id=?')->execute([$name, $u['id']]);
            flash('Profile saved.');
            redirect('profile');
        case 'password_save':
            $u = require_login($user);
            $row = fetch_one($pdo, 'SELECT password_hash FROM users WHERE id=?', [$u['id']]);
            if (!password_verify($_POST['current'] ?? '', $row['password_hash'])) {
                flash('Current password is incorrect.', 'err'); redirect('profile');
            }
            if (strlen($_POST['new'] ?? '') < 10) { flash('New password must be 10+ characters.', 'err'); redirect('profile'); }
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                ->execute([password_hash($_POST['new'], PASSWORD_DEFAULT), $u['id']]);
            session_regenerate_id(true);
            audit($pdo, $u['email'], 'password_changed');
            flash('Password changed.');
            redirect('profile');
        case 'provider_request':
            $u = require_login($user);
            $provider = in_array($_POST['provider'] ?? '', ['google_keyword_planner','third_party_keyword_api','serp_api','payments','email'], true)
                ? $_POST['provider'] : 'third_party_keyword_api';
            $pdo->prepare('INSERT INTO provider_requests (user_id,provider,purpose,status,detail,created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$u['id'], $provider, substr(trim($_POST['purpose'] ?? ''), 0, 300), 'not_connected',
                           'Recorded only — provider NOT connected, no key tested.', fmt_utc(now_utc())]);
            flash('Request recorded as not_connected. Nothing was connected or tested.');
            redirect('providers');
        case 'admin_user':
            $u = require_admin($user); $id = (int)($_POST['id'] ?? 0);
            $target = fetch_one($pdo, 'SELECT * FROM users WHERE id=?', [$id]) ?? not_found('User');
            $role = in_array($_POST['role'] ?? '', ['admin','member'], true) ? $_POST['role'] : $target['role'];
            $plan = in_array($_POST['plan'] ?? '', ['free','pro','agency'], true) ? $_POST['plan'] : $target['plan'];
            $active = !empty($_POST['is_active']) ? 1 : 0;
            if ($id === (int)$u['id']) { $role = 'admin'; $active = 1; } // don't lock yourself out
            $pdo->prepare('UPDATE users SET role=?,plan=?,is_active=? WHERE id=?')->execute([$role, $plan, $active, $id]);
            if (strlen($_POST['new_password'] ?? '') >= 10)
                $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                    ->execute([password_hash($_POST['new_password'], PASSWORD_DEFAULT), $id]);
            audit($pdo, $u['email'], 'admin_user_update', $target['email'] . " role=$role plan=$plan active=$active");
            flash('User updated.');
            redirect('admin');
        case 'admin_settings':
            $u = require_admin($user);
            $tz = trim($_POST['timezone'] ?? 'Asia/Kolkata');
            if (!valid_tz($tz)) { flash('Invalid timezone.', 'err'); redirect('admin'); }
            set_setting($pdo, 'business_name', substr(trim($_POST['business_name'] ?? '') ?: 'KeywordScope', 0, 120));
            set_setting($pdo, 'currency', strtoupper(substr(trim($_POST['currency'] ?? 'INR'), 0, 8)) ?: 'INR');
            set_setting($pdo, 'timezone', $tz);
            set_setting($pdo, 'contact_email', substr(trim($_POST['contact_email'] ?? ''), 0, 190));
            audit($pdo, $u['email'], 'admin_settings');
            flash('Settings saved.');
            redirect('admin');
        default:
            http_response_code(404); exit('Unknown action.');
    }
}

switch ($route) {
    case 'home': page_home($pdo, $user); break;
    case 'features': page_features($pdo, $user); break;
    case 'pricing': page_pricing($pdo, $user); break;
    case 'faq': page_faq($pdo, $user); break;
    case 'contact': page_contact($pdo, $user); break;
    case 'privacy': page_legal($pdo, $user, 'privacy'); break;
    case 'terms': page_legal($pdo, $user, 'terms'); break;
    case 'login': page_login($pdo, $user); break;
    case 'register': page_register($pdo, $user); break;
    case 'dashboard': page_dashboard($pdo, require_login($user)); break;
    case 'projects': page_projects($pdo, require_login($user)); break;
    case 'project_new':
        $u = require_login($user);
        layout($pdo, $u, 'New project', '<h1>New keyword project</h1>' . project_form_html(null)); break;
    case 'project_edit':
        $u = require_login($user);
        $p = own_project($pdo, (int)$u['id'], (int)($_GET['id'] ?? 0)) ?? not_found('Project');
        layout($pdo, $u, 'Edit project', '<h1>Edit project</h1>' . project_form_html($p)); break;
    case 'project': page_project($pdo, require_login($user), (int)($_GET['id'] ?? 0)); break;
    case 'keyword': page_keyword($pdo, require_login($user), (int)($_GET['id'] ?? 0)); break;
    case 'import': page_import($pdo, require_login($user), (int)($_GET['id'] ?? 0)); break;
    case 'import_template':
        require_login($user);
        send_csv('keyword-import-template.csv',
            "keyword,volume,cpc,competition,serp_features,group,intent\n"
            . "example keyword,1000,25.50,0.45,featured_snippet;people_also_ask,Example group,informational\n");
    case 'lists': page_lists($pdo, require_login($user)); break;
    case 'list': page_list($pdo, require_login($user), (int)($_GET['id'] ?? 0)); break;
    case 'compare': page_compare($pdo, require_login($user)); break;
    case 'profile': page_profile($pdo, require_login($user)); break;
    case 'providers': page_providers($pdo, require_login($user)); break;
    case 'admin': page_admin($pdo, require_admin($user)); break;
    case 'export': do_export($pdo, require_login($user));
    default: http_response_code(404); layout($pdo, $user, 'Not found', '<h1>Page not found</h1><p><a href="index.php">Go home</a></p>');
}
