# Deployment

This document describes how to release the Solar app to the production Docker stack and how its scheduled jobs
(the "cron jobs") run there.

For first-time server setup (Cloudflare Tunnel, security model, crash recovery) see
[docker/production/README.md](../docker/production/README.md). Note that `docker-compose.prod.yml` and
`.env.docker.example` state that no `CLOUDFLARE_TUNNEL_TOKEN` is needed, while step 2 of that README still describes
the token flow.

All commands below are run on the Docker host from the project directory.

## Which compose file

| File                      | Purpose                         | Services             | Runs the scheduler |
|:--------------------------|:--------------------------------|:---------------------|:-------------------|
| `docker-compose.prod.yml` | Production                      | `app`, `cloudflared` | Yes                |
| `docker-compose.yml`      | Laravel Sail, local development | `laravel.test`       | No                 |

Production must be started with `-f docker-compose.prod.yml`. `docker-compose.yml` is the Sail development stack: it
publishes port 80, mounts the source directory and only runs the web server.

## Scheduled jobs

### Does a compose file need to change?

No. Neither compose file needs to be modified, and no cron job is needed on the Docker host.

The production image already runs Laravel's scheduler inside the `app` container:

1. `docker/production/Dockerfile` starts Supervisor as the container's main process.
2. `docker/production/supervisord.conf` has a `scheduler` program that runs the Artisan command
   `php artisan schedule:run` in a loop, about once a minute.
3. `schedule:run` reads the schedule from `routes/console.php` and starts every Artisan command that is due in the
   current minute.

