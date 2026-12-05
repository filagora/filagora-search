---
title: Add a search index
weight: 10
description: Make one kind of thing searchable, with a document, a database fallback and a search call that returns ids.
doc_type: how-to
---

You end up with a kind of thing, such as articles, that is indexed when it is saved and that you search with one call, whichever engine the site uses.

## Before you start

- `filagora/filagora-search` installed. It uses the `database` engine until you configure another, so nothing else is needed to start.
- An Eloquent model to make searchable.

## Steps

1. Implement `SearchIndex` for the model. The definition names the index and the order in which fields rank, so a match in an earlier `searchable` field ranks above one in a later field:

   ```php
   use Filagora\Search\Contracts\SearchIndex;
   use Filagora\Search\Support\Document;
   use Filagora\Search\Support\Hit;
   use Filagora\Search\Support\IndexDefinition;
   use Filagora\Search\Support\SearchQuery;
   use Filagora\Search\Support\SearchResult;
   use Illuminate\Database\Eloquent\Builder;
   use Illuminate\Database\Eloquent\Model;

   final class ArticleSearchIndex implements SearchIndex
   {
       public function definition(): IndexDefinition
       {
           return new IndexDefinition(
               name: 'articles',
               searchable: ['title', 'body'],
               filterable: ['category_id'],
               sortable: ['published_at_ts'],
           );
       }

       public function model(): string
       {
           return \App\Models\Article::class;
       }

       public function shouldBeSearchable(Model $model): bool
       {
           return $model->is_published;
       }

       public function toDocument(Model $model): Document
       {
           return new Document($model->getKey(), [
               'title' => $model->title,
               'body' => strip_tags($model->body),
               'category_id' => (int) $model->category_id,
               'published_at_ts' => $model->published_at?->getTimestamp() ?? 0,
           ]);
       }

       public function query(): Builder
       {
           return \App\Models\Article::query()->where('is_published', true);
       }

       public function expectedCount(): int
       {
           return $this->query()->count();
       }

       public function fallback(SearchQuery $query): SearchResult
       {
           $ids = $this->query()
               ->where('title', 'like', '%'.$query->text.'%')
               ->forPage($query->page, $query->perPage)
               ->pluck('id');

           return new SearchResult($ids->map(fn ($id) => new Hit($id))->all(), $ids->count());
       }
   }
   ```

   A document is an id and flat fields: scalars, `null`, or lists of scalars. Copy related data in, so the engine can rank and filter without a join.

2. Register the index in your service provider's `boot` method:

   ```php
   use Filagora\Search\Support\SearchIndexRegistry;

   $this->app->make(SearchIndexRegistry::class)->register(new ArticleSearchIndex);
   ```

3. Fill the index with what already exists:

   ```bash
   php artisan filagora:search:sync-settings
   php artisan filagora:search:reindex
   ```

   From now on, saving, deleting or restoring an `Article` updates its document after the transaction commits. A failure is logged and never breaks the save.

4. Search:

   ```php
   use Filagora\Search\Search;
   use Filagora\Search\Support\SearchQuery;

   $result = app(Search::class)->search('articles', new SearchQuery('paypal'));

   $articles = \App\Models\Article::query()
       ->whereIn('id', $result->ids())
       ->get()
       ->sortBy(fn ($article) => array_search($article->getKey(), $result->ids()));
   ```

   Engines return ids, never models, so you load the rows. An index is only as fresh as its last sync, so drop any row that no longer belongs in the results.

5. Filter and sort when you need to, with engine-neutral filters:

   ```php
   use Filagora\Search\Filters\All;
   use Filagora\Search\Filters\Equals;

   new SearchQuery('paypal', new All(new Equals('category_id', 3)));
   ```

   Only fields listed in `filterable` and `sortable` can be filtered or sorted on.

## Check it worked

`php artisan filagora:search:check-health` compares the index with `expectedCount()` and reports problems. With the `database` engine there is nothing to do, and a search for a word in a title returns that article's id.

## Related

- [Switch to Meilisearch](/docs/packages/search/switch-to-meilisearch/)
- [Search package reference](/docs/packages/search/)
