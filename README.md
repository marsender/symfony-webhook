# symfony-webhook

![CI](https://github.com/marsender/symfony-webhook/workflows/CI/badge.svg)
![Code Coverage](https://github.com/marsender/symfony-webhook/raw/main/.github/badges/coverage.svg)

A Symfony 8 application that receives GitHub, GitLab and Forgejo issue webhooks, and Facility ticket webhooks, and updates the cards of Mattermost boards. For GitHub, GitLab and Forgejo:

- an opened issue creates a card, unless it is created with the `no-card` label;
- a closed issue sets the card to its closed status and sets the end date;
- a reopened issue restores the open status and removes the end date.

For Facility, a card follows a ticket (a Facility task) that is assigned to the user whose webhook URL is called:

- an active ticket creates a card when it has none. This also happens on an update, because a ticket is often assigned after its creation;
- a done or cancelled ticket sets the card to its closed status and sets the end date;
- a ticket that is active again restores the open status and removes the end date. Every update of an active ticket sets the open status, even when the card was moved to another column;
- a renamed ticket renames the card, and overwrites a title edited on the board;
- a deleted or reassigned ticket keeps its card unchanged;
- a webhook older than the last one applied to the same ticket is ignored, from its `dateModification` field.

The `/board/export` page exports the activity of a board for a period, with the total in days and the amount for a daily rate.

Every page except `/webhook/...` asks for the `admin` login. GitHub, GitLab and Forgejo webhooks must carry the signature or the secret token of their provider. Facility does not sign its webhooks: its secret is a token in the webhook URL.

## Requirements

- PHP 8.4 or later, with PHP-FPM
- Apache 2.4 with `mod_proxy_fcgi`, or the Docker setup of this repository
- Composer, and the `acl` package for `setfacl`
- A Mattermost server with the Boards plugin

## Install on a server

The commands run in the app folder, as the user who deploys (here `didier`), with `www-data` as the PHP-FPM user.

### 1. Clone

```bash
git clone https://github.com/marsender/symfony-webhook.git /opt/git/marsender/symfony-webhook
cd /opt/git/marsender/symfony-webhook
```

### 2. Give `www-data` and the deploy user access to `var/`

Both users can then clear the cache and write the logs, so the deploy needs no `sudo`.

```bash
if ! command -v setfacl >/dev/null; then echo "STOP: setfacl missing (sudo apt-get install -y acl), nothing done"; elif ! id www-data >/dev/null 2>&1; then echo "STOP: no www-data user, nothing done"; else mkdir -p var && sudo setfacl -R -m u:www-data:rwX -m u:didier:rwX var && sudo setfacl -dR -m u:www-data:rwX -m u:didier:rwX var && getfacl -p var/cache | grep -E 'user:|default:user:'; fi
```

### 3. Create `.env.local`

If you have the `.env.local` of the previous install, restore it. Otherwise, create it with these values. The committed `.env` has empty secrets, and the app does not work with them.

| Variable | Value |
|---|---|
| `APP_ENV` | `prod` |
| `APP_SECRET` | a random value: `openssl rand -hex 16` |
| `ADMIN_PASSWORD_HASH` | the hash of the `admin` password: `bin/console security:hash-password`. Quote it with single quotes, because it contains `$`. |
| `GITHUB_WEBHOOK_SECRET`, `GITLAB_WEBHOOK_SECRET` | a random value each: `openssl rand -hex 32`. The same value goes into every webhook of that provider (step 7). Forgejo uses the GitHub secret. |
| `FACILITY_WEBHOOK_SECRET` | a random value: `openssl rand -hex 32`. It goes into the webhook URL of each Facility user (step 7). Leave it empty to reject every Facility webhook. |
| `MATTERMOST_AUTH_TOKEN` | a Mattermost personal access token, or leave it empty and set `MATTERMOST_LOGIN_USER` and `MATTERMOST_LOGIN_PASSWORD` |
| `MATTERMOST_API_URL` | `https://<mattermost host>/api/v4/users/login` |
| `MATTERMOST_BOARD_API_URL` | `https://<mattermost host>/plugins/focalboard/api/v2` |
| `MATTERMOST_BOARD_CONFIG` | `app/mattermost_board_prod.yaml` |
| `BOARD_DAILY_RATE` | the default daily rate of the export form |
| `BOARD_EXPORT_PATH` | optional: a folder where each export is also saved, in a subfolder per board |

Then allow only you and `www-data` to read the file:

```bash
setfacl -m u:www-data:r .env.local && chmod o-r .env.local
```

### 4. Create the board config

`app/mattermost_board_prod.yaml` is not in git. It maps each repository to a board, and each GitHub, GitLab or Forgejo user to a Mattermost user id. Restore it from the previous install, or start from `app/mattermost_board.yaml`, which documents the format.

For Facility, add two entries:

- under `repos`, a `facility` key that names the board of the tickets. Without it, the app logs an error and creates no card: the tickets never go to the `default` board
- under `users`, a `facility:<user id>` key for each Facility user who sends webhooks, for example `facility:7`. This user becomes the creator and the assignee of the card. When the user is missing, the app logs an error and creates no card

### 5. Install the packages and build

`composer install` clears the cache, which needs the `APP_SECRET` of step 3.

```bash
composer install --no-dev --optimize-autoloader && composer deploy
```

### 6. Configure Apache

In the virtual host, the `<Directory>` block of `public/` needs:

```apache
FallbackResource /index.php
# The app checks the login itself: PHP-FPM needs the Authorization header
CGIPassAuth On
Require all granted
```

Do not add an Apache Basic auth: the browser can send only one login, and the app asks for its own. Do not add a global `Header add Set-Cookie` either: it creates a cookie instead of changing the flags of the existing ones. The app sets its own cookie flags.

### 7. Configure the webhook senders

In each GitHub repository, in Settings > Webhooks:

- Payload URL: `https://webhook.example.com/webhook/github`
- Content type: `application/json`
- Secret: the value of `GITHUB_WEBHOOK_SECRET`
- Events: "Let me select individual events", then "Issues"

In each Forgejo repository, in Settings > Webhooks > Add webhook > Forgejo:

- Target URL: `https://webhook.example.com/webhook/github`, because Forgejo signs and formats its webhooks as GitHub does
- HTTP method: `POST`
- POST content type: `application/json`
- Secret: the value of `GITHUB_WEBHOOK_SECRET`
- Trigger on: "Custom events", then only "Modification" under "Issue events"

In each GitLab project, in Settings > Webhooks:

- URL: `https://webhook.example.com/webhook/gitlab`
- Secret token: the value of `GITLAB_WEBHOOK_SECRET`
- Trigger: "Issues events"

In Facility, each user who wants cards pastes this URL in their outgoing webhook settings, as the URL for tasks (planification):

- URL: `https://webhook.example.com/webhook/facility?token=<the value of FACILITY_WEBHOOK_SECRET>`

The secret is part of the URL, so the access log of the web server contains it. Give access to this log only to the people who may know the secret. The app replaces the token with `REDACTED` in its own logs.

To list the repositories that already send webhooks to the app, with the `gh` and `glab` CLIs:

```bash
gh api "repos/<owner>/<repo>/hooks" --jq '.[] | select(.config.url | test("/webhook/")) | .config.url'
glab api "projects/<group>%2F<project>/hooks" | jq -r '.[] | select(.url | test("/webhook/")) | .url'
```

When a secret changes, update every webhook of that provider. The GitHub secret is also in the Forgejo webhooks.

### 8. Monitor with Uptime Kuma

The monitor sends a signed GitHub request whose payload has no issue, so the app answers 202 and changes nothing. A 202 shows that Apache, PHP and the app work, and that the app reads the GitHub secret.

Generate the header on the server, in the app folder. It prints a signature, not the secret:

```bash
secret=$(grep -E '^GITHUB_WEBHOOK_SECRET=' .env.local 2>/dev/null | tail -1 | cut -d= -f2- | tr -d "'\"")
body='{"sender":{"login":"uptime-kuma"},"repository":{"full_name":"uptime-kuma/monitor"}}'
if [ -n "$secret" ]; then
  printf '{"X-Hub-Signature-256": "sha256=%s"}\n' "$(printf '%s' "$body" | openssl dgst -sha256 -hmac "$secret" -r | cut -d' ' -f1)"
else
  echo "STOP: GITHUB_WEBHOOK_SECRET not found in .env.local, nothing done"
fi
unset secret
```

Then add an HTTP(s) monitor:

| Field | Value |
|---|---|
| URL | `https://webhook.example.com/webhook/github` |
| Method | POST |
| Body Encoding | JSON |
| Body | `{"sender":{"login":"uptime-kuma"},"repository":{"full_name":"uptime-kuma/monitor"}}` |
| Headers | the JSON printed by the command above |
| Accepted Status Codes | 200-299 |
| Authentication | None |

Uptime Kuma sends the body in compact JSON, which is the form the signature covers: do not add spaces to it. A 401 means that the GitHub secret changed: generate the header again.

## Deploy an update

On the server, in the app folder, once the commits are pushed to `main`:

```bash
cmd/deploy.sh
```

[cmd/deploy.sh](cmd/deploy.sh) pulls `main`, installs the packages and runs `composer deploy`. It checks first that `.env.local` sets `APP_ENV=prod` and that the repo has no local changes, and prints `STOP` otherwise. Then it stops at the first failing step and ends with `DEPLOY OK` or `DEPLOY FAILED`. It needs no `sudo`, thanks to the ACLs of step 2.

Its `--no-dev` leaves the test and code quality tools off the server: CI runs the tests on every push. PHP-FPM needs no restart when OPcache checks the file dates (`opcache.validate_timestamps` on, the default) and preloading is off (`opcache.preload` empty). Check both with `php-fpm8.5 -i | grep -E '^opcache.(validate_timestamps|preload) '`.

## Board export script

A script that exports the boards of the month from a local install can read the `admin` login from `~/.netrc`, for example with `curl --netrc`:

```
machine symfony-webhook.localhost login admin password <local admin password>
```

Run `chmod 600 ~/.netrc` after you edit it.

## Development

### Docker

```bash
HTTP_PORT=8080 HTTPS_PORT=8443 HTTP3_PORT=8443 docker compose up -d --wait
```

Browse `https://localhost:8443`. In dev, `APP_SECRET` comes from `.env.dev`. Set `ADMIN_PASSWORD_HASH` in `.env.local` to log in.

```bash
docker compose stop
```

Run Composer and its checks on the host, not in the `php` container. The container runs as root, so the files that it writes in the project belong to root.

```bash
composer test     # PHPUnit, and the coverage badge
composer phpstan
composer rector
composer fix      # rector, tests and both code style fixers
```

### Local Apache

A local virtual host works like the server one (step 6). It also needs `CGIPassAuth On`, or the login is never accepted.

### Useful commands

```bash
bin/console debug:asset-map --full   # mapped assets
bin/console importmap:outdated       # outdated JS packages
bin/console importmap:update         # update them
bin/console make:webhook             # create a webhook parser and consumer
```

## References

- [Symfony Webhook doc](https://symfony.com/doc/current/webhook.html)
- [Webhook and RemoteEvent Components](https://symfony.com/blog/new-in-symfony-6-3-webhook-and-remoteevent-components)
- [JoliCode Symfony Webhook & RemoteEvent](https://jolicode.com/blog/symfony-webhook-remoteevent-or-how-to-simplify-external-event-management)
