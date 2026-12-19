# Anime Explorer — Full-Stack Laravel Web Application

Anime Explorer is a full-stack web application built with PHP and Laravel as part of an academic Software Engineering & Emerging Technologies project.

The application allows users to discover top-rated anime, search across the MyAnimeList catalog via the Jikan v4 REST API, read details with automatically translated Spanish synopses through the MyMemory Translation API, create personal accounts, and manage a persistent list of favorite titles stored in SQLite.

> **Note:** This is an academic portfolio project intended for local execution and technical demonstration. It is not deployed to or hardened for a production environment.

---

## Tech Stack

- **Backend:** PHP 8.2+, Laravel 12, Laravel HTTP Client (Guzzle)
- **Database & Storage:** SQLite (database-backed sessions, cache, and persistent favorites)
- **Frontend:** Blade templates, Bootstrap 5.3.3 (CDN), Bootstrap Icons, Outfit typography, custom dark-theme CSS variables, and native `fetch()` AJAX (`package.json` and `vite.config.js` also include the default Laravel 12 Vite + Tailwind CSS build setup)
- **External APIs:** Jikan REST API v4 (`api.jikan.moe`), MyMemory Translation API (`api.mymemory.translated.net`)
- **Testing & Quality:** PHPUnit 11 (`Http::fake()`, `Http::preventStrayRequests()`, in-memory SQLite), Laravel Pint
- **Performance Instrumentation:** Laravel Debugbar, custom `PerformanceService`, `PerformanceLogger` middleware, and `anime:benchmark` Artisan command

---

## Implemented Features

- **Landing Page (`/`):** Hero section with animated backdrop orbs, search bar, genre quick-filter chips, and "Top Destacados" / "Tendencias" sections split from the top anime feed.
- **Top Anime Catalog (`/top`):** Paginated grid displaying rank badges, scores, format, release year, and episode counts.
- **Anime Search (`/search`):** Keyword search with SFW filtering and pagination.
- **Anime Details (`/anime/{id}`):** Blurred poster backdrop, score badge, metadata sidebar (type, duration, status, aired dates, studio, producers, source, rating, MAL rank), genre tags, embedded trailer, Spanish-translated synopsis, and AJAX favorite toggling for authenticated users.
- **Authentication (`/login`, `/register`, `/logout`):** Session-based registration, login (`Auth::attempt()`), password hashing (`Hash::make()`), and CSRF-protected logout.
- **Persistent Favorites (`/favorites`):** User-scoped favorites list persisted in SQLite (`favorites` table) with local metadata snapshots and AJAX toggle (`POST /favorites/toggle`) or removal (`DELETE /favorites/{malId}`).

---

## Architecture Overview

```text
routes/web.php
  ├── HomeController         ──► JikanService (top anime split)
  ├── AnimeController        ──► JikanService (paginated top, search, detail + translation)
  ├── Auth\AuthController    ──► User model & Laravel session Auth
  └── FavoriteController     ──► Favorite model (user-scoped CRUD & AJAX toggle)

app/Services/
  ├── JikanService.php       ──► External HTTP calls, response caching, translation chunking, Debugbar measures
  └── PerformanceService.php ──► microtime(true) timing helper

app/Http/Middleware/
  └── PerformanceLogger.php  ──► Registered in bootstrap/app.php (web stack); logs duration & sets X-Response-Time-Ms

app/Console/Commands/
  └── BenchmarkApi.php       ──► php artisan anime:benchmark (compares cold vs cached Jikan calls)
```

---

## External Integrations & Caching Strategy

All external API communication is encapsulated in `app/Services/JikanService.php` using Laravel's `Http` facade with default TLS certificate verification enabled.

