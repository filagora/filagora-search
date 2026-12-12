<?php

declare(strict_types=1);

use Filagora\Search\Engines\MeilisearchEngine;
use Filagora\Search\Enums\MatchingStrategy;
use Filagora\Search\Enums\SortDirection;
use Filagora\Search\Exceptions\MeilisearchTaskFailed;
use Filagora\Search\Filters\Any;
use Filagora\Search\Support\Document;
use Filagora\Search\Support\IndexDefinition;
use Filagora\Search\Support\SearchEngines;
use Filagora\Search\Support\SearchQuery;
use Filagora\Search\Support\Sort;
use Filagora\Search\Testing\EngineConformance;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/*
 * These run against a real Meilisearch (MEILISEARCH_HOST, MEILISEARCH_KEY): the DDEV service
 * locally, a container in CI. Locally they skip when none is reachable; in CI that is a failure.
 */

function meilisearchHost(): string
{
    return (string) (getenv('MEILISEARCH_HOST') ?: 'http://localhost:7700');
}

function meilisearchUp(): bool
{
    try {
        return Http::timeout(2)->get(meilisearchHost().'/health')->successful();
    } catch (Throwable) {
        return false;
    }
}

function meilisearch(string $prefix = '', int $maxTotalHits = 1000): MeilisearchEngine
{
    return new MeilisearchEngine(meilisearchHost(), getenv('MEILISEARCH_KEY') ?: null, $prefix, 5, $maxTotalHits);
}

beforeEach(function () {
    if (! meilisearchUp()) {
        if (getenv('CI')) {
            $this->fail('Meilisearch is not reachable in CI.');
        }

        $this->markTestSkipped('No Meilisearch reachable.');
    }
});

$engine = meilisearch();

foreach (EngineConformance::checks($engine, $engine->waitForTasks(...)) as $name => $check) {
    it("conforms: {$name}", $check);
}

foreach (EngineConformance::vectorChecks($engine, $engine->waitForTasks(...)) as $name => $check) {
    it("conforms: {$name}", $check);
}

it('creates the index with its settings and reports its stats', function () {
    $uid = 'things_'.uniqid();
    $engine = meilisearch('stats_');
    $index = new IndexDefinition($uid, ['title'], ['kind'], ['price'], ['paypal' => ['pay pal']]);

    $engine->syncSettings($index);
    $engine->index($index, [new Document(1, ['title' => 'a', 'kind' => 'x', 'price' => 1]), new Document('b-2', ['title' => 'b', 'kind' => 'y', 'price' => 2])]);
    $engine->waitForTasks();

    $stats = $engine->stats($index);
    $settings = Http::withToken((string) getenv('MEILISEARCH_KEY'))->get(meilisearchHost()."/indexes/stats_{$uid}/settings")->json();

    expect($stats?->documents)->toBe(2)->and($stats->recentFailures)->toBe(0)
        ->and($settings['searchableAttributes'])->toBe(['title'])
        ->and($settings['filterableAttributes'])->toBe(['kind'])
        ->and($settings['sortableAttributes'])->toBe(['price'])
        ->and($settings['synonyms'])->toBe(['paypal' => ['pay pal']])
        ->and($settings['rankingRules'])->toBe(['words', 'typo', 'proximity', 'attribute', 'sort', 'exactness'])
        ->and($engine->search($index, new SearchQuery('pay pal'))->ids())->toBe([])
        ->and($engine->search($index, new SearchQuery('b'))->ids())->toBe(['b-2']);

    $engine->flush($index);
    $engine->waitForTasks();
});

it('puts the prefix in front of the index name and keeps prefixes apart', function () {
    $index = new IndexDefinition('pref', ['title']);
    $one = meilisearch('one_');
    $two = meilisearch('two_');

    foreach ([$one, $two] as $engine) {
        $engine->syncSettings($index);
        $engine->flush($index);
    }
    $one->index($index, [new Document(1, ['title' => 'only in one'])]);
    $one->waitForTasks();
    $two->waitForTasks();

    expect($one->search($index, new SearchQuery('only'))->ids())->toBe([1])
        ->and($two->search($index, new SearchQuery('only'))->ids())->toBe([])
        ->and($one->stats($index)?->documents)->toBe(1);
});

it('has no stats for an index that does not exist', function () {
    expect(meilisearch()->stats(new IndexDefinition('never_created_'.uniqid(), ['title'])))->toBeNull();
});

