<?php

namespace Tests\Unit\Controllers;

use App\Helpers\LinkHelper;
use App\Models\Gloss;
use App\Models\LexicalEntry;
use App\Models\LexicalEntryDerivationData;
use App\Models\LexicalEntryDetail;
use App\Models\LexicalEntryGroup;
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
    }

    public function test_an_entry_page_says_in_words_that_it_is_a_neologism()
    {
        $entry = $this->makeEntry();
        $group = LexicalEntryGroup::create(['name' => 'Unit test neologisms', 'is_canon' => false]);
        $group->forceFill(['label' => 'unit-test-coinage'])->save();
        $entry->forceFill(['lexical_entry_group_id' => $group->id])->save();

        $this->get('/wt/'.$entry->id)
            ->assertSee('” (unit-test-coinage).', false)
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
}
