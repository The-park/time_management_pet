<h1 align="center">DayBook</h1>

<p align="center">
  <em>See where your time goes. Build a day you're proud of.</em>
</p>

<p align="center">
  DayBook is a personal time-accountability web app that turns your daily
  activities into clear <strong>time blocks</strong>, honest
  <strong>efficiency insights</strong>, and practical <strong>goals</strong> —
  so you can stop guessing and start improving.
</p>

---

> ## ⚠️ Demo Data Notice
>
> This repository is published for **review and evaluation only** and contains
> **demo/seed data — no real user data**. Specifically:
>
> - `database/seeders/DemoUserSeeder.php` creates a single demo account
>   (**`demo@daybook.test`** / password: **`password1234`**) with a week of
>   sample time blocks and daily goals.
> - `database/seeders/quotes_data/` contains a curated set of motivational
>   quotes used as sample content.
> - No personal, private, or production data of any kind is included in this
>   repository. If you deploy DayBook yourself, the data you create belongs
>   to you.

## ✨ Features

- **Time blocks** — log what you did and when; gaps are detected and can be
  auto-filled based on your configured threshold.
- **Daily efficiency insights** — see your day split into productive, neutral,
  and unlogged time with a clear efficiency score.
- **Goals that attribute** — set daily goals and see which time blocks actually
  contributed to them, with goal-probability estimates.
- **Daily priorities** — add things-to-do for the day, track them, and roll
  unfinished items over to the next day.
- **Revision Ladder** — a spaced-repetition study planner with review
  scheduling and an immutable review audit log.
- **Smart suggestions** — Markov-chain–based next-activity suggestions from
  your own history.
- **History** — review past days and spot patterns over time.
- **Your logs belong to you** — export your data as JSON and email yourself a
  data backup at any time.
- **Accounts done right** — registration, login, email verification, and
  password reset (Laravel Fortify).
- **Admin console** — user management (suspend / restore / verify / delete),
  administrator management, audit log, domain allow-list, and quote
  management.

## 🛠 Tech Stack

| Layer     | Technology                                  |
|-----------|---------------------------------------------|
| Backend   | PHP 8.2+, [Laravel 12](https://laravel.com) |
| Auth      | [Laravel Fortify](https://laravel.com/docs/fortify) |
| UI        | Blade, [Livewire 3](https://livewire.laravel.com), Alpine.js |
| Styling   | Tailwind CSS 4                               |
| Build     | Vite 7                                       |
| ML        | [php-ai/php-ml](https://php-ai.ml) (Markov suggestions) |
| Database  | MySQL (sessions, cache & queues on `database` driver) |
| Testing   | Pest 3 (PHP) + `node --test` (JS)            |

## 🚀 Getting Started

### Requirements

- PHP **8.2+** (with common extensions for Laravel & MySQL)
- Composer 2
- Node.js 20+ / npm
- MySQL 8+

### Setup

```bash
# 1. Install PHP dependencies
composer install

# 2. Create your environment file and app key
cp .env.example .env
php artisan key:generate

# 3. Configure the database in .env
#    DB_CONNECTION=mysql
#    DB_DATABASE=daybook
#    DB_USERNAME=...
#    DB_PASSWORD=...

# 4. Run migrations (add --seed to load the DEMO data described above)
php artisan migrate --seed

# 5. Install front-end dependencies and build assets
npm install
npm run build        # or: npm run dev (hot reload)

# 6. Serve the app (and a queue worker for backup emails)
php artisan serve
php artisan queue:work
```

Convenience scripts are provided in `composer.json`:

```bash
composer setup   # install + key:generate + migrate + npm install/build
composer dev     # serve + queue:listen + vite concurrently
composer test    # config:clear + full Pest test suite
```

### Demo login

After `php artisan migrate --seed`:

| Field    | Value                  |
|----------|------------------------|
| Email    | `demo@daybook.test`  |
| Password | `password1234`         |

## 🧪 Tests

```bash
composer test          # PHP feature/unit tests (Pest)
npm run test:js        # JavaScript tests
```

## 📄 License

**Proprietary — All rights reserved.** DayBook is *not* open-source. The
code in this repository is published solely for viewing, review, and
evaluation. Any use, copying, modification, distribution, or deployment —
including commercial use — requires **prior written consent and a paid
license** from the copyright holder. See the [LICENSE](LICENSE) file for the
full terms and contact details for licensing requests.