| Operation | Cache Key Pattern | TTL | Notes |
| --- | --- | --- | --- |
| `getTopAnime($page, $limit)` | `top_anime_page_{page}_limit_{limit}` | 30 minutes | Cached only on HTTP 2xx valid JSON |
| `searchAnime($query, $page, $limit)` | `search_anime_{md5(query)}_page_{page}_limit_{limit}` | 15 minutes | Includes `limit` and `page` in cache key |
| `getAnimeById($id)` | `anime_detail_{id}` | 6 hours | Triggers synopsis translation after retrieval |
| `translateToSpanish($text)` | `synopsis_es_{md5(text)}` | 30 days | Splits text into <= 490-char sentence chunks |

**Cache safety:** Failed HTTP responses (4xx/5xx) and connection exceptions return structured fallback arrays (`['error' => true, ...]`) and are **not** written to the cache. Similarly, if a MyMemory translation request fails or returns a non-200 `responseStatus`, the original English text is preserved without polluting the 30-day translation cache.

---

## Security & Error Handling

- **TLS Verification:** Outbound HTTP requests to Jikan and MyMemory use standard TLS certificate verification (`Http::timeout(...)`).
- **Authentication & Authorization:** Passwords are hashed with `Hash::make()`. Favorite routes are protected by `auth` middleware and scoped strictly to `Auth::id()` so users cannot modify or delete another user's favorites.
- **CSRF Protection:** Standard Laravel CSRF tokens are enforced on all form submissions and AJAX `POST /favorites/toggle` requests.
- **Error Resilience:** Network timeouts and API errors are caught, logged via `Log::error()` / `Log::warning()`, and handled gracefully with empty/fallback states. Debugbar performance timers use `try / finally` blocks so active measures are always closed even if an exception occurs.

---

## Local Setup & Installation

### Prerequisites

- PHP >= 8.2 (with `pdo_sqlite`, `openssl`, `curl`, and a valid CA bundle configured for HTTPS requests)
- Composer
- Node.js & npm (for Vite asset compilation)

### Steps

```bash
# 1. Clone the repository
git clone https://github.com/AssuredPigeon/animeExplorerContSol.git
cd animeExplorerContSol

# 2. Install PHP dependencies
composer install

# 3. Configure environment
cp .env.example .env
php artisan key:generate

# 4. Create SQLite database and run migrations
touch database/database.sqlite   # On Windows PowerShell: New-Item database/database.sqlite -ItemType File
php artisan migrate

# 5. Install frontend dependencies and build assets
npm install
npm run build

# 6. Start the local development server
php artisan serve
```

Then open `http://127.0.0.1:8000` in your browser.

---

## Running Tests

Automated tests run against an in-memory SQLite database (`:memory:`) with `array` cache/session drivers, `Http::fake()`, and `Http::preventStrayRequests()`, so **no internet connection is required** to run the test suite:

```bash
php artisan test
```

The test suite covers:

- `tests/Feature/JikanServiceTest.php`: Top anime, search parameters, anime details, legitimate empty results vs. HTTP/connection failures, cache key differentiation (`page` and `limit`), non-poisoning of cache on failure, and MyMemory translation chunking/fallback/caching.
- `tests/Feature/AnimeRouteTest.php`: HTTP responses and rendered content for `/`, `/top`, `/search`, `/anime/{id}`, and `404`/`503` error handling.
- `tests/Feature/AuthTest.php`: Registration, login, invalid credentials rejection, and logout.
- `tests/Feature/FavoriteTest.php`: Guest access restrictions, toggling/deleting own favorites, and cross-user isolation.

---

## Known Limitations

- **Academic Scope:** Built for coursework and portfolio demonstration; not configured for production deployment.
- **Public API Dependency:** Live browsing depends on Jikan API v4 and MyMemory free-tier availability and rate limits.
- **Long Synopsis Latency:** Uncached synopses split into multiple chunks include a `300ms` delay between translation requests to respect MyMemory rate limits.
- **CDN UI Assets:** Layouts load Bootstrap 5.3.3, Bootstrap Icons, and Google Fonts from public CDNs, while the default Laravel Vite + Tailwind scaffold (`resources/css/app.css`) is not referenced by `resources/views/layouts/app.blade.php`.
