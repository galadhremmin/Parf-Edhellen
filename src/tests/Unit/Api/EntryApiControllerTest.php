<?php

namespace Tests\Unit\Api;

use App\Http\Controllers\Api\v3\EntryApiController;
use App\Models\LexicalEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class EntryApiControllerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_an_entry_matches_its_documentation()
    {
        $schema = json_decode(file_get_contents(public_path('openapi.json')), true)['components']['schemas']['Entry'];
        $entry = LexicalEntry::active()->whereHas('glosses')->firstOrFail();

        $json = $this->get("/api/v3/entries/$entry->id")->assertOk()->json();

        $this->assertSame(array_keys($schema['properties']), array_keys($json));
        $this->assertSame($entry->word->word, $json['word']);
    }

    public function test_search_finds_entries_by_meaning_in_one_language()
    {
        $entries = $this->get('/api/v3/entries?q=tree&lang=sjn')->assertOk()->json('entries');

        $this->assertNotEmpty($entries);
        $this->assertLessThanOrEqual(EntryApiController::MAX_RESULTS, count($entries));
        $this->assertSame(['Sindarin'], collect($entries)->pluck('language.name')->unique()->values()->all());
    }

    public function test_searches_without_a_match_are_empty()
    {
        $this->get('/api/v3/entries?q=zzqqxxzz')->assertOk()->assertExactJson(['entries' => []]);
    }

    public function test_mistakes_are_explained_in_json()
    {
        $this->get('/api/v3/entries')->assertUnprocessable()->assertJsonStructure(['message']);
        $this->get('/api/v3/entries?q[]=a')->assertUnprocessable()->assertJsonStructure(['message']);
        $this->get('/api/v3/entries?q=tree&lang=klingon')->assertUnprocessable()->assertJsonStructure(['message']);
        $this->get('/api/v3/entries/999999999')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_searches_are_rationed()
    {
        config(['ed.entry_searches_per_day' => 1]);

        $this->get('/api/v3/entries?q=zzqqxxzz')->assertOk();
        $this->get('/api/v3/entries?q=zzqqxxzz')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_the_developer_page_and_the_terms_are_published()
    {
        $this->get('/developers')->assertOk()->assertSee('/api/v3/entries?q=headland', false)->assertSee('without permission');
        $this->get('/about')->assertOk()->assertSee('without permission');
    }
}