it('marks a total that reaches the counting limit as capped', function () {
    $engine = meilisearch('cap_', maxTotalHits: 3);
    $index = new IndexDefinition('capped', ['title']);
    $engine->syncSettings($index);
    $engine->flush($index);
    $engine->index($index, array_map(fn (int $id) => new Document($id, ['title' => 'same']), range(1, 6)));
    $engine->waitForTasks();

    $capped = $engine->search($index, new SearchQuery('same', perPage: 2));

    expect($capped->totalIsCapped)->toBeTrue()->and($capped->total)->toBe(3);
});

it('does not mark a total below the limit as capped', function () {
    $engine = meilisearch('cap2_');
    $index = new IndexDefinition('under', ['title']);
    $engine->syncSettings($index);
    $engine->flush($index);
    $engine->index($index, [new Document(1, ['title' => 'same'])]);
    $engine->waitForTasks();

    expect($engine->search($index, new SearchQuery('same'))->totalIsCapped)->toBeFalse();
});

it('answers a filter that can match nothing without asking the server', function () {
    Http::fake();
    $index = new IndexDefinition('t', ['title'], ['kind']);

    expect(meilisearch()->search($index, new SearchQuery('x', filter: new Any))->total)->toBe(0);
    Http::assertNothingSent();
});

it('refuses to sort by a field the index does not declare sortable', function () {
    $index = EngineConformance::definition();

    expect(fn () => meilisearch()->search($index, new SearchQuery(sort: [new Sort('title', SortDirection::ASC)])))->toThrow(InvalidArgumentException::class, 'title');
});

it('throws when Meilisearch rejects a request', function () {
    $engine = new MeilisearchEngine(meilisearchHost(), 'wrong-key');

    expect(fn () => $engine->search(EngineConformance::definition(), new SearchQuery))->toThrow(RequestException::class);
});

it('reports a task that Meilisearch accepted and then failed', function () {
    $engine = meilisearch();
    $index = new IndexDefinition('badsettings', ['title'], ['kind']);
    $engine->syncSettings($index);
    $engine->index($index, [new Document(1, ['title' => 'x', 'kind' => 'a'])]);

    Http::fake(['*/tasks/*' => Http::response(['status' => 'failed', 'error' => ['message' => 'it broke']])]);

    expect(fn () => $engine->waitForTasks())->toThrow(MeilisearchTaskFailed::class, 'it broke');
});

it('gives up waiting for a task that never finishes', function () {
    Http::fake(['*/tasks/*' => Http::response(['status' => 'processing'])]);

    expect(fn () => meilisearch()->waitForTask(7, timeoutSeconds: 0))->toThrow(MeilisearchTaskFailed::class, 'did not finish');
});

it('is available by name from the configuration', function () {
    config(['filagora-search.meilisearch.host' => 'http://example.invalid:7700', 'filagora-search.meilisearch.prefix' => 'p_']);

    expect(app(SearchEngines::class)->engine('meilisearch'))->toBeInstanceOf(MeilisearchEngine::class);
});

it('creates a new index with the definition\'s primary key', function () {
    $index = new IndexDefinition('keyed_'.uniqid(), ['title'], primaryKey: 'sku');

    meilisearch('pk_')->syncSettings($index);

    $created = Http::withToken((string) getenv('MEILISEARCH_KEY'))->get(meilisearchHost().'/indexes/pk_'.$index->name)->json();
    expect($created['primaryKey'])->toBe('sku');
});

it('reports a task that was cancelled as failed', function () {
    Http::fake(['*/tasks/*' => Http::response(['status' => 'canceled'])]);

    expect(fn () => meilisearch()->waitForTask(3))->toThrow(MeilisearchTaskFailed::class, 'canceled');
});

it('sends nothing for an empty batch of documents or ids', function () {
    Http::fake();
    $engine = meilisearch();
    $index = EngineConformance::definition();

    $engine->index($index, []);
    $engine->remove($index, []);

    Http::assertNothingSent();
});

it('sends a document\'s vectors under the default embedder', function () {
    Http::fake(['*' => Http::response(['taskUid' => 5], 202)]);
    $index = EngineConformance::definition();

    meilisearch()->index($index, [new Document(1, ['title' => 'x'], [0.1, 0.2]), new Document(2, ['title' => 'y'])]);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/documents') && $request->data() === [
        ['title' => 'x', 'id' => 1, '_vectors' => ['default' => [0.1, 0.2]]],
        ['title' => 'y', 'id' => 2],
    ]);
});

