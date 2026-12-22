<?php
declare(strict_types=1);
/* Run: php tests/run_tests.php   (uses a throwaway SQLite DB, deleted after) */
$tmp = sys_get_temp_dir() . '/kw_test_' . bin2hex(random_bytes(4)) . '.sqlite';
putenv('APP_DB_PATH=' . $tmp);
require dirname(__DIR__) . '/app/lib.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; } else { $fail++; echo "FAIL  $name\n"; }
}

/* --- Normalisation / dedupe / intent --- */
ok(normalize_keyword('  Best Coffee-Shop Marketing!! ') === 'best coffee-shop marketing', 'normalize trims/lowercases/strips punctuation');
ok(dedupe_key('coffee beans') === dedupe_key('coffee bean'), 'dedupe folds simple plural');
ok(dedupe_key('marketing strategies') === dedupe_key('marketing strategy'), 'dedupe folds -ies plural');
ok(classify_intent('how to market a coffee shop') === 'informational', 'intent: how = informational');
ok(classify_intent('buy coffee beans online') === 'transactional', 'intent: buy = transactional');
ok(classify_intent('best coffee shop marketing agency reviews') === 'commercial', 'intent: best/reviews = commercial');
ok(classify_intent('keywordscope login') === 'navigational', 'intent: login = navigational');
ok(classify_intent('coffee shop marketing price in india') === 'transactional', 'intent: price = transactional');
ok(classify_intent('crm software') === 'commercial', 'intent: software = commercial');

/* --- Expansion --- */
$sug = expand_seed('coffee shop marketing', ['questions','transactional','commercial','informational','longtail','location'], 'India');
$kws = array_column($sug, 'keyword');
ok(count($sug) >= 60, 'expansion generates 60+ suggestions (' . count($sug) . ')');
ok(in_array('best coffee shop marketing', $kws, true), 'expansion includes commercial modifier');
ok(in_array('coffee shop marketing price', $kws, true), 'expansion includes transactional price variant');
ok(in_array('coffee shop marketing in india', $kws, true), 'expansion includes location variant');
ok(!in_array('coffee shop marketing', $kws, true), 'expansion excludes the seed itself');
ok(count($kws) === count(array_unique(array_map('dedupe_key', $kws))), 'expansion has no duplicate variants');
$alpha = expand_seed('crm', ['alphabet']);
ok(count($alpha) === 51, 'alphabet expansion = 26 + 5x5 (' . count($alpha) . ')');
ok(expand_seed('', ['questions']) === [], 'empty seed expands to nothing');
$q = expand_seed('crm', ['questions']);
ok(array_filter($q, fn($s) => $s['category'] === 'questions') !== [], 'question category present');

/* --- Scoring: unknown stays unknown --- */
ok(difficulty_score(null, null, 'coffee shop marketing') === null, 'difficulty unknown without metrics');
ok(opportunity_score(null, 50.0, 40, 'transactional') === null, 'opportunity unknown without volume');
$hard = difficulty_score(500000, 0.95, 'coffee');
$easy = difficulty_score(200, 0.05, 'best coffee shop marketing ideas for beginners');
ok($hard !== null && $easy !== null && $hard > $easy, "difficulty: high volume+competition harder ($hard > $easy)");
ok($hard <= 100 && $easy >= 0, 'difficulty within 0-100');
$oppHigh = opportunity_score(50000, 80.0, 20, 'transactional');
$oppLow = opportunity_score(50, null, 90, 'informational');
ok($oppHigh > $oppLow, "opportunity rewards volume/CPC/intent ($oppHigh > $oppLow)");
ok(score_label(null, 'difficulty') === 'unknown', 'score label unknown for null');

/* --- SERP features --- */
ok(parse_serp_features('featured_snippet;Video; bogus_feature') === ['featured_snippet','video'], 'serp parse validates + normalises');
ok(parse_serp_features('') === [], 'serp parse empty');

/* --- Clustering --- */
$clusters = cluster_keywords([
    'coffee shop marketing price', 'coffee shop marketing cost price',
    'coffee shop marketing guide', 'coffee shop marketing tips guide',
    'unique zebra phrase',
], ['coffee','shop','marketing']);
ok(isset($clusters['Price']) && count($clusters['Price']) === 2, 'cluster groups shared token "price"');
ok(isset($clusters['Guide']) && count($clusters['Guide']) === 2, 'cluster groups shared token "guide"');
ok(isset($clusters['Other / long-tail']), 'unshared keyword lands in Other/long-tail');

/* --- CSV parse --- */
$csv = "keyword,volume,cpc,competition,serp_features,group\n"
     . "\"best crm software\",12000,450.50,72,reviews;shopping,CRM\n"
     . "crm software price,,210,,,\n"
     . "bad volume row,abc,10,0.5,,\n";
$parsed = parse_keyword_csv($csv);
ok(count($parsed['rows']) === 3, 'csv parses 3 rows');
ok($parsed['rows'][0]['volume'] === 12000 && $parsed['rows'][0]['competition'] === 0.72, 'csv competition 72 -> 0.72');
ok($parsed['rows'][1]['volume'] === null, 'csv blank volume stays unknown (null)');
ok($parsed['rows'][2]['volume'] === null && $parsed['errors'] !== [], 'csv invalid volume -> unknown + warning');
ok(parse_keyword_csv("foo,bar\nx,1")['rows'] === [], 'csv without keyword column rejected');
ok(csv_safe('=SUM(A1:A2)') === "'=SUM(A1:A2)", 'csv export neutralises formula injection');

