<?php

namespace Tests\Unit\Controllers;

use App\Helpers\LinkHelper;
use App\Models\Gloss;
use App\Models\LexicalEntry;
use App\Models\LexicalEntryDerivationData;
use App\Models\LexicalEntryDetail;
use App\Models\LexicalEntryGroup;
use App\Models\Sentence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class BookControllerTest extends TestCase
{
    use DatabaseTransactions;

    private function makeEntry(): LexicalEntry
    {
        $entry = LexicalEntry::active()->whereHas('glosses')->whereHas('speech')->firstOrFail();

        $entry->word->forceFill(['word' => 'cuidatest-'])->save();
        $entry->language->forceFill(['name' => 'Testish'])->save();
        $entry->speech->forceFill(['name' => 'verb'])->save();
        $entry->glosses()->delete();
        $entry->glosses()->save(new Gloss(['translation' => 'to test']));
        $entry->lexical_entry_details()->delete();
        $entry->lexical_entry_details()->save(new LexicalEntryDetail([
            'category' => 'Cognates', 'text' => 'A cognate.', 'order' => 10,
        ]));
        $entry->forceFill(['label' => null, 'has_details' => true])->save();

        return $entry;
    }

    public function test_an_entry_page_names_the_entry()
    {
        $entry = $this->makeEntry();

        $this->get('/wt/'.$entry->id)
            ->assertOk()
            ->assertSee('<title>cuidatest- – Testish verb - ', false)
            ->assertSee('<h1 class="visually-hidden">cuidatest- – Testish verb</h1>', false)
            ->assertSee('content="cuidatest- – Testish verb: “to test”', false);
    }

    public function test_an_entry_page_renders_its_details_and_derivations()
    {
        $entry = $this->makeEntry();
        $step = [
            'group_uuid' => 'a', 'order' => 0, 'parent_form' => 'koy', 'parent_word' => 'koy', 'parent_label' => null,
            'parent_is_root' => true, 'parent_gloss' => 'live', 'parent_language_id' => $entry->language_id,
            'parent_lexical_entry_id' => 1, 'parent_url' => '/wt/1', 'is_uncertain' => false, 'is_rejected' => false,
            'source' => 'PE17/1', 'comment' => null, 'intermediate_stages' => null,
        ];
        LexicalEntryDerivationData::updateOrCreate(['lexical_entry_id' => $entry->id], [
            'derivations' => [[$step], [['source' => 'PE17/2'] + $step]],
            'derivatives' => ['children' => [], 'truncated' => false],
            'phonetic_developments' => [],
        ]);

        $html = $this->get('/wt/'.$entry->id)->assertOk()->getContent();
        $html = strstr($html, 'id="ed-preloaded-book"', true);

        $this->assertStringContainsString('<h4>Cognates</h4>', $html);
        $this->assertSame(1, substr_count($html, '<em>√KOY</em>'));
        $this->assertStringContainsString('[PE17/1; PE17/2]', $html);

        $page = $this->structuredData($entry)['subjectOf'][0];
        $this->assertContains(['@type' => 'WebPageElement', 'name' => 'Cognates', 'text' => 'A cognate.'], $page['hasPart']);
        $this->assertSame([
            ['@type' => 'DefinedTerm', 'name' => '√KOY', 'description' => 'Ancestor: live', 'url' => '/wt/1'],
        ], $page['mentions']);

        // the associations are for the page, not for what can be fetched in bulk
        $this->assertStringNotContainsString('KOY', $this->get("/wt/$entry->id.md")->getContent());
        $this->assertStringNotContainsString('KOY', $this->get("/api/v3/entries/$entry->id")->getContent());
    }

    public function test_an_entry_page_says_in_words_that_it_is_a_neologism()
    {
        $entry = $this->makeEntry();
        $group = LexicalEntryGroup::create(['name' => 'Unit test neologisms', 'is_canon' => false]);
        $group->forceFill(['label' => 'unit-test-coinage'])->save();
        $entry->forceFill(['lexical_entry_group_id' => $group->id])->save();

        $this->get('/wt/'.$entry->id)
            ->assertSee('” (unit-test-coinage).', false)
            ->assertSee('; unit-test-coinage)","inDefinedTermSet"', false)
            ->assertSee('Status: unit-test-coinage.');
    }

    public function test_the_canonical_url_ignores_the_requested_host()
    {
        $entry = $this->makeEntry();
        config(['app.url' => 'https://www.example.com']);

        $this->get('https://example.com/wt/'.$entry->id)
            ->assertSee('<link rel="canonical" href="https://www.example.com/wt/'.$entry->id.'">', false)
            ->assertSee('<meta property="og:url" content="https://www.example.com/wt/'.$entry->id.'">', false);

        $this->assertSame('https://www.example.com', resolve(LinkHelper::class)->canonical('/'));
    }

    public function test_an_unknown_external_entry_is_not_found()
    {
        $this->get('/wg/'.LexicalEntryGroup::firstOrFail()->id.'-unit-tests/no-such-entry')->assertNotFound();
    }

    public function test_the_markdown_version_holds_the_basics_and_nothing_else()
    {
        $entry = $this->makeEntry();
        $entry->language->forceFill(['short_name' => 's', 'category' => 'Late Period'])->save();
        $group = LexicalEntryGroup::create(['name' => 'Eldamo - tests', 'is_canon' => true,
            'external_link_format' => 'http://eldamo.org/word-{ExternalID}.html']);
        $entry->forceFill(['lexical_entry_group_id' => $group->id, 'external_id' => '42', 'source' => 'PE17/1',
            'is_uncertain' => false, 'is_rejected' => false])->save();
        $entry->sentence_fragments()->delete();

        $sentence = Sentence::approved()->whereHas('sentence_fragments')->firstOrFail();
        $sentence->sentence_fragments->first()->forceFill(['lexical_entry_id' => $entry->id])->save();

        $response = $this->get("/wt/$entry->id.md")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/markdown; charset=utf-8');

        $lines = explode("\n", trim($response->getContent()));
        $phrase = array_splice($lines, 8, 1)[0];
        $this->assertSame([
            '# cuidatest-',
            '',
            '- Language: Testish (sjn), Late Period',
            '- Part of speech: verb',
            '- Meaning: to test',
            '- Status: attested',
            '- Source: PE17/1 (Eldamo)',
            '- Updated: '.$entry->fresh()->updated_at->toDateString(),
            '- Eldamo: http://eldamo.org/word-42.html',
            '- Full entry: '.rtrim(config('app.url'), '/').'/wt/'.$entry->id,
        ], $lines);
        $this->assertStringStartsWith("- Phrases: [$sentence->name](", $phrase);
    }

    public function test_an_external_id_without_a_link_format_is_not_linked()
    {
        $entry = $this->makeEntry();
        $group = LexicalEntryGroup::create(['name' => 'Unlinked', 'is_canon' => true]);
        $entry->forceFill(['lexical_entry_group_id' => $group->id, 'external_id' => '42'])->save();

        $this->get("/wt/$entry->id.md")->assertOk()->assertDontSee('Eldamo');
    }

    public function test_the_structured_data_cannot_break_out_of_its_script()
    {
        $entry = $this->makeEntry();
        $entry->word->forceFill(['word' => '</script><b>'])->save();

        $this->assertSame('</script><b>', $this->structuredData($entry)['name']);
    }

    private function structuredData(LexicalEntry $entry): array
    {
        $html = $this->get('/wt/'.$entry->id)->getContent();
        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $match);

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_entries_are_rationed_across_routes()
    {
        config(['ed.entry_requests_per_day' => 2]);
        $entry = $this->makeEntry();

        $this->get("/wt/$entry->id.md")->assertOk();
        $this->getJson("/api/v3/lexical-entry/$entry->id")->assertOk();
        $this->getJson("/api/v3/book/translate/$entry->id")->assertTooManyRequests();
        $this->get('/wt/'.$entry->id)->assertOk();
    }

    public function test_the_page_does_not_publish_senses()
    {
        $entry = $this->makeEntry();

        $this->get('/wt/'.$entry->id)->assertDontSee('sense_id')->assertDontSee('precomputed_derivation_data');
    }
}
