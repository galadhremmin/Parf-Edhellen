<?php

namespace App\Http\Controllers;

use App\Adapters\BookAdapter;
use App\Adapters\LexicalEntrySummaryAdapter;
use App\Events\EntityViewed;
use App\Http\Controllers\Abstracts\BookBaseController;
use App\Http\Controllers\Traits\CanGetLanguage;
use App\Models\LexicalEntryGroup;
use App\Models\SearchKeyword;
use App\Models\Versioning\LexicalEntryVersion;
use App\Repositories\DiscussRepository;
use App\Repositories\LexicalEntryInflectionRepository;
use App\Repositories\LexicalEntryRepository;
use App\Repositories\SearchIndexRepository;
use App\Repositories\ValueObjects\ExternalEntitySearchValue;
use App\Repositories\ValueObjects\LexicalEntrySummary;
use App\Repositories\ValueObjects\SpecificEntitiesSearchValue;
use Illuminate\Http\Request;

class BookController extends BookBaseController
{
    use CanGetLanguage;

    private LexicalEntrySummaryAdapter $_summaryAdapter;

    public function __construct(DiscussRepository $discussRepository, LexicalEntryRepository $lexicalEntryRepository,
        LexicalEntryInflectionRepository $lexicalEntryInflectionRepository, SearchIndexRepository $searchIndexRepository,
        BookAdapter $bookAdapter, LexicalEntrySummaryAdapter $summaryAdapter)
    {
        parent::__construct($discussRepository, $lexicalEntryRepository, $lexicalEntryInflectionRepository,
            $searchIndexRepository, $bookAdapter);

        $this->_summaryAdapter = $summaryAdapter;
    }

    public function pageForWord(Request $request, string $word, ?string $language = null)
    {
        return $this->pageForEntity($request, '', SearchKeyword::SEARCH_GROUP_DICTIONARY, $word, $language);
    }

    public function pageForEntity(Request $request, string $groupName, string $groupId, string $word, ?string $language = null)
    {
        $languageId = 0;
        if ($language !== null) {
            $language = $this->getLanguageByShortName($language);
            if ($language !== null) {
                $languageId = $language->id;
            }
        }

        $v = $this->validateFindRequest($request, ['word' => $word, 'language_id' => $languageId]);
        $entities = $this->_searchIndexRepository->resolveIndexToEntities($groupId, $v);

        if (count($entities['entities']['sections']) === 0) {
            $payload = [
                'word'            => $word,
                'group_intl_name' => 'glossary',
                'group_id'        => $groupId,
                'single'          => false,
                'entities'        => ['sections' => [], 'word' => $word],
            ];
            return response()->view('book.page', ['payload' => $payload], 404);
        }

        event(new EntityViewed((int) $groupId, $v, $entities));

        return view('book.page', [
            'payload' => $entities,
        ]);
    }

    public function pageForGlossId(Request $request, int $id)
    {
        $v = new SpecificEntitiesSearchValue([$id]);
        $entities = $this->_searchIndexRepository->resolveIndexToEntities(SearchKeyword::SEARCH_GROUP_DICTIONARY, $v);
        if (count($entities['entities']['sections']) === 0) {
            abort(404);
        }

        return $this->entryPage($entities);
    }

    public function pageForExternalSource(Request $request, int $lexicalEntryGroupId, string $lexicalEntryGroupName, string $externalId)
    {
        $v = new ExternalEntitySearchValue([
            'external_id' => $externalId,
        ]);
        $entities = $this->_searchIndexRepository->resolveIndexToEntities(SearchKeyword::SEARCH_GROUP_DICTIONARY, $v);
        if (count($entities['entities']['sections']) === 0) {
            $lexicalEntryGroup = LexicalEntryGroup::findOrFail($lexicalEntryGroupId);

            // Don't navigate the client to another website destination if they want to be taken back.
            $url = config('app.url');
            $referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : $url;
            if (parse_url($referer, PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST)) {
                $referer = $url;
            }

            return response()->view('book.not-found-external', [
                'external_url' => str_replace('{ExternalID}', $externalId, $lexicalEntryGroup->external_link_format),
                'lexical_entry_group' => $lexicalEntryGroup,
                'referer' => $referer,
            ], 404);
        }

        return $this->entryPage($entities);
    }

    public function redirectToLatest(Request $request, int $id)
    {
        $lexicalEntries = $this->getLexicalEntryUnadapted($id);
        if ($lexicalEntries->count() < 1) {
            abort(404);
        }

        return redirect()->route('gloss.ref', ['id' => $lexicalEntries->first()->id]);
    }

    public function versions(Request $request, int $id)
    {
        $lexicalEntries = $this->_lexicalEntryRepository->getLexicalEntryVersions($id);
        if ($lexicalEntries->getVersions()->count() < 1) {
            abort(404);
        }

        $versions = $lexicalEntries->getVersions();
        $comments = $this->_discussRepository->getNumberOfPostsForEntities(
            LexicalEntryVersion::class, $versions->pluck('id')->all()
        );

        $model = $this->_bookAdapter->adaptLexicalEntryVersions($versions, $lexicalEntries->getLatestVersionId(), $comments);

        return view('book.version', $model + [
            'user' => $request->user(),
        ]);
    }

    /**
     * The entry in brief, for agents.
     */
    public function markdownForGlossId(int $id)
    {
        $summary = $this->summarize($id);

        return response($this->_summaryAdapter->toMarkdown($summary))
            ->header('Content-Type', 'text/markdown; charset=utf-8')
            ->header('Link', "<$summary->url>; rel=\"canonical\"");
    }

    private function summarize(int $id): LexicalEntrySummary
    {
        return $this->_summaryAdapter->adapt(
            $this->_lexicalEntryRepository->getLexicalEntriesForSummary([$id])->firstOrFail()
        );
    }

    /**
     * Renders the page for one specific entry. It wasn't searched for, so the payload has no word to
     * name the page by.
     */
    private function entryPage(array $entities)
    {
        $section = $entities['entities']['sections'][0];
        $entry = $section['entities'][0];
        $summary = $this->summarize($entry->id);

        $heading = __('glossary.entry.title', [
            'word' => $entry->word,
            'language' => $section['language']->name,
            'type' => $entry->type ?? __('glossary.entry.word'),
        ]);

        return view('book.page', [
            'payload' => $entities,
            'heading' => $heading,
            'description' => __('glossary.entry.description', [
                'heading' => $heading,
                'glosses' => $summary->glosses,
                'status' => $summary->status,
            ]),
            'canonical' => $summary->url,
            'markdownUrl' => $summary->url.'.md',
            'jsonLd' => $this->_summaryAdapter->toJsonLd($summary, $entry),
        ]);
    }
}
