# Cron setup for Normalized Fields

NF runs long work (pivot rebuilds, backfills, verify, statistics and the ACF port) as **background jobs on WP-Cron**. NF does not use Action Scheduler. Every job runs in slices of about 15 seconds (filter `nfields/jobs/budget`) and queues its next slice straight away, so **a job moves forward only as often as WP-Cron fires**. How you set up cron decides whether a 100k-post rebuild takes minutes or days.

## What NF needs

| Need | Why |
| --- | --- |
| WP-Cron fires **every 1–5 minutes** | Each firing runs one slice of each due job. Hourly cron means one 15-second slice per hour. |
| A PHP time limit of **30 s or more** for cron requests | Slices stop at 15 s plus one step; hosts with a lower limit cut slices short (the job resumes, but more slowly). |
| Nothing else | Jobs are only ever queued by an admin action, WP-CLI or a running job. An anonymous request to `wp-cron.php` runs only what those queued; it cannot start a job. Schema upgrades never run from cron (they are manual: the admin button or `wp nfields upgrade`). |

## Recommended: turn off traffic cron and run a real one

WordPress's default WP-Cron fires only when someone visits the site, so a quiet site or a cached site (most visits served by a CDN) may barely run it. Turn it off and trigger it on a schedule instead.

**1. In `wp-config.php`:**

```php
define( 'DISABLE_WP_CRON', true );
```

**2. Add one system cron entry. WP-CLI is preferred** (no HTTP request, no web server time limit, works when `wp-cron.php` is blocked at the server):

```cron
# Every minute: run all due WP-Cron events, including NF jobs.
* * * * * cd /var/www/example.com/htdocs && /usr/local/bin/wp cron event run --due-now --quiet >/dev/null 2>&1
```

Use the PHP user that owns the site (for example `crontab -u www-data -e`) so files the job writes keep the right owner.

**Or over HTTP**, when you can't run WP-CLI on the server:

```cron
*/2 * * * * curl -fsS --max-time 60 https://example.com/wp-cron.php >/dev/null 2>&1
```

Request `wp-cron.php` with no `doing_wp_cron` value.

### Multisite

Each site has its own cron. Run due events for every site:

```cron
*/2 * * * * cd /var/www/example.com/htdocs && /usr/local/bin/wp site list --field=url --archived=0 --deleted=0 | xargs -I{} /usr/local/bin/wp cron event run --due-now --quiet --url={} >/dev/null 2>&1
```

### Pantheon

- Pantheon's WordPress upstream disables WP-Cron and runs **Pantheon Cron once an hour**. That is too slow for NF jobs (one slice an hour), and it does not run on sleeping environments. Multisite on Pantheon uses regular WP-Cron by default. See [Cron for WordPress](https://docs.pantheon.io/guides/wordpress-developer/wordpress-cron).
- Use an external scheduler that calls the site every 1–5 minutes while jobs are running. Either use an HTTP cron service (EasyCron, cron-job.org and similar) on `https://<env>-<site>.pantheonsite.io/wp-cron.php`, or run Terminus from a scheduler you control, for example a GitHub Actions workflow:

```yaml
# .github/workflows/nfields-cron.yml (GitHub schedules run at most every 5 minutes, and may run late)
name: NF cron
on:
  schedule:
    - cron: '*/5 * * * *'
  workflow_dispatch:
jobs:
  cron:
    runs-on: ubuntu-latest
    timeout-minutes: 10
    steps:
      - uses: pantheon-systems/terminus-github-actions@v1
        with:
          pantheon-machine-token: ${{ secrets.PANTHEON_MACHINE_TOKEN }}
      - run: terminus wp my-site.live -- cron event run --due-now
```

- Pantheon caps a cron run at 180 seconds. NF's 15-second slices fit within that.
- For one-off large jobs (the first port, a full rebuild), running them to the end from WP-CLI is faster than waiting for cron: `terminus wp my-site.live -- nfields job run pivot_rebuild --args='{"pivot_id":1}'`.

### Managed hosts

Many managed hosts already run a server cron for WordPress. Check how often it fires: if it's less often than every 5 minutes, add your own entry as above or ask the host to shorten the interval.

