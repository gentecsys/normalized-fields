---
title: WP-CLI
description: Move from ACF, deploy and move content from the command line.
sidebar:
  order: 8
---

## Move from ACF

ACF stays active until the numbers match:

```bash
wp nf port scan                  # what will be copied, writes nothing
wp nf port run --group=all       # copy the values
wp nf port verify --group=all    # compare ACF and NF
```

Then follow [Migrating from ACF](/migrating-from-acf/) to let NF take over, collection by collection.

## After each deploy

```bash
wp nf upgrade
wp cron event run --due-now
```

`wp nf upgrade` does nothing when the tables are current, so it's safe in every deploy script.

## Fill the indexed columns now

```bash
wp nf pivot sync --dry-run       # which fields would get a column
wp nf pivot sync --rebuild
```

## Copy collections and content to another site

```bash
wp nf schema export --format=nf --file=collections.json
wp nf content export content.zip --types=post,term

# On the other site:
wp nf schema import collections.json --mode=update --dry-run
wp nf content import content.zip --dry-run
```

Remove `--dry-run` once the report looks right. All commands: [WP-CLI Commands](/wp-cli-commands/).
