<?php

namespace App\Repositories\ValueObjects;

use Illuminate\Support\Collection;

/**
 * The basic facts about an entry, and all that the public API and the Markdown version offer. Associations
 * between entries are on the entry's own page, but stay out of what is easy to fetch in bulk.
 */
final readonly class LexicalEntrySummary
{
    /**
     * @param  Collection<string, string>  $phrases  - names of the phrases the entry occurs in, by URL
     */
    public function __construct(
        public int $id,
        public string $word,
        public string $language,
        public ?string $languageCode,
        public ?string $period,
        public ?string $type,
        public string $glosses,
        public string $status,
        public ?string $source,
        public ?string $updatedAt,
        public Collection $phrases,
        public ?string $externalUrl,
        public string $url,
    ) {}
}
