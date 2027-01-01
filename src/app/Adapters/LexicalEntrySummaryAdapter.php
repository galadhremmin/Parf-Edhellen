<?php

namespace App\Adapters;

use App\Helpers\LinkHelper;
use App\Models\LexicalEntry;
use App\Models\Sentence;
use App\Repositories\ValueObjects\LexicalEntrySummary;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LexicalEntrySummaryAdapter
{
    /**
     * Labels for words that Tolkien didn't write down, whichever source they were imported from.
     */
    const UNATTESTED_LABELS = ['Reconstructed', 'Speculative'];

    private LinkHelper $_linkHelper;

    public function __construct(LinkHelper $linkHelper)
    {
        $this->_linkHelper = $linkHelper;
    }

    public function adapt(LexicalEntry $entry): LexicalEntrySummary
    {
        $group = $entry->lexical_entry_group;

        return new LexicalEntrySummary(
            id: $entry->id,
            word: $entry->word->word,
            language: $entry->language->name,
            languageCode: config('ed.language_codes')[$entry->language->short_name] ?? null,
            period: $entry->language->category,
            type: $entry->speech?->name,
            glosses: Str::squish($entry->glosses->pluck('translation')->unique()
                ->implode(config('ed.gloss_translations_separator'))),
            status: $this->status($entry),
            source: $this->source($entry),
            updatedAt: ($entry->updated_at ?? $entry->created_at)?->toDateString(),
            phrases: $this->phrases($entry),
            externalUrl: $entry->external_id !== null && $group?->external_link_format
                ? str_replace('{ExternalID}', $entry->external_id, $group->external_link_format)
                : null,
            url: $this->_linkHelper->canonical(route('gloss.ref', ['id' => $entry->id], false)),
        );
    }

    public function toMarkdown(LexicalEntrySummary $summary): string
    {
        $facts = collect([
            'Language' => $summary->language
                .($summary->languageCode ? " ($summary->languageCode)" : '')
                .($summary->period ? ", $summary->period" : ''),
            'Part of speech' => $summary->type,
            'Meaning' => $summary->glosses,
            'Status' => $summary->status,
            'Source' => $summary->source,
            'Updated' => $summary->updatedAt,
            'Phrases' => $summary->phrases->map(fn (string $name, string $url) => "[$name]($url)")->implode(', '),
            'Eldamo' => $summary->externalUrl,
            'Full entry' => $summary->url,
        ]);

        return "# $summary->word\n\n"
            .$facts->filter()->map(fn (string $value, string $name) => "- $name: $value")->implode("\n")."\n";
    }

    /**
     * Structured data for the entry's own page, with everything the page shows.
     *
     * @param  \stdClass  $entry  - the entry as adapted by BookAdapter
     */
    public function toJsonLd(LexicalEntrySummary $summary, \stdClass $entry): array
    {
        $kind = collect([$summary->language, $summary->type])->filter()->implode(' ');

        return collect([
            '@context' => 'https://schema.org',
            '@type' => 'DefinedTerm',
            '@id' => $summary->url,
            'url' => $summary->url,
            'name' => $summary->word,
            'termCode' => (string) $summary->id,
            'description' => "$summary->glosses ($kind; $summary->status)",
            'sameAs' => $summary->externalUrl,
            'inDefinedTermSet' => collect([
                '@type' => 'DefinedTermSet',
                'name' => collect([$summary->language, $summary->period])->filter()->implode(', '),
                'inLanguage' => $summary->languageCode,
            ])->filter()->all(),
            // a DefinedTerm has no date or citation of its own, but the page about it does
            'subjectOf' => collect([
                collect([
                    '@type' => 'WebPage',
                    'url' => $summary->url,
                    'dateModified' => $summary->updatedAt,
                    'citation' => $summary->source,
                    'text' => $this->toText($entry->comments),
                    'hasPart' => $this->sections($entry),
                    'mentions' => $this->relatedTerms($entry),
                ])->filter()->all(),
            ])->concat($summary->phrases->map(fn (string $name, string $url) => [
                '@type' => 'CreativeWork',
                'name' => $name,
                'url' => $url,
            ])->values())->all(),
        ])->filter()->all();
    }

    /**
     * The sections below the entry: cognates, elements, variations, inflections and so on.
     */
    private function sections(\stdClass $entry): array
    {
        return collect($entry->lexical_entry_details)
            ->map(fn ($detail) => ['name' => $detail->category, 'text' => $this->toText($detail->text)])
            ->push([
                'name' => 'Phonetic Developments',
                'text' => collect($entry->phonetic_developments)
                    ->map(fn ($chain) => collect($chain)->pluck('word')->implode(' > '))->unique()->implode('; '),
            ])
            ->push([
                'name' => 'Inflections',
                'text' => collect($entry->inflections)
                    ->map(fn ($group) => $group->first()->word.' ('
                        .$group->pluck('inflection.name')->prepend($group->first()->speech?->name)->filter()->implode(' ').')')
                    ->unique()->implode('; '),
            ])
            ->filter(fn (array $section) => ! empty($section['text']))
            ->map(fn (array $section) => ['@type' => 'WebPageElement'] + $section)
            ->values()
            ->all();
    }

    /**
     * The words that the entry derives from, and those derived from it.
     */
    private function relatedTerms(\stdClass $entry): array
    {
        $ancestors = collect($entry->derivations)->flatten(1)->map(fn (array $step) => [
            'name' => $step['parent_is_root'] ? '√'.mb_strtoupper($step['parent_form']) : ($step['parent_word'] ?: $step['parent_form']),
            'description' => collect(['Ancestor', $step['parent_gloss']])->filter()->implode(': '),
            'url' => $step['parent_url'],
        ]);
        $descendants = $this->flatten($entry->derivatives['children'])->map(fn (array $node) => [
            'name' => $node['word'] ?: $node['form'],
            'description' => collect(['Descendant', $node['gloss']])->filter()->implode(': '),
            'url' => $node['url'],
        ]);

        return $ancestors->concat($descendants)
            ->unique(fn (array $term) => $term['url'] ?? $term['name'])
            ->map(fn (array $term) => ['@type' => 'DefinedTerm'] + array_filter($term))
            ->values()
            ->all();
    }

    private function flatten(array $nodes): Collection
    {
        return collect($nodes)->flatMap(fn (array $node) => [$node, ...$this->flatten($node['children'])]);
    }

    private function toText(?string $html): ?string
    {
        // keep the items of a list apart
        $text = strip_tags(preg_replace('~</(li|p|td|tr|h\d)>|<br\s*/?>~i', '$0 ', $html ?? ''));

        return Str::squish(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)) ?: null;
    }

    private function source(LexicalEntry $entry): ?string
    {
        // "Eldamo - neologism/adaptations" is Eldamo; the status already says the rest
        $name = $entry->lexical_entry_group ? Str::before($entry->lexical_entry_group->name, ' - ') : null;

        return $entry->source && $name ? "$entry->source ($name)" : ($entry->source ?: $name);
    }

    public function toJson(LexicalEntrySummary $summary): array
    {
        return [
            'id' => $summary->id,
            'word' => $summary->word,
            'language' => [
                'name' => $summary->language,
                'code' => $summary->languageCode,
                'period' => $summary->period,
            ],
            'part_of_speech' => $summary->type,
            'meaning' => $summary->glosses,
            'status' => $summary->status,
            'source' => $summary->source,
            'updated_at' => $summary->updatedAt,
            'phrases' => $summary->phrases->map(fn (string $name, string $url) => ['name' => $name, 'url' => $url])->values(),
            'eldamo_url' => $summary->externalUrl,
            'url' => $summary->url,
        ];
    }

    private function status(LexicalEntry $entry): string
    {
        $group = $entry->lexical_entry_group;
        $isAttested = $group?->is_canon && ! in_array($entry->label, self::UNATTESTED_LABELS, true);

        return collect([
            $group?->label ?? ($isAttested ? 'attested' : ($group?->is_canon ? null : 'unverified')),
            $entry->label ? Str::lower($entry->label) : null,
            // every neologism is flagged as uncertain, so it only tells something about the others
            $entry->is_uncertain && $group?->label === null ? 'uncertain' : null,
            $entry->is_rejected ? 'rejected' : null,
        ])->filter()->implode(', ');
    }

    /**
     * @return Collection<string, string>
     */
    private function phrases(LexicalEntry $entry): Collection
    {
        return $entry->sentence_fragments
            ->pluck('sentence')
            ->filter()
            ->unique('id')
            ->sortBy('name')
            ->mapWithKeys(fn (Sentence $sentence) => [
                $this->_linkHelper->canonical(parse_url($this->_linkHelper->sentence(
                    $sentence->language_id, $sentence->language->name, $sentence->id, $sentence->name
                ), PHP_URL_PATH)) => $sentence->name,
            ]);
    }
}
