# Drinks Wholesale App — Phase 0 (foundations)

Laravel 13 · PHP 8.3 · SQLite by default (set DB_* in `.env` for PostgreSQL/MySQL).

```bash
composer install && cp .env.example .env && php artisan key:generate
php artisan migrate && php artisan serve   # open /register to create the first business
php artisan test                           # 78 tests
```

Phase 0 = auth, app shell + sidebar, business / single store / team, roles & permission matrix (server-enforced),
settings storage, Nigerian defaults (NGN, en-NG, DD/MM/YYYY, configurable VAT). Later-phase sidebar items are
permission-gated placeholder pages. Mail defaults to the `log` driver (reset links / sign-in codes appear in `storage/logs`).
