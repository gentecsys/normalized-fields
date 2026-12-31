# ACF repeater queries in plain SQL

The test behind the article [Why ACF repeater queries are slow](https://normalized-fields.com/articles/slow-acf-repeater-queries/). It makes 100,000 events with five sessions each in an empty MariaDB, 6.6 million `wp_postmeta` rows, and compares three ways to find the events with a session on one evening. No WordPress or plugin needed.

```bash
docker run -d --name repeater-test -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e MARIADB_DATABASE=t \
	mariadb:10.11 --innodb-buffer-pool-size=2G --innodb-log-file-size=1G
sleep 20
docker exec -i repeater-test mariadb t < setup.sql    # about a minute
docker exec -i repeater-test mariadb t < queries.sql
docker exec -i repeater-test mariadb t < indexes.sql
docker exec -i repeater-test mariadb t < queries.sql
docker rm -f -v repeater-test
```
