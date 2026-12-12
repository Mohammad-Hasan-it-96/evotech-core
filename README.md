# evotech-core

The API of the **EVOTECH Platform** — the central backend for EVOTECH's products:
the public catalog, company subscriptions and licences, device apps (Fawateer,
SmartAgent, دفتر حسابات), the Download Center, payments, notifications and reports.

The website and the staff dashboard live in the separate
[`evotech-web`](https://github.com/Mohammad-Hasan-it-96/evotech-web) repo (Next.js).

**Stack:** Laravel 12 · PHP 8.2+ (CI on 8.4) · MySQL · Sanctum · a modular monolith
under `modules/` (15 modules).

## Quick start

```bash
composer setup                 # install, .env, key, migrate, npm build
php artisan db:seed            # product catalog + admin user (ADMIN_EMAIL / ADMIN_PASSWORD)
composer dev                   # API on http://localhost:8000 + queue + logs
```

Local development uses MySQL (set `DB_*` in `.env`); tests use in-memory SQLite.
For the dashboard on `localhost:3000`, keep `CORS_EXTRA_ORIGINS=http://localhost:3000`.

## Checks (all run in CI)

```bash
./vendor/bin/pint --test       # code style
composer analyse               # PHPStan (level max)
composer test                  # test suite
composer openapi               # regenerate docs/api/openapi.json — commit the result
```

A merge to `main` deploys to production automatically.

## Documentation

| Doc | What it covers |
|---|---|
| [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) | The binding architecture rules |
| [`docs/ROADMAP.md`](docs/ROADMAP.md) | What is built and what is planned |
| [`docs/adr/`](docs/adr/) | Design decisions (ADRs) |
| [`docs/modules/`](docs/modules/) | One doc per module |
| [`docs/api/`](docs/api/) | OpenAPI spec and the device-app contract |
| [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) | Server setup and deploys |
