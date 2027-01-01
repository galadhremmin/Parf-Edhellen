<?php

namespace App\Http\Controllers;

use App\Helpers\LinkHelper;
use App\Http\Controllers\Abstracts\Controller;
use App\Models\ForumGroup;
use App\Models\LexicalEntry;
use App\Models\Sentence;
use DateInterval;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

class SitemapController extends Controller
{
    /**
     * The most URLs the sitemap protocol allows in one file.
     */
    const PAGE_SIZE = 50000;

    private LinkHelper $_linkHelper;

    private ?string $_domain;

    private ?string $_accessKey;

    public function __construct(LinkHelper $linkHelper)
    {
        $this->_linkHelper = $linkHelper;
        $this->_domain = config('app.url');
        $this->_accessKey = config('ed.sitemap_key');
    }

    /**
     * The public index at /sitemap.xml. Entries are paged by ID range, so that an entry never moves between files.
     */
    public function publicIndex()
    {
        $pages = Cache::remember('ed.sitemap.pages', DateInterval::createFromDateString('1 hour'), fn () => [
            'pages' => [1],
            'sentences' => [1],
            'discuss' => [1],
            'words' => range(1, max(1, (int) ceil($this->words()->distinct()->count('words.normalized_word') / self::PAGE_SIZE))),
            'entries' => LexicalEntry::active()
                ->selectRaw('DISTINCT FLOOR((id - 1) / ?) + 1 AS page', [self::PAGE_SIZE])
                ->orderBy('page')
                ->pluck('page')
                ->map(fn ($page) => (int) $page)
                ->all(),
        ]);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".
            '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        foreach ($pages as $context => $numbers) {
            foreach ($numbers as $page) {
                $url = $this->_linkHelper->canonical(route('sitemap.page', ['context' => $context, 'page' => $page], false));
                $xml .= '<sitemap><loc>'.$url.'</loc></sitemap>';
            }
        }

        return $this->xmlResponse($xml.'</sitemapindex>'."\n");
    }

    public function publicPage(string $context, int $page)
    {
        $to = $page * self::PAGE_SIZE;
        $from = $to - self::PAGE_SIZE;

        // list the public host, whichever one served the request
        URL::forceRootUrl(config('app.url'));

        $xml = $this->openUrlSet();
        match ($context) {
            'pages' => $this->addPages($xml),
            'sentences' => $this->addSentences($xml),
            'discuss' => $this->addDiscuss($xml),
            'words' => $this->addGlosses($xml, $from, $to),
            'entries' => $this->addEntries($xml, $from, $to),
        };

        return $this->xmlResponse($xml.'</urlset>'."\n");
    }

    public function index(Request $request, string $context)
    {
        if (! empty($this->_accessKey)) {
            if (! $request->has('key') || $request->input('key') !== $this->_accessKey) {
                return abort(401, 'Incorrect access token.');
            }
        }

        $xml = $this->openUrlSet();

        switch ($context) {
            case 'pages':
                $this->addPages($xml);
                break;
            case 'translations':

                $this->validate($request, [
                    'from' => 'required|numeric|min:0',
                    'to' => 'required|numeric|min:0',
                ]);

                $from = intval($request->input('from'));
                $to = intval($request->input('to'));

                $this->addGlosses($xml, $from, $to);

                break;
            case 'sentences':
                $this->addSentences($xml);
                break;
            case 'discuss':
                $this->addDiscuss($xml);
                break;
            default:
                abort(400, sprintf('"%s" is an unrecognised context.', $context));
        }

        $xml .= '</urlset>'."\n";

        return $this->xmlResponse($xml);
    }

    private function openUrlSet(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'."\n";
    }

    private function xmlResponse(string $xml)
    {
        return response($xml)
            ->header('Content-Type', 'text/xml; charset=utf-8');
    }

    /**
     * Active entries joined with their words. /w/{word} cannot match a slash, so those words have no page.
     */
    private function words()
    {
        return LexicalEntry::active()
            ->join('words', 'words.id', 'lexical_entries.word_id')
            ->where('words.normalized_word', 'NOT LIKE', '%/%');
    }

    private function addEntries(string &$xml, int $from, int $to)
    {
        $entries = LexicalEntry::active()
            ->selectRaw('id, DATE(COALESCE(updated_at, created_at)) AS last_modified')
            ->where('id', '>', $from)
            ->where('id', '<=', $to)
            ->orderBy('id')
            ->toBase()
            ->cursor();

        foreach ($entries as $entry) {
            $this->addNode($xml, $this->_linkHelper->lexicalEntry($entry->id), 'monthly', $entry->last_modified);
        }
    }

    private function addPages(string &$xml)
    {
        $routeNames = ['home', 'about', 'about.cookies', 'about.privacy', 'developers', 'flashcard', 'sentence.public', 'discuss.index'];

        foreach ($routeNames as $routeName) {
            $xml .= '<url>'.
                '<loc>'.route($routeName).'</loc>'.
                '<changefreq>weekly</changefreq>'.
                '</url>';
        }
    }

    private function addGlosses(string &$xml, int $from, int $to)
    {
        if ($from > $to || $to - $from > 50000) {
            return;
        }

        // One row per word with its date pre-formatted by SQL: no models, no Carbon.
        $words = $this->words()
            ->selectRaw('words.normalized_word, DATE(MAX(COALESCE(lexical_entries.updated_at, lexical_entries.created_at))) AS last_modified')
            ->groupBy('words.normalized_word')
            ->orderBy('words.normalized_word')
            ->skip($from)
            ->take($to - $from)
            ->toBase()
            ->cursor();

        foreach ($words as $word) {
            $this->addNode($xml,
                $this->_domain.'/w/'.urlencode($word->normalized_word),
                'monthly',
                $word->last_modified
            );
        }
    }

    private function addSentences(string &$xml)
    {
        $this->addNode($xml, route('sentence.public'));

        $sentences = Sentence::with('language')
            ->orderBy('language_id')
            ->get();

        $languages = [];

        foreach ($sentences as $sentence) {
            if (! array_key_exists($sentence->language_id, $languages)) {
                $languages[$sentence->language_id] = true;

                $this->addNode($xml,
                    $this->_linkHelper->sentencesByLanguage($sentence->language_id, $sentence->language->name)
                );
            }

            $this->addNode($xml,
                $this->_linkHelper->sentence($sentence->language_id, $sentence->language->name, $sentence->id, $sentence->name),
                'monthly',
                ($sentence->updated_at ?: $sentence->created_at)?->format('Y-m-d')
            );
        }
    }

    private function addDiscuss(string &$xml)
    {
        $this->addNode($xml, route('discuss.index'));

        $groups = ForumGroup::with(['forum_threads' => fn ($query) => $query->where('number_of_posts', '>', 0)])->get();
        foreach ($groups as $group) {
            $this->addNode($xml, $this->_linkHelper->forumGroup($group->id, $group->name));
            foreach ($group->forum_threads as $thread) {
                $this->addNode($xml, $this->_linkHelper->forumThread($group->id, $group->name, $thread->id, $thread->normalized_subject));
            }
        }
    }

    private function addNode(string &$xml, string $location, string $changeFrequency = 'monthly', ?string $lastModified = null)
    {
        $xml .= '<url>'.
            '<loc>'.htmlspecialchars($location, ENT_XML1).'</loc>'.
            ($lastModified !== null ? '<lastmod>'.$lastModified.'</lastmod>' : '').
            '<changefreq>'.$changeFrequency.'</changefreq>'.
            '</url>';
    }
}