/* --- DB-backed flows (demo seed) --- */
$pdo = db();
$member = fetch_one($pdo, "SELECT * FROM users WHERE email='member@example.com'");
ok($member && password_verify('Member@12345', $member['password_hash']), 'demo member login verifies');
$projects = fetch_all($pdo, 'SELECT * FROM keyword_projects WHERE user_id=?', [$member['id']]);
ok(count($projects) === 2, 'demo seeds 2 sample projects');
$p1 = $projects[0];
$kws1 = project_keywords($pdo, (int)$p1['id']);
ok(count($kws1) >= 60, 'sample project 1 has expanded keywords (' . count($kws1) . ')');
$withVol = array_filter($kws1, fn($k) => $k['volume'] !== null);
$unknown = array_filter($kws1, fn($k) => $k['volume'] === null);
ok($withVol && $unknown, 'sample project mixes labelled sample metrics + unknowns');
$sampleLabelled = true;
foreach ($withVol as $k) if (!str_contains((string)$k['metric_source'], 'Sample data')) $sampleLabelled = false;
ok($sampleLabelled, 'every sample metric is labelled sample data');
ok(array_filter($unknown, fn($k) => $k['opportunity'] !== null) === [], 'unknown-volume keywords have unknown opportunity');
$groups = fetch_all($pdo, 'SELECT * FROM keyword_groups WHERE project_id=? AND is_auto=1', [$p1['id']]);
ok(count($groups) >= 3, 'auto clusters created (' . count($groups) . ')');
ok(own_project($pdo, 999999, (int)$p1['id']) === null, 'IDOR: other user cannot load project');

/* Import upsert + dedupe + source label */
$before = count($kws1);
$res = import_keyword_rows($pdo, (int)$p1['id'], parse_keyword_csv(
    "keyword,volume,cpc,competition,serp_features,group\n"
    . "brand new test keyword,5000,25.00,0.40,video,Test group\n"
    . "brand new test keywords,6000,26.00,0.41,,\n"          // plural variant dup
    . "coffee shop marketing price,7777,99.00,0.55,shopping,\n" // update existing
)['rows'], 'Unit test import', '2026-12-22', 20000);
ok($res['inserted'] === 1 && $res['skipped'] === 1 && $res['updated'] === 1,
   "import insert/update/dedupe ({$res['inserted']}/{$res['updated']}/{$res['skipped']})");
$new = fetch_one($pdo, "SELECT * FROM keywords WHERE project_id=? AND normalized='brand new test keyword'", [$p1['id']]);
ok($new && (int)$new['volume'] === 5000 && $new['metric_source'] === 'Unit test import', 'imported metrics keep source label');
$hist = fetch_all($pdo, 'SELECT * FROM keyword_metrics WHERE keyword_id=?', [$new['id']]);
ok(count($hist) === 1 && $hist[0]['source_date'] === '2026-12-22', 'metric history cached by source/date');
$upd = fetch_one($pdo, "SELECT * FROM keywords WHERE project_id=? AND normalized='coffee shop marketing price'", [$p1['id']]);
ok($upd && (int)$upd['volume'] === 7777, 'import updates existing keyword metrics');
/* Blank cells never erase known metrics */
import_keyword_rows($pdo, (int)$p1['id'], parse_keyword_csv(
    "keyword,volume,cpc\nbrand new test keyword,,\n")['rows'], 'Blank import', '2026-12-23', 20000);
$new2 = fetch_one($pdo, 'SELECT * FROM keywords WHERE id=?', [$new['id']]);
ok((int)$new2['volume'] === 5000, 'blank import cells do not erase known volume');

/* Re-expansion dedupes; manual group survives re-cluster */
$again = add_generated_keywords($pdo, (int)$p1['id'], null,
    expand_seed('coffee shop marketing', ['questions','transactional'], 'India'), 20000);
ok($again['added'] === 0, 're-expanding same seed adds no duplicates');
$gid = ensure_group($pdo, (int)$p1['id'], 'My manual group', 0);
$pdo->prepare('UPDATE keywords SET group_id=? WHERE id=?')->execute([$gid, $new['id']]);
recluster_project($pdo, (int)$p1['id']);
$new3 = fetch_one($pdo, 'SELECT group_id FROM keywords WHERE id=?', [$new['id']]);
ok((int)$new3['group_id'] === $gid, 'manual group preserved on re-cluster');

/* Export */
$export = keywords_to_csv(project_keywords($pdo, (int)$p1['id']));
ok(str_starts_with($export, 'keyword,intent,group,source,volume'), 'export CSV header');
ok(str_contains($export, 'Unit test import') || str_contains($export, 'Blank import'), 'export carries metric source');

/* Plan limits + rate limit */
ok(plan_limits('free')['projects'] === 5 && plan_limits('agency')['projects'] > plan_limits('pro')['projects'], 'plan limits ordered');
ok(rate_limit_ok($pdo, 'test_bucket', '1.2.3.4', 2) && rate_limit_ok($pdo, 'test_bucket', '1.2.3.4', 2)
   && !rate_limit_ok($pdo, 'test_bucket', '1.2.3.4', 2), 'rate limit blocks after max attempts');

echo "\n$pass passed, $fail failed\n";
@unlink($tmp); @unlink($tmp . '-wal'); @unlink($tmp . '-shm');
exit($fail ? 1 : 0);
