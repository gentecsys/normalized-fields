---
title: WP-CLI
description: Move from ACF, deploy and move content from the command line.
sidebar:
  order: 8
---

## Move from ACF

ACF stays active until the numbers match:

```bash
wp nfields port scan                  # what will be copied, writes nothing
wp nfields port run --group=all       # copy the values
wp nfields port verify --group=all    # compare ACF and NF
```

Then follow [Migrating from ACF](/migrating-from-acf/) to let NF take over, collection by collection.

## After each deploy

```bash
wp nfields upgrade
wp cron event run --due-now
```

`wp nfields upgrade` does nothing when the tables are current, so it's safe in every deploy script.

## Fill the indexed columns now

```bash
wp nfields pivot sync --dry-run       # which fields would get a column
wp nfields pivot sync --rebuild
```

## Copy collections and content to another site

```bash
wp nfields schema export --format=nfields --file=collections.json
wp nfields content export content.zip --types=post,term

# On the other site:
wp nfields schema import collections.json --mode=update --dry-run
wp nfields content import content.zip --dry-run
```

Remove `--dry-run` once the report looks right. All commands: [WP-CLI Commands](/wp-cli-commands/).
