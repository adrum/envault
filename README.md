<p align="center">
    <a href="https://github.com/adrum/envault"><img src="https://user-images.githubusercontent.com/41773797/103277136-3cf26880-49c0-11eb-8e8d-a8feec4f27a2.png" alt="Envault banner" style="width: 100%; max-width: 800px;" /></a>
</p>

<h1 align="center">Envault</h1>

<p align="center">
    <a href="https://github.com/adrum/envault/actions/workflows/tests.yml"><img alt="Tests" src="https://img.shields.io/github/actions/workflow/status/adrum/envault/tests.yml?branch=main&label=Tests&style=for-the-badge&logo=github"></a>
    <a href="https://laravel.com"><img alt="Laravel 13" src="https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel"></a>
    <a href="https://inertiajs.com"><img alt="Inertia + React" src="https://img.shields.io/badge/Inertia-React-9553E9?style=for-the-badge&logo=react"></a>
    <a href="https://php.net"><img alt="PHP 8.4+" src="https://img.shields.io/badge/PHP-8.4+-777BB4?style=for-the-badge&logo=php"></a>
</p>

Envault is a self-hosted tool for sharing `.env` secrets with your team. It keeps everyone's local `.env` files in sync across all your projects and environments.

**[Read the documentation →](https://adrum.github.io/envault/)**

## Features

- **Apps and environments**: keep variables per app and per environment, with version history and rollback.
- **CLI sync**: `envault login` shows a code you approve in the browser (no tokens to copy), and `envault pull` writes your `.env`. See the [Envault CLI](https://github.com/adrum/envault-cli).
- **Rotation flags**: mark leaked or stale variables as needing rotation, then rotate or dismiss them from one queue. [Docs](https://adrum.github.io/envault/rotations.html)
- **Secret generators**: one click generates `APP_KEY`, passwords, JWT secrets, Passport and VAPID key pairs, and more. [Docs](https://adrum.github.io/envault/generating-secrets.html)
- **MCP server**: AI agents can check whether a secret they found is stored in Envault and flag it for rotation, without ever seeing values. [Docs](https://adrum.github.io/envault/mcp.html)
- **Team access**: per-app collaborators, SSO, email-code sign-in, Slack notifications and webhooks.

## Install the CLI

```sh
curl -fsSL https://raw.githubusercontent.com/adrum/envault-cli/main/install.sh | sh
envault login https://envault.example.com
envault link --app my-app --env local
envault pull
```

The setup panel on each app shows the exact commands. See the [CLI docs](https://adrum.github.io/envault-cli/) for multiple servers, updates and migrating from `npx envault`.

## Running with Docker

The image runs FrankenPHP with the scheduler and queue worker under supervisord.

### compose.yml

```yaml
services:
  app:
    image: ghcr.io/adrum/envault:3
    ports:
      - "8080:80"
    env_file:
      - .env
    depends_on:
      - db
      - redis

  db:
    image: mysql:8
    environment:
      MYSQL_DATABASE: envault
      MYSQL_USER: envault
      MYSQL_PASSWORD: secret
      MYSQL_ROOT_PASSWORD: secret
    volumes:
      - db-data:/var/lib/mysql

  redis:
    image: redis:7-alpine
    command: redis-server --appendonly yes
    volumes:
      - redis-data:/data

volumes:
  db-data:
  redis-data:
```

### .env

```
APP_KEY=
APP_URL=http://localhost:8080

DB_CONNECTION=mysql
DB_HOST=db
DB_DATABASE=envault
DB_USERNAME=envault
DB_PASSWORD=secret

REDIS_HOST=redis
```

Generate an `APP_KEY`:

```sh
docker run --rm composer:2 php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
```

Then start it:

```sh
docker compose up -d
```

Envault runs at <http://localhost:8080>. Migrations run on container start.

To use the MCP server or `envault login`, also set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. See [Deployment](https://adrum.github.io/envault/deployment.html).

## Running without Docker

Requirements: PHP 8.4+, Composer, Node with pnpm, a database, and a mail provider.

1. Clone this repository, then run `composer install` and `pnpm install && pnpm run build`.
2. Copy `.env.example` to `.env` and run `php artisan key:generate`.
3. Set `APP_URL`, your database and your mail settings in `.env`.
4. Run `php artisan migrate`.
5. Schedule `php artisan schedule:run` every minute and run a queue worker.
6. Visit your server URL and set up the owner account.

### Updating

```sh
composer install --no-dev
pnpm install && pnpm run build
php artisan migrate --force
php artisan optimize
php artisan queue:restart
```

Release notes list any one-off steps, such as `php artisan envault:fingerprint-versions` when upgrading to 3.9.

## Need help?

- Bugs and feature requests: [open an issue](https://github.com/adrum/envault/issues/new).
- Vulnerabilities: [report them privately](https://github.com/adrum/envault/security/advisories/new). See the [security policy](SECURITY.md).

## Credits

Envault was created by the [envault/envault](https://github.com/envault/envault) project. This fork is maintained at [adrum/envault](https://github.com/adrum/envault). MIT licensed.
