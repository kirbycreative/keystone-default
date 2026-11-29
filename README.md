<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Project dependencies

The server-to-server contract between this client and Kirby Creative is documented in
[`docs/CLIENT_SITE_API_REQUIREMENTS.md`](docs/CLIENT_SITE_API_REQUIREMENTS.md). Client installations
must use that API boundary for AI work and must not contain AI-provider credentials.

Juice is owned and distributed by the Keystone package at:

```text
vendor/keystone/admin/resources/js/juice
```

The client imports Juice only through Keystone. Do not add a second site-local
Juice checkout; Composer installs the package-owned version used by the Vite
entry point, style watcher, and generated models.

The production image installs the private `keystone/admin` Composer package
using BuildKit SSH forwarding. Configure the repository secret
`KEYSTONE_TOOLKIT_SSH_KEY` with a read-only deploy key for the Keystone package.
For local builds, load the same authorized key into your SSH agent and run:

```bash
docker build --ssh default -t keystone-client .
```

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Local Keystone development

Use a Composer path repository to link the client directly to the shared package:

```powershell
./scripts/use-local-keystone.ps1 -Path '../../Keystone'
```

This creates ignored `composer.local.json` and `composer.local.lock` files and
installs `vendor/keystone/admin` as a directory link (a junction on Windows).
The previous vendor checkout is preserved under `storage/app/keystone-backup-*`.
Edit Keystone in the shared source; no copying or syncing is needed for PHP,
Blade, Juice, or styles. Run `npm run dev` for asset updates while editing,
or `npm run build` to compile assets once.

For subsequent local dependency installs/updates, use
`$env:COMPOSER = 'composer.local.json'; composer install` (or `update`) in PowerShell. Rerun the setup
script after changing the main Composer manifest or restoring production dependencies.
Normal `composer.json` and `composer.lock` continue to define released production
packages; local manifests and backups are excluded from Git and Docker.
