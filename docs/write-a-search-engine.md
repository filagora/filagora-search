---
title: Write a search engine
weight: 30
description: Add an engine such as Elasticsearch or Typesense, register it by name, and prove it behaves like the built-in ones.
doc_type: how-to
---

You end up with an engine you can select by name in the configuration, that passes the same conformance checks as the built-in ones.

## Before you start

- `filagora/filagora-search` installed.
- Access to the engine's client or HTTP API.

## Steps

1. Implement `Filagora\Search\Contracts\SearchEngine`. Its methods are:

   | Method | What it does |
   | --- | --- |
   | `name()` | The engine's name |
   | `syncSettings()` | Create the index if needed, and apply its searchable, filterable and sortable fields and synonyms |
   | `index()` | Add documents, replacing any with the same id |
   | `update()` | Merge fields into documents, keeping the fields not given, and create a document that is not there yet |
   | `remove()` | Remove documents by id |
   | `flush()` | Remove every document, keeping the index and its settings |
   | `search()` | Answer a `SearchQuery` with a `SearchResult` of ids |
   | `stats()` | Say how many documents there are, or `null` when it cannot |
   | `capabilities()` | List what the engine can do, as `Capability` values |

2. Register the engine by name in your service provider's `boot` method:

   ```php
   use Filagora\Search\Support\SearchEngines;
   use Illuminate\Contracts\Container\Container;

   $this->app->make(SearchEngines::class)->extend('typesense', fn (Container $container) => new TypesenseEngine);
   ```

3. Select it:

   ```bash
   FILAGORA_SEARCH_ENGINE=typesense
   ```

4. Prove it behaves like the others by running the conformance checks in your tests. If your engine applies writes later, pass a closure that waits until it has caught up:

   ```php
   use Filagora\Search\Testing\EngineConformance;

   foreach (EngineConformance::checks($engine, fn () => $engine->waitForTasks()) as $name => $check) {
       it("conforms: {$name}", $check);
   }
   ```

## Check it worked

Every conformance check passes. `php artisan filagora:search:check-health` reports the document counts for your engine, and a search returns the same ids as the database engine does for the same data.

## Related

- [Switch to Meilisearch](/docs/packages/search/switch-to-meilisearch/)
- [Search package reference](/docs/packages/search/)