it('marks which documents of a vector index have a vector, and opts the others out of the embedder', function () {
    Http::fake(['*' => Http::response(['taskUid' => 5], 202)]);
    $index = EngineConformance::vectorDefinition();

    meilisearch()->index($index, [new Document(1, ['title' => 'x'], [0.1, 0.2, 0.3]), new Document(2, ['title' => 'y'])]);
    meilisearch()->update($index, [new Document(3, ['title' => 'z'])]);

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/documents') && $request->data() === [
        ['title' => 'x', 'id' => 1, '_vectors' => ['default' => [0.1, 0.2, 0.3]], '_has_vector' => true],
        ['title' => 'y', 'id' => 2, '_vectors' => ['default' => null], '_has_vector' => false],
    ]);
    Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->data() === [['title' => 'z', 'id' => 3]]);
});

it('declares the embedder only on an index with vectors', function () {
    Http::fake(['*/indexes/*/settings' => Http::response(['taskUid' => 5], 202), '*/tasks/*' => Http::response(['status' => 'succeeded']), '*' => Http::response([], 200)]);

    meilisearch()->syncSettings(EngineConformance::vectorDefinition());
    meilisearch()->syncSettings(EngineConformance::definition());

    $settings = Http::recorded(fn ($request) => $request->method() === 'PATCH')->map(fn ($pair) => $pair[0]->data())->values();

    expect($settings[0]['embedders'])->toBe(['default' => ['source' => 'userProvided', 'dimensions' => 3]])
        ->and($settings[0]['filterableAttributes'])->toContain('_has_vector')
        ->and($settings[1])->not->toHaveKey('embedders');
});

it('waits for each change only once', function () {
    $engine = meilisearch();
    $index = new IndexDefinition('wait_'.uniqid(), ['title']);
    $engine->syncSettings($index);
    $engine->index($index, [new Document(1, ['title' => 'x'])]);
    $engine->waitForTasks();

    Http::fake(['*/tasks/*' => Http::response(['status' => 'failed', 'error' => ['message' => 'late']])]);

    $engine->waitForTasks();
    expect(true)->toBeTrue();
});

it('counts indexing tasks that failed recently', function () {
    $engine = meilisearch('fail_');
    $index = new IndexDefinition('failing_'.uniqid(), ['title']);
    $engine->syncSettings($index);
    $engine->index($index, [new Document('not a valid id!', ['title' => 'x'])]);

    expect(fn () => $engine->waitForTasks())->toThrow(MeilisearchTaskFailed::class)
        ->and($engine->stats($index)?->recentFailures)->toBe(1);
});

it('finds documents matching only the first words of a query when asked to drop trailing words', function () {
    $engine = meilisearch('last_');
    $index = new IndexDefinition('strategy', ['title']);
    $engine->syncSettings($index);
    $engine->flush($index);
    $engine->index($index, [new Document(1, ['title' => 'zen cart guide']), new Document(2, ['title' => 'other'])]);
    $engine->waitForTasks();

    expect($engine->search($index, new SearchQuery('zen cart 1.5.8'))->ids())->toBe([])
        ->and($engine->search($index, new SearchQuery('zen cart 1.5.8', matching: MatchingStrategy::Last))->ids())->toBe([1]);
});

function newestFirstOrder(MeilisearchEngine $engine, IndexDefinition $index): array
{
    $engine->syncSettings($index);
    $engine->flush($index);
    $engine->index($index, [
        new Document(1, ['title' => 'ot_gv', 'ts' => 1109674800]),
        new Document(2, ['title' => 'Problem with the ot_gv module after an upgrade to version 1.5.8', 'ts' => 1733000000]),
        new Document(3, ['title' => 'ot_gv ot_gv total is wrong', 'ts' => 1420000000]),
    ]);
    $engine->waitForTasks();

    return $engine->search($index, new SearchQuery('ot_gv', sort: [new Sort('ts', SortDirection::DESC)]))->ids();
}

it('lets the relevance rules come before a sort unless the index asks otherwise', function () {
    $index = new IndexDefinition('relevance_first', ['title'], sortable: ['ts']);

    // The closer matches rank first and the date only breaks ties between equal ones.
    expect(newestFirstOrder(meilisearch('rf_'), $index))->not->toBe([2, 3, 1]);
});

it('puts the sort straight after the word match when the index asks for it', function () {
    $index = new IndexDefinition('sort_first', ['title'], sortable: ['ts'], sortBeforeRelevance: true);

    expect(newestFirstOrder(meilisearch('sf_'), $index))->toBe([2, 3, 1]);
});
