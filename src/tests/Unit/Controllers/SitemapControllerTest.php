<?php

namespace Tests\Unit\Controllers;

use App\Http\Controllers\SitemapController;
use App\Models\LexicalEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class SitemapControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_index_lists_sitemaps_that_exist()
    {
        config(['ed.sitemap_key' => 'secret']);

        $index = simplexml_load_string($this->get('/sitemap.xml')->assertOk()->getContent());
        $paths = collect($index->xpath('//*[local-name()="loc"]'))->map(fn ($loc) => parse_url((string) $loc, PHP_URL_PATH));

        foreach (['pages', 'sentences', 'discuss', 'words', 'entries'] as $context) {
            $path = $paths->first(fn ($path) => str_starts_with($path, "/sitemap-$context-"));
            $this->assertNotNull($path);
            $this->assertNotFalse(simplexml_load_string($this->get($path)->assertOk()->getContent()));
        }
    }

    public function test_entries_are_listed_until_they_are_deleted()
    {
        $entry = LexicalEntry::active()->firstOrFail();
        $path = '/sitemap-entries-'.(int) ceil($entry->id / SitemapController::PAGE_SIZE).'.xml';
        $loc = '/wt/'.$entry->id.'</loc>';

        $this->assertStringContainsString($loc, $this->get($path)->getContent());

        $entry->forceFill(['is_deleted' => 1])->save();
        $this->assertStringNotContainsString($loc, $this->get($path)->getContent());
    }

    public function test_urls_ignore_the_requested_host()
    {
        config(['app.url' => 'https://www.example.com']);

        foreach (['/sitemap.xml', '/sitemap-pages-1.xml', '/sitemap-sentences-1.xml'] as $path) {
            $this->get('https://example.com'.$path)
                ->assertSee('<loc>https://www.example.com', false)
                ->assertDontSee('<loc>https://example.com', false);
        }
    }

    public function test_unknown_sitemaps_are_not_found()
    {
        $this->get('/sitemap-accounts-1.xml')->assertNotFound();
        $this->get('/sitemap-entries-0.xml')->assertNotFound();
    }
}
