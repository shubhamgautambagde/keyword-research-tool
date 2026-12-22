<div align="center">

# 🔑 KeywordScope — Keyword Research Tool

**Turn one seed keyword into a content plan — without invented search volumes.**

[![PHP](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Live Demo](https://img.shields.io/badge/Live%20Demo-Open%20in%20browser-7c3aed)](https://shubhamgautambagde.github.io/keyword-research-tool/demo/)

### 🚀 [Live Demo →](https://shubhamgautambagde.github.io/keyword-research-tool/demo/)

*Interactive browser demo with clearly labeled sample estimates — expand a seed, filter by intent and difficulty, star favorites, save lists, and export CSV/JSON.*

</div>

---

> **Honesty rule built into the product:** search volume, CPC, and competition are never invented. They only come from (a) your CSV import, (b) your manual entry, or (c) seeded rows explicitly labeled *"Sample data (fictional — not real search data)"*. Missing metrics stay `NULL` and display as **unknown**; difficulty/opportunity are only scored when data exists.

## ✨ Features

### 🌱 Idea generation
- **Guest seed expander** (no account) — question, transactional, commercial, informational, long-tail, location, and alphabet (a–z) variants, deduplicated including plurals, with intent labels; rate-limited; no volumes shown because no provider is connected
- **Projects and seeds** — per-project location/language/CPC currency; re-expanding dedupes; plan limits enforced server-side
- **Intent classification** — informational / transactional / navigational / commercial via transparent rules, editable per keyword
- **Clustering** — keywords grouped by shared significant tokens; manual groups are preserved when re-clustering

### 📊 Metrics you control
- **CSV import** (upload or paste) — header aliases (`keyword`, `volume` / `avg monthly searches`, `cpc`, `competition` 0–1 or 0–100, `serp_features`, `group`, `intent`); upserts existing keywords, blank cells never erase known metrics, duplicate/plural rows are skipped with a report, and every number keeps its **source label + date** with history in `keyword_metrics`
- **Difficulty and opportunity scoring** from imported/entered metrics only — unknown in, unknown out
- **SERP-feature flags** (featured snippet, people also ask, video, shopping, local pack, …), entered/imported and filterable

### 🗂 Organize and export
- **Filters, sorting, pagination** — search, intent, group, source, SERP feature, has-metrics, min volume, max difficulty; unknowns always sort last
- **Bulk actions** — save to a list, assign group, export selected CSV, archive, delete, copy keywords
- **Saved lists** with totals, rename/delete, item removal, CSV export
- **Project comparison** — totals, average difficulty/opportunity, intent mix, shared-keyword overlap
- **Dashboard and admin** — real stored-data metrics; users/roles/plans, password reset, settings, provider requests, contact messages, audit log

## 🛠 Tech Stack

| Layer | Technology |
|---|---|
| Backend | Core PHP 8.3 (no framework, no Composer) |
| Database | MySQL 8 via PDO prepared statements (InnoDB / utf8mb4) |
| Demo fallback | SQLite with labeled fictional sample data when `config.php` is absent |
| Frontend | Vanilla HTML/CSS/JS |
| Hosting | cPanel / shared hosting friendly |

## 💰 Pricing (sample — owner-editable)

| Plan | Price | Projects | Keywords/project | Saved lists |
|---|---:|---:|---:|---:|
| Free | ₹0/month | 5 | 2,000 | 10 |
| Pro | ₹999/month | 50 | 20,000 | 100 |
| Agency | ₹2,499/month | 500 | 100,000 | 1,000 |

> **Payments are not connected.** This is sample pricing; no checkout exists and no plan can be bought online — an admin sets plans manually until the owner connects a gateway.

## 📦 Installation

### Quick demo (no MySQL needed)

```bash
php -S localhost:8222 -t public
```

Without `config.php` the app runs a clearly bannered **SQLite demo** with fictional sample data (one project with labeled sample metrics, one with all metrics unknown). Fictional demo logins (change/remove in production): `admin@example.com / Admin@12345`, `member@example.com / Member@12345`.

### Production (cPanel / shared hosting)

1. Select **PHP 8.3+** with `pdo_mysql`, `mbstring`. Create a MySQL database and a user with least privileges on that database only.
2. Upload the project; point the domain/subdomain document root at `public/` (the root `.htaccess` rewrites into `public/` if you cannot).
3. Visit `install.php`, enter DB credentials and your chosen admin password (10+ characters). It imports `database/schema.sql`, creates the admin, and writes `config.php` in the project root (outside `public/`, chmod 0600). It refuses to run if `config.php` exists or users already exist, and never wipes data. Alternatively copy `config.example.php` to `config.php` and import `database/schema.sql` manually.
4. **Delete `public/install.php`** after installing. Enable HTTPS.
5. Optional daily cron: `php scripts/cron.php` — prunes rate-limit rows.

## 🧪 Demo vs Full App — Honest Limits

| | Browser demo (`demo/`) | Full PHP app |
|---|---|---|
| Keyword ideas | Local modifier rules in your browser | Same rule-based expansion, saved to projects |
| Volume / difficulty / CPC | Deterministic **sample estimates**, labeled | Only from your CSV import/manual entry, or labeled sample rows; otherwise **unknown** |
| Google Keyword Planner / Ads API | Not connected | Not connected — needs the owner's Google Ads account, developer token, and OAuth; import a Planner CSV meanwhile |
| Third-party keyword/SERP APIs | Not connected | Not connected — needs the owner's API key/contract; no scraping of restricted results |
| Payments / email | Not connected | Not connected — admin-set plans; contact messages stored in-system (`stored_not_emailed`) |

Other limits: suggestion generation is rule-based, not search-engine autocomplete; projects are single-user (no team workspaces yet). The "Data providers" page records connection requests as `not_connected` — it does not connect or test anything and never asks for API secrets. Sample projects, metrics, pricing, and placeholder Privacy/Terms must be replaced before go-live.

## 📁 Project Structure

```text
app/lib.php                 core logic: DB, expansion, intent, clustering,
                            scoring, CSV, services, demo seed
public/index.php            front controller: public pages, auth, dashboard,
                            projects, lists, compare, admin
public/install.php          MySQL installer (delete after use)
public/assets/              vanilla CSS/JS
database/schema.sql         MySQL 8 schema (InnoDB, utf8mb4)
database/sample-import.csv  fictional sample import file
scripts/cron.php            CLI cleanup
tests/run_tests.php         unit/integration tests (throwaway SQLite)
config.example.php          production config template (no secrets)
demo/index.html             standalone interactive browser demo (sample data)
```

## 🔐 Security

- No live `config.php` or secrets in this repo; `.gitignore` blocks `config.php`, `.env*`, SQLite databases, and logs
- CSRF on all POSTs, output escaping, `password_hash`, session regeneration with HttpOnly/SameSite cookies and idle timeout
- Ownership/IDOR checks on every project, list, keyword, and export; rate limits; CSV formula-injection escaping; upload type/size checks; security headers

## 🗺 Roadmap / Owner Setup

- [ ] Connect Google Keyword Planner / Ads API or an authorized provider (owner credentials, per-locale/date caching, quota handling)
- [ ] Add a payment gateway with verified webhooks; replace sample pricing
- [ ] Connect email for password reset and notifications
- [ ] Team seats/workspaces, scheduled metric refresh, content-brief export
- [ ] Replace placeholder Privacy/Terms and sample data before taking customers

## 🧪 Tests

```bash
php tests/run_tests.php          # unit + DB-backed assertions
for f in $(find . -name '*.php'); do php -l "$f"; done
php -S localhost:8222 -t public  # then exercise login/project/import/export
```

At delivery: `php -l` clean on all 6 PHP files, unit tests 54/54, HTTP smoke 29/29. MySQL was not live-tested for this app; the schema targets MySQL 8.

---

<div align="center">

Built by **Shubham Bagde**

</div>