So the trigger is an Artisan command (`schedule:run`), and each scheduled job is itself an Artisan command. The
schedule is part of the application code: a new or changed entry in `routes/console.php` takes effect as soon as the
image is rebuilt and the container recreated (see [Release procedure](#release-procedure)).

### What is scheduled

| Artisan command               | When                                | Purpose                                                             |
|:------------------------------|:------------------------------------|:--------------------------------------------------------------------|
| `app:refresh-octopus-tariffs` | Daily at 16:30 Europe/London        | Fetch the account's import and export rates (last 24 h, next 48 h)  |
| `app:forecast`                | Daily at 00:00, 08:02 and 16:04 UTC | Fetch the Solcast forecast and estimated actuals                    |
| `app:backup-database`         | Daily at 00:00 (`APP_TIMEZONE`)     | Checkpoint and copy the SQLite database to `storage/app/backups`    |
| `inspire`                     | Hourly                              | Laravel's sample command; prints a quote                            |

The tariff refresh and the Solcast fetch use `withoutOverlapping()`. Its locks are stored in the `cache_locks` table
(`CACHE_STORE=database`), which the base migrations create.

Check what the container will run, and when each job is next due:

```shell
docker compose -f docker-compose.prod.yml exec app php artisan schedule:list
```

### Things the scheduler depends on

- **The image must contain the new code.** The source is copied into the image at build time; it is not mounted from
  the host. After `git pull` the scheduler keeps running the old schedule until the image is rebuilt.
- **The Octopus settings must be set** in `.env` (see [Environment](#environment)). Without them the 16:30 refresh
  runs and fails with a "must be configured" message in the log.
- **The container must be running at the due minute.** A job that was due while the container was stopped is not
  caught up; run it manually (see [Run a command manually](#run-a-command-manually)).

### Known limitation: a skipped minute

The `scheduler` program runs `schedule:run`, waits 60 seconds, and repeats. Each pass therefore starts slightly more
than 60 seconds after the previous one, so now and then a whole minute gets no pass. A job due in exactly that minute
is not run that day. How often this happens has not been measured.

The effect is limited:

- A missed tariff refresh is covered by the previous day's run, which fetches 48 hours ahead. Generating a strategy
  also fetches the tariff when rates are missing, and so does the tariff chart on the Dashboard.
- A missed Solcast fetch leaves the stored forecast up to eight hours older until the next run.
- A missed backup leaves the previous day's backup as the latest.

To remove the limitation, the loop can be replaced by Laravel's own minute-aligned scheduler process. This change has
not been made or tested. In `docker/production/supervisord.conf`:

```ini
[program:scheduler]
command=/usr/local/bin/php /var/www/html/artisan schedule:work
```

### Local development

The Sail stack (`docker-compose.yml`) and Laravel Herd do not run the scheduler. To run it locally in the foreground:

```shell
php artisan schedule:work
# or, with Sail
./vendor/bin/sail artisan schedule:work
```

## Environment

The production `.env` is created from `.env.docker.example`. It is not copied into the image; the `app` container
receives it through `env_file` and caches the configuration when it starts.

Settings used by the tariff refresh and the Octopus usage download:

| Variable                       | Needed for                                             |
|:-------------------------------|:-------------------------------------------------------|
| `OCTOPUS_API_KEY`              | All Octopus requests                                   |
| `OCTOPUS_ACCOUNT`              | Finding the account's tariff agreements                |
| `OCTOPUS_IMPORT_MPAN`          | Import tariff and import usage                         |
| `OCTOPUS_EXPORT_MPAN`          | Export tariff and export usage                         |
| `OCTOPUS_IMPORT_SERIAL_NUMBER` | Import usage                                           |
| `OCTOPUS_EXPORT_SERIAL_NUMBER` | Export usage                                           |
| `OCTOPUS_API_BASE_URL`         | Optional; defaults to `https://api.oegb-kraken.energy` |

After editing `.env`, recreate the container. `docker compose restart` does not re-read `.env`:

```shell
docker compose -f docker-compose.prod.yml up -d --force-recreate app
```

## Release procedure

1. Back up the database:

   ```shell
   docker compose -f docker-compose.prod.yml exec app php artisan app:backup-database
   ```

2. Fetch the release:

   ```shell
   git pull
   ```

3. Rebuild the image and recreate the containers:

   ```shell
   docker compose -f docker-compose.prod.yml up -d --build
   ```

4. Apply the database migrations. They are not run automatically when the container starts:

   ```shell
   docker compose -f docker-compose.prod.yml exec app php artisan migrate --force
   ```

   Between steps 3 and 4 the new code runs against the old database schema for a short time. Avoid generating a
   strategy until step 4 has finished.

5. Verify:

   ```shell
   # Both services running, app healthy
   docker compose -f docker-compose.prod.yml ps

   # No pending migrations
   docker compose -f docker-compose.prod.yml exec app php artisan migrate:status

   # The schedule of this release
   docker compose -f docker-compose.prod.yml exec app php artisan schedule:list

   # Startup and scheduler output
   docker compose -f docker-compose.prod.yml logs --since 10m app
   ```

## One-off steps for the account tariff release

The release that adds the account tariff refresh, the battery storage cost and the Cost page needs these steps once,
after the [Release procedure](#release-procedure):

1. Confirm with `php artisan migrate:status` that step 4 ran the migration
   `2026_12_12_104127_add_battery_average_cost_to_strategies_table`. It adds the `battery_average_cost` column to
   `strategies`.
2. Set the Octopus variables in `.env` and recreate the container (see [Environment](#environment)).
3. Backfill the tariff rates from the date the current tariff started. Replace the date as needed:

   ```shell
   docker compose -f docker-compose.prod.yml exec app php artisan app:refresh-octopus-tariffs --from=2026-11-09
   ```

   The same can be done in the web app: **Strategies → Fetch Tariff**, with the date in **Backfill from**.

   A successful run reports
   `Octopus tariff rates refreshed; missing half-hour slots: import 0, export 0.` A non-zero count means Octopus
   returned no rate for that many half-hour slots.

4. A strategy that was generated before the backfill keeps the prices it was generated with. To reprice a cycle,
   delete its rows on the Strategies page and generate it again.

Until step 3 has run, the rate tables still contain the rates that were downloaded before this release for the
period since the tariff changed.

## Run a command manually

```shell
# Refresh the Octopus tariff rates (last 24 hours and next 48 hours)
docker compose -f docker-compose.prod.yml exec app php artisan app:refresh-octopus-tariffs

# Also fetch the rates since a Europe/London date (YYYY-MM-DD)
docker compose -f docker-compose.prod.yml exec app php artisan app:refresh-octopus-tariffs --from=2026-11-09

# Account sync, usage import and export, then the tariff refresh
docker compose -f docker-compose.prod.yml exec app php artisan app:octopus

# Fetch Solcast now (respects the daily cap, minimum intervals and backoff)
docker compose -f docker-compose.prod.yml exec app php artisan app:forecast

# Back up the database now
docker compose -f docker-compose.prod.yml exec app php artisan app:backup-database
```

`app:refresh-octopus-tariffs` exits with `0` on success and `1` on failure, and prints the reason.

## Monitor and recover

```shell
# Follow the application log (scheduler output, refreshes, failures)
docker compose -f docker-compose.prod.yml logs -f app

# Only the tariff refresh lines of the last day
docker compose -f docker-compose.prod.yml logs --since 24h app | grep -i tariff
```

Each tariff refresh logs `RefreshOctopusTariffsCommand started` and then `finished` or `failed`.

- **No scheduler output at all:** restart the container, which restarts Supervisor and the scheduler:

  ```shell
  docker compose -f docker-compose.prod.yml restart app
  ```

- **A scheduled command never starts and the log has no error:** a `withoutOverlapping()` lock may be left from a run
  that was killed (locks expire after 24 hours). Clear the locks and run the command once manually:

  ```shell
  docker compose -f docker-compose.prod.yml exec app php artisan schedule:clear-cache
  docker compose -f docker-compose.prod.yml exec app php artisan app:refresh-octopus-tariffs
  ```

Solcast-specific monitoring and recovery is described in
[solcast-api-allowance.md](solcast-api-allowance.md#scheduling-and-operations).

## Roll back

1. If the release added migrations, roll them back while the new code is still running. Use the number of migrations
   the release added:

   ```shell
   docker compose -f docker-compose.prod.yml exec app php artisan migrate:rollback --step=1 --force
   ```

2. Check out the previous release and rebuild:

   ```shell
   git checkout <previous-commit>
   docker compose -f docker-compose.prod.yml up -d --build
   ```

To restore the database from a backup instead, stop the app, replace the database file and remove the write-ahead
log files that belong to the replaced database:

```shell
docker compose -f docker-compose.prod.yml stop app
cp storage/app/backups/database-<timestamp>.sqlite database/database.sqlite
rm -f database/database.sqlite-wal database/database.sqlite-shm
docker compose -f docker-compose.prod.yml start app
```
