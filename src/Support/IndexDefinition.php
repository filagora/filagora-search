<?php

declare(strict_types=1);

namespace Filagora\Search\Support;

/**
 * What an index holds and how it may be queried. `searchable` is ordered: a match in an earlier
 * field ranks above one in a later field. `vectorDimensions` makes the index one that can be
 * searched by meaning: its documents carry vectors of that length, supplied by the caller (this
 * package never makes embeddings), and a query may carry one to compare them with.
 *
 * `sortBeforeRelevance` is for an index whose callers usually sort (newest first, say). Meilisearch
 * ranks by how well a document matches the words, typos, proximity and attribute before it looks at
 * a requested sort, so a closer match from years ago beats a newer one. With this on, only the number
 * of query words a document matches outranks the sort; the engines that sort strictly already agree.
 */
final readonly class IndexDefinition
{
    /**
     * @param  list<string>  $searchable
     * @param  list<string>  $filterable
     * @param  list<string>  $sortable
     * @param  array<string, list<string>>  $synonyms
     */
    public function __construct(
        public string $name,
        public array $searchable,
        public array $filterable = [],
        public array $sortable = [],
        public array $synonyms = [],
        public string $primaryKey = 'id',
        public ?int $vectorDimensions = null,
        public bool $sortBeforeRelevance = false,
    ) {}

    /**
     * Searched by vector only, and no vector length: switched off. It is left as it is (nothing is
     * sent to it, emptied or reconfigured, and nothing is expected of it), though a document whose
     * row is gone can still be removed.
     */
    public function isSwitchedOff(): bool
    {
        return $this->searchable === [] && $this->vectorDimensions === null;
    }
}
