<?php

namespace App\Repositories;

use App\Events\LexicalEntryCreated;
use App\Events\LexicalEntryDestroyed;
use App\Events\LexicalEntryEdited;
use App\Events\SenseEdited;
use App\Helpers\StringHelper;
use App\Interfaces\ISystemLanguageFactory;
use App\Models\Gloss;
use App\Models\Keyword;
use App\Models\Language;
use App\Models\LexicalEntry;
use App\Models\LexicalEntryDetail;
use App\Models\Sense;
use App\Models\Versioning\GlossVersion;
use App\Models\Versioning\LexicalEntryDetailVersion;
use App\Models\Versioning\LexicalEntryVersion;
use App\Models\Word;
use App\Repositories\Enumerations\LexicalEntryChange;
use App\Repositories\ValueObjects\LexicalEntrySamplingValue;
use App\Repositories\ValueObjects\LexicalEntryVersionsValue;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LexicalEntryRepository
{
    protected KeywordRepository $_keywordRepository;

    protected WordRepository $_wordRepository;

    protected AuthManager $_authManager;

    protected ?Language $_systemLanguage;

    protected LexicalEntryDerivationRepository $_lexicalEntryDerivationRepository;

    public function __construct(KeywordRepository $keywordRepository, WordRepository $wordRepository, AuthManager $authManager,
        ISystemLanguageFactory $systemLanguageFactory, LexicalEntryDerivationRepository $lexicalEntryDerivationRepository)
    {
        $this->_keywordRepository = $keywordRepository;
        $this->_wordRepository = $wordRepository;
        $this->_authManager = $authManager;
        $this->_systemLanguage = $systemLanguageFactory->language();
        $this->_lexicalEntryDerivationRepository = $lexicalEntryDerivationRepository;
    }

    /**
     * Returns a single random, non-deleted, non-rejected lexical entry that has at least one gloss.
     * When $inventedLanguagesOnly is true (the default), the entry is restricted to invented languages.
     */
    public function getRandomLexicalEntry(bool $inventedLanguagesOnly = true, bool $certainOnly = false): ?LexicalEntry
    {
        return LexicalEntry::query()
            ->where('is_deleted', 0)
            ->where('is_rejected', 0)
            ->when($inventedLanguagesOnly, fn ($q) => $q->whereHas('language', fn ($q) => $q->where('is_invented', 1)))
            ->when($certainOnly, fn ($q) => $q->notUncertain())
            ->whereHas('glosses')
            ->with(['word', 'language', 'speech', 'glosses'])
            ->inRandomOrder()
            ->first();
    }

    /**
     * The word of the day: one entry, shared by every caller until midnight.
     */
    public function getLexicalEntryOfTheDay(): ?LexicalEntry
    {
        $id = Cache::remember('ed.word-of-the-day.'.now()->toDateString(), now()->endOfDay(),
            fn () => $this->getRandomLexicalEntry(certainOnly: true)?->id);

        return $id === null ? null : LexicalEntry::with(['word', 'language', 'speech', 'glosses'])->find($id);
    }

    /**
     * Draws a random sample of lexical entries together with their glosses.
     *
     * Returns one row per (entry, gloss) pair — an entry with three glosses yields three rows — so
     * that callers can pick a specific gloss without a second query. Rows are plain objects rather
     * than models: samples are drawn in the hundreds and Eloquent hydration is pure overhead when
     * the caller only reads a handful of columns.
     *
     * Deleted and rejected entries are always excluded. Everything else is up to the criteria.
     *
     * @return Collection<int,\stdClass>
     */
    public function getRandomEntriesWithGlosses(LexicalEntrySamplingValue $criteria): Collection
    {
        $query = DB::table('lexical_entries as e')
            ->join('words as w', 'w.id', 'e.word_id')
            ->join('glosses as g', 'g.lexical_entry_id', 'e.id')
            ->where('e.is_deleted', 0)
            ->where('e.is_rejected', 0)
            ->select([
                'e.id as lexical_entry_id',
                'g.id as gloss_id',
                'w.word',
                'w.normalized_word',
                'g.translation',
                'e.language_id',
                'e.speech_id',
                'e.sense_id',
                'e.tengwar',
            ]);

        $languageIds = $criteria->getLanguageIds();
        if (! empty($languageIds)) {
            $query->whereIn('e.language_id', $languageIds);
        }

        $lexicalEntryGroupIds = $criteria->getLexicalEntryGroupIds();
        if (! empty($lexicalEntryGroupIds)) {
            $query->whereIn('e.lexical_entry_group_id', $lexicalEntryGroupIds);
        }

        $speechIds = $criteria->getSpeechIds();
        if (! empty($speechIds)) {
            $query->whereIn('e.speech_id', $speechIds);
        }

        $excludeSpeechIds = $criteria->getExcludeSpeechIds();
        if (! empty($excludeSpeechIds)) {
            // NULL speech_id survives the exclusion: an entry with no recorded part of speech is
            // not a verb, and NOT IN would silently discard every one of them.
            $query->where(function ($q) use ($excludeSpeechIds) {
                $q->whereNotIn('e.speech_id', $excludeSpeechIds)
                    ->orWhereNull('e.speech_id');
            });
        }

        $excludeLexicalEntryIds = $criteria->getExcludeLexicalEntryIds();
        if (! empty($excludeLexicalEntryIds)) {
            $query->whereNotIn('e.id', $excludeLexicalEntryIds);
        }

        $excludeTranslations = $criteria->getExcludeTranslations();
        if (! empty($excludeTranslations)) {
            $query->whereNotIn('g.translation', $excludeTranslations);
        }

        // inRandomOrder(), not the offset trick used elsewhere in the code base: that trick computes
        // its window over the whole table while ignoring the WHERE clause, so it lands in regions
        // with no matching rows precisely when narrow filters are applied.
        return collect($query->inRandomOrder()
            ->limit($criteria->getLimit())
            ->get());
    }

    /**
     * Finds *all* lexical entries with the specified senses. The search index finds entries; widening by sense
     * brings in every entry that shares their meaning.
     *
     * @param  int[]  $senseIds
     * @param  int  $languageId  optional language parameter
     * @param  bool  $includeOld  optional is_old filter (false filters them out)
     * @param  array  $filters  optional filters, refer to `createGlossQuery` for more information.
     * @param  int[]  $lexicalEntryIds  entries to include whatever their sense, for matches that justify no widening
     * @return array
     */
    public function getLexicalEntriesBySenses(array $senseIds, $languageId = 0, $includeOld = true, $filters = [],
        array $lexicalEntryIds = [])
    {
        $maximumNumberOfResources = config('ed.gloss_repository_maximum_results');
        $query = self::createLexicalEntryQuery($languageId, $includeOld, function ($q) use ($senseIds, $lexicalEntryIds, $filters) {
            $q = $lexicalEntryIds === []
                ? $q->whereIn('g.sense_id', $senseIds)
                : $q->where(fn ($entries) => $entries->whereIn('g.sense_id', $senseIds)->orWhereIn('g.id', $lexicalEntryIds));

            if (is_array($filters)) {
                foreach ($filters as $column => $values) {
                    $q = $q->whereIn($column, $values);
                }
            }

            return $q;
        });

        return $this->getLexicalEntriesWithDetails($query, $maximumNumberOfResources);
    }

    /**
     * Gets a list of lexical entries with the specified IDs.
     *
     * @param  array  $ids  array of integers
     * @return array
     */
    public function getLexicalEntries(array $ids)
    {
        $maximumNumberOfResources = config('ed.gloss_repository_maximum_results');

        $query = self::createLexicalEntryQuery(0, true /* = include old */, function ($q) use ($ids) {
            return $q->whereIn('g.id', $ids);
        });

        return $this->getLexicalEntriesWithDetails($query, $maximumNumberOfResources);
    }

    /**
     * Gets a list of lexical entries within the specified lexical entry group that matches the specified external ID.
     *
     * @param  string  $externalId  external source ID
     * @return array
     */
    public function getLexicalEntriesByExternalId(string $externalId, int $lexicalEntryGroupId)
    {
        $maximumNumberOfResources = config('ed.gloss_repository_maximum_results');

        $query = self::createLexicalEntryQuery(0, true /* = include old */, function ($q) use ($externalId, $lexicalEntryGroupId) {
            $q = $q->where('g.external_id', $externalId);
            if ($lexicalEntryGroupId !== 0) {
                $q = $q->where('g.lexical_entry_group_id', $lexicalEntryGroupId);
            }

            return $q;
        });

        return $this->getLexicalEntriesWithDetails($query, $maximumNumberOfResources);
    }

    /**
     * Gets the lexical entry entity with the specified ID.
     *
     * @return Collection
     */
    public function getLexicalEntry(int $id)
    {
        $lexicalEntry = LexicalEntry::where('id', $id)
            ->with('account', 'sense', 'speech', 'sense.word', 'lexical_entry_group', 'word', 'glosses', 'lexical_entry_details')
            ->first();

        if ($lexicalEntry === null) {
            return new Collection; // Empty collection, i.e. no lexical entry was found.
        }

        // Precomputed at import time — see RebuildLexicalEntryDerivationData. No live fallback: a
        // missing row just means the entry has no derivations/derivatives/phonetic-developments
        // until the next rebuild.
        $lexicalEntry->precomputed_derivation_data = $this->_lexicalEntryDerivationRepository->getPrecomputedDerivationData($id);

        return new Collection([$lexicalEntry]);
    }

    /**
     * Gets the active entries with what LexicalEntrySummaryAdapter needs. Only approved phrases are loaded.
     *
     * @return Collection<int, LexicalEntry>
     */
    public function getLexicalEntriesForSummary(array $ids): Collection
    {
        return LexicalEntry::active()
            ->with([
                'word', 'language', 'speech', 'glosses', 'lexical_entry_group',
                'sentence_fragments.sentence' => fn ($query) => $query->approved(),
                'sentence_fragments.sentence.language',
            ])
            ->whereIn('id', $ids)
            ->get();
    }

    /**
     * Gets the latest version of the lexical entry specified by the ID.
     *
     * @return LexicalEntryVersion
     */
    public function getLatestLexicalEntryVersion(int $lexicalEntryId)
    {
        $version = LexicalEntryVersion::where('lexical_entry_id', $lexicalEntryId)
            ->with('glosses', 'lexical_entry_details', 'word')
            ->orderBy('created_at', 'desc') // order by latest
            ->orderBy('id', 'desc')
            ->first();

        return $version;
    }

    /**
     * Gets all versions of the lexical entry specified by the ID.
     *
     * @return Collection
     */
    public function getLexicalEntryVersions(int $lexicalEntryId)
    {
        $versions = LexicalEntryVersion::where('lexical_entry_id', $lexicalEntryId)
            ->with('glosses', 'lexical_entry_details', 'word')
            ->orderBy('created_at', 'desc') // order by latest
            ->orderBy('id', 'desc')
            ->get();

        return new LexicalEntryVersionsValue([
            'versions' => $versions,
            'latest_version_id' => $versions->count() > 0 ? $versions->first()->id : null,
        ]);
    }

    /**
     * Gets whether the specified version is the most recent version of its lexical entry.
     */
    public function isLatestLexicalEntryVersion(LexicalEntryVersion $version): bool
    {
        $latestVersionId = LexicalEntryVersion::where('lexical_entry_id', $version->lexical_entry_id)
            ->orderBy('created_at', 'desc') // order by latest
            ->orderBy('id', 'desc')
            ->value('id');

        return $latestVersionId !== null && intval($latestVersionId) === intval($version->id);
    }

    public function getSpecificLexicalEntryVersion(int $versionId)
    {
        $version = LexicalEntryVersion::with('glosses', 'lexical_entry_details', 'word')
            ->find($versionId);

        return $version;
    }

    public function getLexicalEntryFromVersion(int $versionId)
    {
        $version = $this->getSpecificLexicalEntryVersion($versionId);
        if ($version === null) {
            return null;
        }

        $lexicalEntry = new LexicalEntry($version->getAttributes());

        if (! $lexicalEntry->sense_id) {
            $sense = LexicalEntry::where('id', $version->lexical_entry_id)
                ->select('sense_id')
                ->first();
            if ($sense === null) {
                return null;
            }

            $lexicalEntry->sense_id = $sense->sense_id;
        }

        $lexicalEntry->setAttribute('id', $version->lexical_entry_id);
        $lexicalEntry->exists = true;

        $lexicalEntry->load('account', 'lexical_entry_group', 'language', 'sense', 'sense.word', 'speech', 'word');
        $lexicalEntry->setAttribute('glosses', $version->glosses->map(function ($t) {
            return new Gloss($t->getAttributes());
        }));
        $lexicalEntry->setAttribute('lexical_entry_details', $version->lexical_entry_details->map(function ($d) {
            return new LexicalEntryDetail($d->getAttributes());
        }));

        return $lexicalEntry;
    }

    /**
     * Gets the latest lexical entry associated with the legacy gloss ID.
     *
     * @param  int  $glossId  legacy gloss ID (pre-migration)
     * @return LexicalEntryVersion
     */
    public function getLexicalEntryVersionByPreMigrationId(int $glossId)
    {
        Log::warning('[DEPRECATED] Calling getLexicalEntryVersionByPreMigrationId for '.$glossId);
        $version = LexicalEntryVersion::where('__migration_gloss_id', $glossId)->first();

        return $version;
    }

    public function suggest(array $words, int $languageId, $inexact = false)
    {
        // Transform all words to lower case and remove doublettes.
        $words = array_unique(array_map(function ($s) {
            return mb_strtolower($s, 'utf-8');
        }, $words));

        // Create an array containing words in their ASCII form. These
        // will be used to query the database with.
        $normalizedWords = array_unique(array_map(function ($s) use ($inexact) {
            $w = StringHelper::normalize($s);
            if ($inexact) {
                $w .= '%';
            }

            return $w;
        }, $words));

        // Initialize the grouped suggestions hash array with an empty array
        // per word. An empty array will tell the caller that no suggestions
        // were found.
        $groupedSuggestions = [];
        foreach ($words as $word) {
            $groupedSuggestions[$word] = [];
        }

        $numberOfNormalizedWords = count($normalizedWords);
        if ($numberOfNormalizedWords < 1) {
            return $groupedSuggestions;
        }

        $fields = [
            'w.normalized_word',
            'w.word',
            'g.comments',
            's.name as type',
            't.translation as gloss',
            'g.source',
            'a.nickname as account_name',
            'tg.name as lexical_entry_group_name',
            'g.id',
        ];
        $query = self::createLexicalEntryQueryWithoutDetails($fields);

        if ($languageId !== 0) {
            $query = $query->where('g.language_id', $languageId);
        }

        if ($inexact) {
            $query->where(function ($query) use ($normalizedWords) {
                foreach ($normalizedWords as $normalizedWord) {
                    $query->orWhere('w.normalized_word', 'like', $normalizedWord);
                }
            });
        } else {
            $query = $query->whereIn('w.normalized_word', $normalizedWords);
        }

        $suggestions = $query
            ->where([
                ['g.is_deleted', 0],
            ])
            ->orderBy(DB::raw('CHAR_LENGTH(w.normalized_word)'))
            ->limit($numberOfNormalizedWords * 15)
            ->get();

        if ($suggestions->count() > 0) {
            foreach ($words as $word) {
                $lengthOfWord = strlen($word);

                // Try to find direct matches first, i.e. á => á.
                $matchingSuggestions = $suggestions->filter(function ($s) use ($word, $lengthOfWord) {
                    return strlen($s->word) >= $lengthOfWord && substr($word, 0, $lengthOfWord) === $word;
                });

                if ($matchingSuggestions->count() < 1) {
                    // If no direct matches were found, normalize the word and try again, i.e. a => a
                    $normalizedWord = StringHelper::normalize($word);
                    $lengthOfWord = strlen($normalizedWord);

                    $matchingSuggestions = $suggestions->filter(function ($s) use ($normalizedWord, $lengthOfWord) {
                        return strlen($s->normalized_word) >= $lengthOfWord &&
                            substr($s->normalized_word, 0, $lengthOfWord) === $normalizedWord;
                    });
                }

                $groupedSuggestions[$word] = $matchingSuggestions->values();
            }
        }

        return $groupedSuggestions;
    }

    public function saveLexicalEntry(string $wordString, string $senseString, LexicalEntry $lexicalEntry, array $glosses, array $keywords, array $details = [], int &$changed = 0)
    {
        if (! $lexicalEntry instanceof LexicalEntry) {
            throw new \Exception('LexicalEntry must be an instance of the LexicalEntry class.');
        }

        foreach ($glosses as $gloss) {
            if (! ($gloss instanceof Gloss)) {
                throw new \Exception('The array of glosses must consist of instances of the Gloss model.');
            }
        }

        foreach ($details as $detail) {
            if (! ($detail instanceof LexicalEntryDetail)) {
                throw new \Exception('The array of details must consist of instances of the LexicalEntryDetail model.');
            }
        }

        foreach ($keywords as $keyword) {
            if (! is_string($keyword)) {
                throw new \Exception(sprintf('The array of keywords must only contain strings. Found "%s".', json_encode($keyword)));
            }
        }

        if (! $lexicalEntry->account_id) {
            throw new \Exception('Invalid account ID.');
        }

        // All words should be lower case.
        $wordString = StringHelper::toLower($wordString);
        $senseString = StringHelper::toLower($senseString);

        // Retrieve existing or create a new word entity for the sense and the word.
        $word = $this->_wordRepository->save($wordString, $lexicalEntry->account_id);
        $senseWord = $this->_wordRepository->save($senseString, $lexicalEntry->account_id);

        // Load sense or create it if it doesn't exist. A sense is 1:1 mapped with
        // words, and therefore doesn't have its own incrementing identifier.
        $sense = $this->createSense($senseWord);

        // Generate a collection of keywords
        $glossStrings = array_map(function ($g) {
            return $g->translation;
        }, $glosses);
        $newKeywords = array_unique(array_merge($keywords, [$wordString, $senseString], $glossStrings));
        sort($newKeywords);

        // These variables will be set to true if any changes are detected on the specified entity.
        $changed = LexicalEntryChange::NO_CHANGE->value;
        $isNew = false;

        // Load the original lexical entry and update the lexical entry's origin and parent columns.
        if (! $lexicalEntry->id && $lexicalEntry->external_id) {
            $existingLexicalEntry = LexicalEntry::where('external_id', $lexicalEntry->external_id)->first();

            if ($existingLexicalEntry) {
                // Cannot assign to $lexicalEntry->id directly due to property protection.
                // Instead, set the key via fill or merge, or handle accordingly.
                $lexicalEntry->setAttribute('id', $existingLexicalEntry->id);
                unset($existingLexicalEntry);
            }
        }

        if ($lexicalEntry->id) {
            $originalLexicalEntry = LexicalEntry::with('sense', 'glosses', 'word', 'keywords', 'lexical_entry_details')
                ->findOrFail($lexicalEntry->id);

            // Detect changes to the following aspects of the lexical entry:
            // - info: any metadata about the lexical entry
            // - glosses: English gloss collection
            // - details: optional details collection
            // - keywords: generated search keywords
            //
            // The repository will only update the aspects that has been
            // modified.
            if ($originalLexicalEntry->sense_id !== $sense->id ||
                $originalLexicalEntry->word_id !== $word->id) {
                $changed |= LexicalEntryChange::WORD_OR_SENSE->value;
            }

            if (! $originalLexicalEntry->equals($lexicalEntry)) {
                $changed |= LexicalEntryChange::METADATA->value;
            }

            // If no other parameters have changed, iterate through the list of glosses
            // and determine whether there are mismatching glosses.
            //
            // Begin by checking the length of the two collections. Laravel collections are not
            // used by the repository, but is utilised by the Eloquent ORM, thus the different
            // syntax.
            if ($originalLexicalEntry->glosses->count() !== count($glosses)) {
                $changed |= LexicalEntryChange::GLOSSES->value;
            }

            if (! ($changed & LexicalEntryChange::GLOSSES->value)) {
                // If the length matches, iterate through each element and check whether they
                // exist in both collections.
                $existingGlosses = $originalLexicalEntry->glosses->map(function ($g) {
                    return $g->translation;
                });
                $newGlosses = collect($glosses)->map(function ($g) {
                    return $g->translation;
                });

                $existingGlosses->sort();
                $newGlosses->sort();

                if ($newGlosses != $existingGlosses) {
                    $changed |= LexicalEntryChange::GLOSSES->value;
                }
            }

            // Lexical entry details changed?
            if ($originalLexicalEntry->lexical_entry_details->count() !== count($details)) {
                $changed |= LexicalEntryChange::DETAILS->value;
            }

            if (! ($changed & LexicalEntryChange::DETAILS->value)) {
                foreach ($details as $d) {
                    if (! $originalLexicalEntry->lexical_entry_details->contains(function ($od) use ($d) {
                        return $od->category === $d->category &&
                                $od->order === $d->order &&
                                $od->text === $d->text;
                    })) {
                        $changed |= LexicalEntryChange::DETAILS->value;
                        break;
                    }
                }
            }

            $oldKeywords = array_unique(
                $originalLexicalEntry->keywords->map(function ($f) {
                    return $f->keyword;
                })->toArray()
            );
            sort($oldKeywords);

            if ($newKeywords != $oldKeywords) {
                $changed |= LexicalEntryChange::KEYWORDS->value;
            }
        } else {
            $changed |= LexicalEntryChange::NEW->value;
        }

        if ($changed !== LexicalEntryChange::NO_CHANGE->value) {
            try {
                DB::beginTransaction();

                $isNew = $changed & LexicalEntryChange::NEW->value;

                if ($isNew || $changed & LexicalEntryChange::METADATA->value) {
                    $lexicalEntry->word_id = $word->id;
                    $lexicalEntry->sense_id = $sense->id;
                    $lexicalEntry->is_deleted = 0;
                    $lexicalEntry->has_details = count($details) > 0;
                    $lexicalEntry->save();
                    $lexicalEntry->refresh();
                } elseif ($changed & LexicalEntryChange::WORD_OR_SENSE->value) {
                    $lexicalEntry->word_id = $word->id;
                    $lexicalEntry->sense_id = $sense->id;
                    $lexicalEntry->save();
                    $lexicalEntry->refresh();
                }

                if ($isNew || $changed & LexicalEntryChange::DETAILS->value) {
                    if (! $isNew) {
                        $lexicalEntry->lexical_entry_details()->delete();
                    }
                    $lexicalEntry->lexical_entry_details()->saveMany($details);
                }

                if ($isNew || $changed & LexicalEntryChange::GLOSSES->value) {
                    if (! $isNew) {
                        $lexicalEntry->glosses()->delete();
                    }
                    $lexicalEntry->glosses()->saveMany($glosses);
                }

                // Keywords carry the sense ID, so they're rebuilt when the sense moves even if their strings didn't change.
                if ($isNew || $changed & (LexicalEntryChange::KEYWORDS->value | LexicalEntryChange::WORD_OR_SENSE->value)) {
                    if (! $isNew) {
                        $lexicalEntry->keywords()->delete();
                    }

                    foreach ($newKeywords as $keyword) {
                        $keywordWord = $this->_wordRepository->save($keyword, $lexicalEntry->account_id);
                        $keywordLanguage = (
                            in_array($keyword, $glossStrings) || //
                            $senseString === $keyword
                        ) && $keyword !== $wordString //
                            ? $this->_systemLanguage : $lexicalEntry->language;
                        $this->_keywordRepository->createKeyword($keywordWord, $sense, $lexicalEntry, $keywordLanguage);
                    }
                }

                if ($changed !== LexicalEntryChange::NO_CHANGE->value) {
                    $this->saveVersion($lexicalEntry, $changed);
                }

                DB::commit();
            } catch (\Exception $ex) {
                DB::rollBack();
                throw $ex;
            }
        }

        // 13. Register an audit trail
        if ($changed !== LexicalEntryChange::NO_CHANGE->value) {
            $event = $isNew ? new LexicalEntryCreated($lexicalEntry, $lexicalEntry->account_id) //
                            : new LexicalEntryEdited($lexicalEntry, $this->_authManager->check() ? $this->_authManager->user()->id : $lexicalEntry->account_id);

            event($event);

            // a new sense needs terms; a changed speech can make a sense a verb
            $senseChanges = LexicalEntryChange::KEYWORDS->value | LexicalEntryChange::WORD_OR_SENSE->value | LexicalEntryChange::METADATA->value;
            if ($isNew || $changed & $senseChanges) {
                event(new SenseEdited($sense));
            }
        }

        return $lexicalEntry;
    }

    /**
     * Pages through active lexical entries for a language, ordered by word. Supported filters:
     * `word`, `gloss` and `sense` (substring matches), `speech_id`, and `missing` (`source` or `sense`).
     */
    public function getLexicalEntriesForLanguage(int $languageId, array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        $like = fn (string $value) => '%'.addcslashes($value, '%_\\').'%';

        $query = LexicalEntry::active()
            ->where('lexical_entries.language_id', $languageId)
            ->join('words', 'words.id', 'lexical_entries.word_id')
            ->orderBy('words.word', 'asc')
            ->with('glosses', 'account', 'sense.word', 'speech', 'keywords', 'word')
            ->select('lexical_entries.*');

        if (! empty($filters['word'])) {
            $query->where('words.word', 'like', $like($filters['word']));
        }

        if (! empty($filters['gloss'])) {
            $query->whereHas('glosses', fn ($q) => $q->where('translation', 'like', $like($filters['gloss'])));
        }

        if (! empty($filters['sense'])) {
            $query->whereHas('sense.word', fn ($q) => $q->where('word', 'like', $like($filters['sense'])));
        }

        if (! empty($filters['speech_id'])) {
            $query->where('lexical_entries.speech_id', intval($filters['speech_id']));
        }

        switch ($filters['missing'] ?? null) {
            case 'source':
                $query->where(fn ($q) => $q->whereNull('lexical_entries.source')->orWhere('lexical_entries.source', ''));
                break;
            case 'sense':
                $query->whereDoesntHave('sense');
                break;
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Moves the lexical entry to a different sense, keeping everything else intact.
     */
    public function saveSense(LexicalEntry $lexicalEntry, string $senseString): LexicalEntry
    {
        $lexicalEntry->load('word', 'sense.word', 'glosses', 'keywords', 'lexical_entry_details');

        $oldSenseString = $lexicalEntry->sense?->word?->word;
        $keywords = $lexicalEntry->keywords
            ->pluck('keyword')
            ->reject(fn ($k) => $k === $oldSenseString)
            ->unique()
            ->values()
            ->all();

        return $this->saveLexicalEntry(
            $lexicalEntry->word->word,
            $senseString,
            $lexicalEntry,
            $lexicalEntry->glosses->all(),
            $keywords,
            $lexicalEntry->lexical_entry_details->all()
        );
    }

    public function deleteLexicalEntryWithId(int $id, ?int $replaceId = null)
    {
        $lexicalEntry = LexicalEntry::findOrFail($id);

        // Deleted lexical entries or deprecated (replaced) lexical entries cannot be deleted.
        if ($lexicalEntry->is_deleted) {
            return false;
        }

        $this->deleteLexicalEntry($lexicalEntry, $replaceId);

        return true;
    }

    /**
     * Gets keywords for the specified lexical entry.
     *
     * @return \stdClass
     */
    public function getKeywords(int $senseId, int $id)
    {
        $keywords = Keyword::join('words', 'words.id', 'keywords.word_id')
            ->where('keywords.sense_id', $senseId)
            ->where(function ($query) use ($id) {
                $query->whereNull('keywords.lexical_entry_id')
                    ->orWhere('keywords.lexical_entry_id', $id);
            })
            ->select('words.word')
            ->distinct()
            ->orderBy('words.word')
            ->get();

        return $keywords;
    }

    protected function createSense(Word $senseWord): Sense
    {
        $sense = Sense::find($senseWord->id);

        if (! $sense) {
            $sense = new Sense;
            $sense->setAttribute('id', $senseWord->id);
            $sense->description = $senseWord->word;

            $sense->save();
        }

        return $sense;
    }

    /**
     * Creates a lexical entry query using the QueryBuilder API. The following aliases are specified:
     * - g:  lexical_entries
     * - w:  words
     * - t:  glosses
     * - a:  accounts
     * - tg: lexical_entry_groups
     * - s:  speeches
     *
     * The method returns a query builder object, with a SELECT instruction. You can optionally append
     * further filters, and simply _get()_ when ready.
     */
    protected static function createLexicalEntryQuery(int $languageId = 0, bool $includeOld = true, ?callable $whereCallback = null): Builder
    {
        $filters = [
            ['g.is_deleted', 0],
        ];

        if (! $includeOld) {
            $filters[] = ['tg.is_old', 0];
        }

        if ($languageId !== 0) {
            $filters[] = ['g.language_id', $languageId];
        }

        static $columns = [
            'w.word', 'g.id', 't.translation', 'g.etymology', 's.name as type', 'g.source',
            'g.comments', 'g.tengwar', 'g.language_id', 'g.account_id', 'a.nickname as account_name',
            'w.normalized_word', 'g.created_at', 'g.updated_at', 'g.lexical_entry_group_id', 'tg.name as lexical_entry_group_name',
            'tg.is_canon', 'tg.is_old', 'tg.external_link_format', 'g.is_uncertain', 'g.external_id', 'g.is_rejected',
            'g.sense_id', 'tg.label as lexical_entry_group_label', 'g.label', 'g.latest_lexical_entry_version_id',
        ];

        $q0 = self::createLexicalEntryQueryWithoutDetails($columns)
            ->where($filters);

        if ($whereCallback != null) {
            $tmp = $whereCallback($q0);
            if ($tmp) {
                $q0 = $tmp;
            }
        }

        return $q0;
    }

    protected static function createLexicalEntryQueryWithoutDetails(array $columns)
    {
        return DB::table('lexical_entries as g')
            ->join('glosses as t', 'g.id', 't.lexical_entry_id')
            ->join('accounts as a', 'g.account_id', 'a.id')
            ->join('words as w', 'g.word_id', 'w.id')
            ->leftJoin('lexical_entry_groups as tg', 'g.lexical_entry_group_id', 'tg.id')
            ->leftJoin('speeches as s', 'g.speech_id', 's.id')
            ->select($columns);
    }

    /**
     * Executes a query created by `createLexicalEntryQuery` and attaches lexical entry details plus
     * precomputed derivations/derivatives/phonetic-developments (see
     * RebuildLexicalEntryDerivationData — none of these are computed live, for any result set
     * size). Joining lexical_entry_details onto the main query would yield a cross product of rows
     * per entry, inflating the result set and making the row limit unpredictable, so it's fetched
     * through a separate query instead.
     */
    protected function getLexicalEntriesWithDetails(Builder $query, int $limit): array
    {
        $rows = $query->limit($limit)->get();

        $entryIds = $rows->pluck('id')->unique();
        $detailsByEntryId = $entryIds->isEmpty()
            ? collect([])
            : LexicalEntryDetail::whereIn('lexical_entry_id', $entryIds)
                ->get()
                ->groupBy('lexical_entry_id')
                ->map(function (Collection $details) {
                    return $details->map(function (LexicalEntryDetail $detail) {
                        return new LexicalEntryDetail([
                            'category' => $detail->category,
                            'order' => $detail->order,
                            'text' => $detail->text,
                            'type' => $detail->type,
                        ]);
                    })->values();
                });

        $precomputedByEntryId = $entryIds->isEmpty()
            ? collect([])
            : $this->_lexicalEntryDerivationRepository->getPrecomputedDerivationDataForLexicalEntries($entryIds);

        foreach ($rows as $row) {
            $row->lexical_entry_details = $detailsByEntryId->get($row->id, collect([]));
            $row->precomputed_derivation_data = $precomputedByEntryId->get($row->id);
        }

        return $rows->all();
    }

    protected function deleteLexicalEntry(LexicalEntry $lexicalEntry, ?int $replaceId = null)
    {
        $replacement = $replaceId ? LexicalEntry::findOrFail($replaceId) : null;

        $lexicalEntry->keywords()->delete();

        // delete the sense if the specified lexical entry is the only lexical entry with that sense.
        if ($lexicalEntry->sense->lexical_entries()->count() === 1 /* = $lexicalEntry */) {
            $lexicalEntry->sense->keywords()->delete();
        }

        if (! $replaceId !== null) {
            $lexicalEntry->sentence_fragments()->update([
                'lexical_entry_id' => $replaceId,
            ]);

            $lexicalEntry->contributions()->update([
                'lexical_entry_id' => null,
            ]);
        }

        $lexicalEntry->is_deleted = true;
        $lexicalEntry->save();

        event(new LexicalEntryDestroyed($lexicalEntry, $replacement, $this->_authManager->check() ? $this->_authManager->user()->id : 0));
    }

    protected function saveVersion(LexicalEntry $lexicalEntry, int $changes)
    {
        // Make sure we're working with the latest version of the lexical entry.
        $lexicalEntry->refresh();

        $data = $lexicalEntry->toArray();
        $data['lexical_entry_id'] = $data['id'];
        $data['version_change_flags'] = $changes;
        unset($data['id']);

        try {
            DB::beginTransaction();

            $version = LexicalEntryVersion::create(self::versionAttributes(LexicalEntryVersion::class, $data));
            $version->lexical_entry_details()->saveMany(
                $lexicalEntry->lexical_entry_details->map(function ($d) {
                    return new LexicalEntryDetailVersion(self::versionAttributes(LexicalEntryDetailVersion::class, $d->getAttributes()));
                })
            );
            $version->glosses()->saveMany(
                $lexicalEntry->glosses->map(function ($t) {
                    return new GlossVersion(self::versionAttributes(GlossVersion::class, $t->getAttributes()));
                })
            );

            $lexicalEntry->latest_lexical_entry_version_id = $version->id;
            $lexicalEntry->save();

            DB::commit();
        } catch (\Exception $ex) {
            DB::rollBack();
            throw $ex;
        }
    }

    /**
     * Narrows a live model's attributes to what its version model keeps; the rest (ids,
     * timestamps, loaded relations) is deliberately left behind.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $versionClass
     */
    private static function versionAttributes(string $versionClass, array $attributes): array
    {
        return Arr::only($attributes, (new $versionClass)->getFillable());
    }
}
