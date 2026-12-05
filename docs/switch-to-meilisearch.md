---
title: Switch to Meilisearch
weight: 20
description: Move from the database engine to Meilisearch, fill its indexes, and keep an eye on their health.
doc_type: how-to
---

You end up with searches answered by Meilisearch, with every index created and filled, and with the database as a fallback if the engine ever fails.

## Before you start

- `filagora/filagora-search` installed, and at least one registered index. The forums and the CMS register theirs when this package is installed.
- A running Meilisearch server and its key.

## Steps

1. Point the package at the server in your environment file:

   ```bash
   FILAGORA_SEARCH_ENGINE=meilisearch
   MEILISEARCH_HOST=http://localhost:7700
   MEILISEARCH_KEY=your-key
   ```

2. Create the indexes and apply their settings:

   ```bash
   php artisan filagora:search:sync-settings
   ```

3. Send every searchable row to the engine:

   ```bash
   php artisan filagora:search:reindex --flush
   ```

   For a large index, go in steps, for example `--index=threads --from-id=5000 --batch-size=200 --sleep-ms=50`.

4. Keep it fresh without slowing saves down, if you like, by indexing on the queue:

   ```bash
   FILAGORA_SEARCH_QUEUE=true
   ```

5. Check it:

   ```bash
   php artisan filagora:search:check-health
   ```

   It compares each index with its expected document count and looks for failed indexing tasks. It exits non-zero on a problem, so you can run it from a scheduler or a monitor. `filagora:doctor` also reports the engine's health.

## Check it worked

A search returns hits from Meilisearch. Meilisearch applies changes after it has answered, so a failure shows up as a failed task, and the health check finds it. If the engine throws, searches are answered from the database for `circuit.cooldown_seconds` and the failure is logged, so people still get results.

By default every word of a query must match. A query can ask for `MatchingStrategy::Last` instead, which Meilisearch answers by dropping words from the end until something matches.

## Related

- [Add a search index](/docs/packages/search/add-a-search-index/)
- [Write a search engine](/docs/packages/search/write-a-search-engine/)
- [Search package reference](/docs/packages/search/)