## Count recompute

A collection can keep chosen filter combinations warm (the `nfields/count/combinations` filter returns them for a query target). After a save that changes a pivot set, NF queues one `count_recompute` job for that set, and none while one is already queued, so a burst of saves costs one job. The job runs on cron in steps of five combinations and stores each total in the object cache, or in `nfields_count_cache` when there is no persistent object cache. Until cron fires, a combination is counted live on its first request and cached from then on. Anonymous reads never queue the job.

## Count cache cleanup

Sites without a persistent object cache keep cached totals in the `nfields_count_cache` table. A logged-in request or WP-CLI that writes a row queues the `count_cache_cleanup` job, at most once a day. It runs on the next cron firing in one short step and deletes expired rows (24 hours, filter `nfields/count_cache/ttl`) and rows from older versions. Anonymous requests never write to the table or queue the job. If cron doesn't fire, stale rows stay until it does; they are never read, because a row is a hit only at the current version.

## Postmeta mirror drift check

While at least one field is mirrored to the WordPress meta table (the `nfields_mirror_fields` option, the `nfields/compat/mirror_fields` filter or a `mirror` decision on the switch screen), an administrator's page load schedules the daily WP-Cron event `nfields_mirror_drift_check`. When no field is mirrored the event is removed. Each firing queues the `mirror_drift` job, which compares the mirrored copies with NF's values in steps of 100 copies and keeps the result (time, copies checked, copies that differ) for the Health tab. It only reports by default; the filter `nfields/compat/mirror_drift_fix` makes it rewrite differing copies from NF. It writes no NF table, and it is skipped while the schema is behind. On a large site it needs cron to fire every few minutes, like any job. To check now: `wp nfields job run mirror_drift`, or with the rewrite: `wp nfields job run mirror_drift --args='{"fix":true}'`.

## Post type key change and delete

Changing the key of a post type, or deleting a type with the move or trash choice, queues the job `post_type_posts`. Only an administrator action queues it, never a visitor. It handles 200 posts per step when moving (all statuses) and 50 per step when trashing, so on cron it moves as fast as cron fires. A post that cannot be trashed (a plugin blocks it) is skipped and counted in the job state as `failed`. It waits while the NF database update is pending. Run it to the end without cron with `wp nfields job run post_type_posts --args='{"action":"move","from":"old_key","to":"new_key"}'`.

## AI bulk fill

An AI bulk fill (job `ai_bulk_fill`) is queued from the Tools screen or WP-CLI by an administrator and runs as that user. Each slice fills three posts, so a run moves forward only as often as WP-Cron fires; a run of 1,000 posts needs about 330 slices. It stops at its post limit or token budget, and can be paused and resumed. Progress and the values a run replaced are kept in options until the run is undone. The Tools screen checks progress every few seconds while it is open; the run itself still moves only when cron fires.

## Running and checking jobs

```bash
# Start a job and run it to the end in this process (no cron needed):
wp nfields job run pivot_rebuild --args='{"pivot_id":1}'

# Port the values of an ACF field group, or of all groups, from posts, terms, users, comments and options pages
# (what the Tools screen does; resumable, 50 objects a step; needs ACF active), then compare them (read only):
wp nfields port run --group=group_5f1a2b
wp nfields port verify --group=all

# Port the values of every field group on one post type into NF (resumable, 50 posts a step; needs ACF active):
wp nfields job run port_posts --args='{"post_type":"post"}'

# Compare ACF and NF values of one post type (read only; same as `wp nfields port verify --post-type=post`):
wp nfields job run port_verify --args='{"post_type":"post"}'

# Port terms, users, comments or the options pages (kind: term, user, comment, option; 50 a step):
wp nfields job run port_objects --args='{"kind":"term"}'

# Status of a job queued from the admin:
wp nfields job status <job-id>

# Is anything queued, and when is it due?
wp cron event list --hook=nfields_run_job

# Run what is due now (same as one cron firing):
wp cron event run --due-now
```

## Backend copy (MySQL and PostgreSQL)

