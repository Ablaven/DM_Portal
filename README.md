# Academic Multi-Portal Platform

Multi-portal academic management platform sharing one MySQL/MariaDB database (`dm_platform`) with physically separated copy-paste portal folders (`dm_portal/`, `jestiun_portal/`, etc.) and a centralized root authentication, security, and portal-selection layer.

## Architecture Overview
- **Root (`/`)**: Centralized authentication (`login.php`, `logout.php`, `select_portal.php`, `index.php`), shared security layer (`php/_security.php`, `php/_auth.php`, `php/bootstrap.php`, `php/db_connect.php`), shared styling/scripts (`css/`, `js/`), schema (`database/`), CLI scripts (`scripts/`), and test suite (`tests/`).
- **Portal folders (`*_portal/`)**: Self-contained portal UI & endpoints (e.g., `dm_portal/`, `jestiun_portal/`) identified by `<portal>_portal/portal.json` (`portal_id`, `code`, `name`, `entry`).
- **Database (`database/schema.sql`)**: Single database (`dm_platform`) with `portals`, global `portal_users` + per-portal `portal_user_access`, `login_attempts`, `security_log`, and explicit `portal_id` scoping (`NOT NULL`, no default after migration `001_remove_defaults.sql`) across all 34 portal data tables.

## Local Setup (XAMPP / Windows)
1. Configure `.env` from `.env.example` (set `DB_NAME=dm_platform`, `DMPORTAL_DB=dm_platform`, and generate `PLATFORM_MASTER_KEY_HASH` with `php scripts/make_master_key.php`).
2. Start MariaDB/MySQL in XAMPP and load `database/schema.sql` into `dm_platform` (or migrate existing data via `php scripts/migrate_to_single_db.php --help`).
3. Ensure `001_remove_defaults.sql` is applied once ready for strict `portal_id` enforcement.
4. Provision additional portals either directly from the UI (**+ New Portal** button inside **Course Dashboard** `index.php` or `select_portal.php`, for `admin`/master accounts) or via CLI:
   ```powershell
   C:\xampp\php\php.exe scripts/new_portal.php --from=dm_portal --code=jestiun --name="Business Administration (Jestiun)" --year=2026-2027
   ```
5. Create a global admin if needed:
   ```powershell
   C:\xampp\php\php.exe scripts/create_admin.php --username=superadmin --password="<10+ chars>" --email=admin@example.com
   ```

## Testing & Security Checks
Run the entire verification suite (PHP syntax lint, static SQL/portal-scope/XSS/payment scan, schema/migration & backup/restore tests, live AuthN/CSRF/master-key tests, cross-portal IDOR tests, SQLi/upload/behaviour tests) in one command:

```powershell
C:\xampp\php\php.exe tests/run_all.php
```

Dynamic HTTP suites run against a cloned throwaway `dm_platform_test_*` database that is automatically dropped afterward, leaving `dm_platform` untouched.

## Documentation
- [Endpoint Inventory (`docs/ENDPOINTS.md`)](docs/ENDPOINTS.md) & [`docs/endpoints.json`](docs/endpoints.json)
- [Operations Runbook (`docs/RUNBOOK.md`)](docs/RUNBOOK.md)
- [Security Audit (`docs/AUDIT.md`)](docs/AUDIT.md)
- [Architecture Decisions (`docs/DECISIONS.md`)](docs/DECISIONS.md)
- [Open Questions (`docs/OPEN_QUESTIONS.md`)](docs/OPEN_QUESTIONS.md)
