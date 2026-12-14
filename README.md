# CampusOps API

CampusOps owns the Management database and serves Google sign-in, organization permissions, payment and attendance rules, and the extracted operation screens. The React sign-in and workspace live in [campusops-web](https://github.com/four-teen/campusops-web).

## Local setup

1. Create an empty MySQL or MariaDB database named `campusops_db` with `utf8mb4_unicode_ci`. Existing installations named `campusops` can set that name explicitly.
2. Use `backend/config.example.php` as a template for credentials. Keep the actual file outside the HTTP document root and set `CAMPUSOPS_CONFIG_FILE` to its path. On Windows, CampusOps also checks `%LOCALAPPDATA%\CampusOps\config.php`. Environment variables take precedence. Run `php bin/install.php` with schema-install privileges.
3. Seed the first campus, college, organization, academic period, and Management assignment, or import the current ones from Synk using the cutover command below. A supervisor also needs an active faculty account link in `tbl_useraccount_faculty_links`.
4. Run `php -S 127.0.0.1:8080 -t public public/index.php`, then start the Vite app at `http://localhost:5173`.

Only `public/` is an HTTP document root. PHP requires mysqli with mysqlnd, OpenSSL, cURL, mbstring, SimpleXML, ZIP for attendance-workbook uploads, and GD with JPEG for optional student thumbnails.

For local Google sign-in, add `http://localhost:5173/api/auth/callback` to the Web application's authorized redirect URIs. Set the Google client ID and secret in the private PHP configuration file. [Google OAuth setup](https://developers.google.com/identity/protocols/oauth2/web-server#creatingcred)

## Synk cutover and roster updates

Use a source account with **SELECT** access to the relevant Synk tables. Configure `CAMPUSOPS_SYNK_DB_HOST`, `_PORT`, `_NAME`, `_USER`, and `_PASSWORD` on the machine running the import. Both database configurations accept an `SSL_CA` path. Use a current, backed-up Synk Management database as the source, with the latest Management schema installed there.

Run the following against a newly installed CampusOps database:

```powershell
php bin/import-synk.php cutover --dry-run
php bin/import-synk.php cutover
```

The one-time cutover carries over current Management organization assignments, officer grants, receipt numbers, transactions, attendance, permits, audit history, and period settings. Review the source’s active **2026–2027 / 1st Semester / Final** setting and compare the destination’s row totals, receipts, balances, and permit status before switching staff over. Pause Management writes in Synk during the final import and reconciliation. Existing source account passwords and faculty evaluation responses are excluded. The evaluation projection carries submission status only.

For subsequent student and enrollment updates, run `php bin/import-synk.php roster`. Add `--sync-academic-term` when CampusOps should adopt Synk’s current academic year and semester. CampusOps retains its own Midterm/Final settings. The importer uses a read-only source snapshot and a destination transaction. Synk credentials belong on the import worker only.

The student attendance pass is available at `/attendance-pass` and uses the school Google address in the roster. Optional JPEG profile photos can be mounted privately via `CAMPUSOPS_STUDENT_PHOTOS` using the filenames `student_<id>.jpg`.

## Production hosting

- Deploy this repository to a PHP host with HTTPS and private network access to the dedicated database. Use the provided Dockerfile or configure the host to serve `public/` through its front controller. Persist PHP session storage if using multiple replicas.
- Configure `CAMPUSOPS_WEB_ORIGIN` to the public Vercel site origin. Register that exact origin followed by `/api/auth/callback` as the Web application redirect URI in Google Cloud. Keep the OAuth client secret on the PHP host. Use a separate origin, database, and callback for a production-like preview. [Google OpenID Connect](https://developers.google.com/identity/openid-connect/openid-connect)
- Give the runtime database account CRUD privileges on the CampusOps database. Use a separate installation account for DDL. Connect Vercel to `campusops-web` and set its `CAMPUSOPS_API_ORIGIN` to the PHP host’s public HTTPS origin. [Vercel GitHub integration](https://vercel.com/docs/git/vercel-for-github)