`wp nfields backend copy` moves the NF tables of the current site between MySQL and PostgreSQL and then compares them row by row and by count. It runs as the `backend_copy` job: one batch of 500 rows (option `--chunk`) of one table per step, so it resumes after an interruption and a repeated batch changes nothing. From WP-CLI it runs to the end in the one process and needs no cron. The job also lives in the job queue, so queued from code with `Plugin::jobs()->start( 'backend_copy' )` it moves only as often as cron fires, in steps of about 15 seconds (filter `nfields/jobs/budget`). The copy refuses to start unless writes are paused (maintenance mode or `NFIELDS_WRITES_PAUSED`), the outbox is empty and the target is empty; the steps around it are in `docs/backend-cutover.md`. The Backend screen in the admin starts the same job ("Copy the data") and shows its progress; started there, it moves only as often as cron fires, and needs `NFIELDS_WRITES_PAUSED` set to true because maintenance mode also stops WP-Cron and the admin. On a network, run it once per site with `--url`.

```bash
# MySQL into the PostgreSQL set in the NFIELDS_PGSQL_* constants, then verify (exits with an error on any mismatch):
wp nfields backend copy

# PostgreSQL back into MySQL:
wp nfields backend copy --direction=to-mysql
```

## PostgreSQL outbox replay

Only when NF data is on PostgreSQL. If PostgreSQL is unreachable when a post is saved, the save still succeeds and the write waits in a queue in the WordPress database. The WP-Cron event `nfields_outbox_replay` applies the queue in order, for about 15 seconds a run (filter `nfields/jobs/budget`). It stops at the first entry that fails and tries again after 1 minute, then 5 minutes, then every 15 minutes; while the circuit breaker is open it waits 30 seconds without counting an attempt. Nothing is dropped. The event only exists while entries wait, so a quiet site has no extra cron work. Like every NF job it moves only as often as cron fires.

```bash
# What is waiting, how many attempts, the last error:
wp nfields outbox status

# Replay now (default 60 seconds of work), same as the cron event:
wp nfields outbox replay

# Is the event queued?
wp cron event list --hook=nfields_outbox_replay
```

### Reconcile (PostgreSQL)

Only when NF data is on PostgreSQL. A delete of a post, term or comment in WordPress and the removal of its values in PostgreSQL are two separate writes, so a failed second write can leave values behind. The daily WP-Cron event `nfields_reconcile_check` (scheduled from the admin, never from a visitor request) starts the background job `pgsql_reconcile`. It reads object IDs from the NF tables 200 at a time, asks WordPress which still exist, and removes the values, pivot rows and archive snapshots (of the object and of its revisions) of the ones that don't. Archive snapshots of objects with no values are not searched for. An object with a write waiting in the outbox is skipped. Like every job it moves only as often as cron fires, and a large site takes several runs. The Health tab shows the last result and any writes still waiting. User values are network-wide and are not part of this check. On multisite each site is checked from its own daily event, which is scheduled when an administrator opens that site's admin. The check assumes WordPress reads from its primary database: a lagging read replica could make a just-created post look missing.

```bash
# Run now and remove what is found:
wp nfields job run pgsql_reconcile

# Only count, remove nothing:
wp nfields job run pgsql_reconcile --args='{"fix":false}'
```

The filter `nfields/reconcile/fix` (default true) makes the daily run report only.

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| A job stays `queued` and its step count never changes | Cron isn't firing: `DISABLE_WP_CRON` is on with no system cron, or a sleeping environment. Check `wp cron event list --hook=nfields_run_job`. |
| A job moves very slowly | Cron fires rarely (hourly host cron, low traffic), or the PHP time limit for cron requests is below 30 s. |
| A job reports `blocked` | The NF database update hasn't been run. Use the admin notice's button or `wp nfields upgrade`; the job resumes afterwards. |
| `running` from two places at once | Expected: a second run returns while the first holds the job's lock. A lock left by a killed request expires after 120 s. |

## A job that keeps failing

If a step of a job throws, NF retries it on the next run. After 3 failed attempts in a row the job is marked `failed`: it stops, nothing more is queued, the action `nfields/jobs/failed` fires (job id, error message) and `wp nfields job status <job-id>` shows the error. Fix the cause, then start the job again (`wp nfields job run ...` or the admin button); a failed job starts over from the beginning.
