<?php

namespace App\Http\Controllers\Api\v3;

use App\Adapters\LexicalEntrySummaryAdapter;
use App\Http\Controllers\Abstracts\Controller;
use App\Models\Language;
use App\Models\SearchKeyword;
use App\Repositories\LexicalEntryRepository;
use App\Repositories\SearchIndexRepository;
use App\Repositories\ValueObjects\SearchIndexSearchValue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The documented, public API (see /developers and public/openapi.json). It answers in JSON whatever the
 * client accepts, and only ever with entry summaries.
 */
class EntryApiController extends Controller
{
    const MAX_RESULTS = 10;

    private LexicalEntryRepository $_lexicalEntryRepository;

    private SearchIndexRepository $_searchIndexRepository;

    private LexicalEntrySummaryAdapter $_summaryAdapter;

    public function __construct(LexicalEntryRepository $lexicalEntryRepository, SearchIndexRepository $searchIndexRepository,
        LexicalEntrySummaryAdapter $summaryAdapter)
    {
        $this->_lexicalEntryRepository = $lexicalEntryRepository;
        $this->_searchIndexRepository = $searchIndexRepository;
        $this->_summaryAdapter = $summaryAdapter;
    }

    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'q' => 'required|string|max:64',
            'lang' => 'sometimes|string|max:16',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $language = null;
        if ($request->query('lang') !== null) {
            $language = $this->findLanguage($request->query('lang'));
            if ($language === null) {
                return response()->json(['message' => 'Unknown language.'], 422);
            }
        }

        $result = $this->_searchIndexRepository->resolveIndexToEntities(SearchKeyword::SEARCH_GROUP_DICTIONARY,
            new SearchIndexSearchValue([
                'word' => $request->query('q'),
                'language_id' => $language->id ?? 0,
                'include_old' => true,
                'inflections' => false,
            ]));

        $ids = collect($result['entities']['sections'])
            ->flatMap(fn (array $section) => $section['entities'])
            ->sortByDesc(fn (\stdClass $entry) => $entry->rating ?? 0)
            ->take(self::MAX_RESULTS)
            ->pluck('id');
        $entries = $this->_lexicalEntryRepository->getLexicalEntriesForSummary($ids->all())->keyBy('id');

        return response()->json([
            'entries' => $ids->filter(fn (int $id) => $entries->has($id))
                ->map(fn (int $id) => $this->_summaryAdapter->toJson($this->_summaryAdapter->adapt($entries[$id])))
                ->values(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $entry = $this->_lexicalEntryRepository->getLexicalEntriesForSummary([$id])->first();
        if ($entry === null) {
            return response()->json(['message' => 'There is no such entry.'], 404);
        }

        return response()->json($this->_summaryAdapter->toJson($this->_summaryAdapter->adapt($entry)));
    }

    /**
     * Finds a language by its ISO 639-3 code or by the short name that the site uses for it.
     */
    private function findLanguage(string $code): ?Language
    {
        $shortName = array_search($code, config('ed.language_codes'), true) ?: $code;

        return Language::where('is_invented', 1)->shortName($shortName)->first();
    }
}
