<?php
declare(strict_types=1);
/* Installer: creates MySQL schema, first admin (your chosen password) and
   config.php in the project root (outside public/). Locked once config.php
   exists — delete this file after installation. Never wipes existing data:
   schema uses CREATE TABLE IF NOT EXISTS and refuses if users already exist. */
require dirname(__DIR__) . '/app/lib.php';
$configPath = app_root() . '/config.php';
$msg = ''; $err = '';
if (is_file($configPath)) {
    $msg = 'Already installed (config.php exists). Delete public/install.php now.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $host = trim($_POST['host'] ?? 'localhost'); $port = (int)($_POST['port'] ?? 3306);
    $dbname = trim($_POST['database'] ?? ''); $dbuser = trim($_POST['username'] ?? '');
    $dbpass = $_POST['db_password'] ?? '';
    $adminName = trim($_POST['admin_name'] ?? ''); $adminEmail = trim($_POST['admin_email'] ?? '');
    $adminPass = $_POST['admin_password'] ?? '';
    $bizName = trim($_POST['business_name'] ?? 'KeywordScope');
    $tz = $_POST['timezone'] ?? 'Asia/Kolkata';
    if ($dbname === '' || $dbuser === '' || $adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)
        || strlen($adminPass) < 10 || !valid_tz($tz)) {
        $err = 'Fill all fields; admin password must be 10+ characters; timezone must be valid.';
    } else {
        try {
            $pdo = new PDO("mysql:host=$host;port=$port;dbname=$dbname;charset=utf8mb4", $dbuser, $dbpass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
            $schema = file_get_contents(app_root() . '/database/schema.sql');
            foreach (array_filter(array_map('trim', explode(";\n", $schema))) as $stmt) {
                if (str_starts_with($stmt, '--')) {
                    $lines = array_filter(explode("\n", $stmt), fn($l) => !str_starts_with(trim($l), '--'));
                    $stmt = trim(implode("\n", $lines));
                    if ($stmt === '') continue;
                }
                $pdo->exec($stmt);
            }
            $existing = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
            if ($existing > 0) throw new RuntimeException('Users already exist — refusing to overwrite. Log in instead.');
            $now = fmt_utc(now_utc());
            foreach (['business_name' => $bizName, 'timezone' => $tz,
                      'currency' => strtoupper(trim($_POST['currency'] ?? 'INR')),
                      'contact_email' => $adminEmail] as $k => $v)
                set_setting($pdo, $k, $v);
            $pdo->prepare('INSERT INTO users (name,email,password_hash,role,plan,created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$adminName, $adminEmail, password_hash($adminPass, PASSWORD_DEFAULT), 'admin', 'agency', $now]);
            if (!empty($_POST['sample'])) seed_sample_project($pdo);
            $cfg = "<?php\nreturn " . var_export(['driver' => 'mysql', 'host' => $host, 'port' => $port,
                'database' => $dbname, 'username' => $dbuser, 'password' => $dbpass], true) . ";\n";
            if (file_put_contents($configPath, $cfg) === false)
                throw new RuntimeException('Could not write config.php — make the project root writable once, then re-run.');
            @chmod($configPath, 0600);
            $msg = 'Installed. Log in as ' . $adminEmail . ', then DELETE public/install.php.';
        } catch (Throwable $ex) { $err = 'Install failed: ' . $ex->getMessage(); }
    }
}
function seed_sample_project(PDO $pdo): void {
    // Optional fictional sample project for the admin (labelled sample).
    $admin = fetch_one($pdo, "SELECT id FROM users WHERE role='admin' ORDER BY id LIMIT 1");
    if (!$admin) return;
    $now = fmt_utc(now_utc());
    $pdo->prepare('INSERT INTO keyword_projects (user_id,name,description,location,language,currency,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$admin['id'], 'Sample Project', 'Fictional sample — delete or replace. No metrics imported, so volumes are unknown.', 'India', 'en', 'INR', $now, $now]);
    $pid = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO seed_keywords (project_id,seed,normalized,location,language,created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$pid, 'coffee shop marketing', 'coffee shop marketing', 'India', 'en', $now]);
    $sid = (int)$pdo->lastInsertId();
    add_generated_keywords($pdo, $pid, $sid,
        expand_seed('coffee shop marketing', ['questions','commercial','informational','longtail'], 'India'), 100000);
    recluster_project($pdo, $pid);
    set_setting($pdo, 'sample_data', '1');
}
$checks = 'PHP ' . PHP_VERSION . ' · pdo_mysql: ' . (extension_loaded('pdo_mysql') ? 'yes' : 'MISSING')
        . ' · mbstring: ' . (extension_loaded('mbstring') ? 'yes' : 'missing');
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Install — Keyword Research Tool</title><link rel="stylesheet" href="assets/style.css"></head>
<body><main><h1>Install Keyword Research Tool</h1>
<p><?= e($checks) ?></p>
<?php if ($msg): ?><p class="flash"><?= e($msg) ?></p><p><a class="btn" href="index.php?r=login">Go to login</a></p>
<?php else: ?>
<?php if ($err): ?><p class="flash err"><?= e($err) ?></p><?php endif; ?>
<p>Create a MySQL database + user in cPanel first (least privileges on that database only), then enter them here.
Without installing, the app runs a labelled SQLite demo with fictional sample data.</p>
<form method="post" class="card">
<label>Site / brand name <input name="business_name" value="KeywordScope" required></label>
<label>Timezone <input name="timezone" value="Asia/Kolkata" required></label>
<label>Default currency code <input name="currency" value="INR" maxlength="8"></label>
<label>MySQL host <input name="host" value="localhost" required></label>
<label>MySQL port <input name="port" type="number" value="3306"></label>
<label>Database name <input name="database" required></label>
<label>Database user <input name="username" required></label>
<label>Database password <input name="db_password" type="password" required></label>
<label>Admin name <input name="admin_name" required></label>
<label>Admin email <input name="admin_email" type="email" required></label>
<label>Admin password (10+ chars, your choice) <input name="admin_password" type="password" required minlength="10"></label>
<label class="check"><input type="checkbox" name="sample" checked> Add labelled sample project (no metrics)</label>
<button class="btn">Install</button>
</form><?php endif; ?></main></body></html>
