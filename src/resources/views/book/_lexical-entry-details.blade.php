{{-- What the glossary app shows below an entry, for readers that don't run it. --}}
@foreach ($lexicalEntry->lexical_entry_details ?? [] as $detail)
<section class="LexicalEntryDetails details">
  <header><h4>{{ $detail->category }}</h4></header>
  <div class="details__body{{ ! empty($detail->type) ? ' '.$detail->type : '' }}">
    {!! $detail->text !!}
  </div>
</section>
@endforeach

@if (! empty($lexicalEntry->derivatives['children']))
<section class="details">
  <header><h4>Derivatives</h4></header>
  @include('book._derivatives', ['nodes' => $lexicalEntry->derivatives['children']])
</section>
@endif

@if (! empty($lexicalEntry->derivations))
<section class="details">
  <header><h4>Derivations</h4></header>
  <ul>
    {{-- one chain is recorded per citation, so the same ancestry recurs with different sources --}}
    @foreach (collect($lexicalEntry->derivations)->groupBy(fn ($chain) => json_encode(collect($chain)->map(fn ($step) => [
      $step['parent_language_id'], $step['parent_lexical_entry_id'] ?? $step['parent_form'], $step['is_uncertain'], $step['is_rejected'],
    ]))) as $chains)
    <li>
      @foreach ($chains->first() as $step)
      &larr; {{ $languages->firstWhere('id', $step['parent_language_id'])?->name }}
      @include('book._reference', [
        'form' => $step['parent_is_root'] ? '√'.mb_strtoupper($step['parent_form']) : ($step['parent_word'] ?: $step['parent_form']),
        'url'  => $step['parent_url'],
        'gloss' => $step['parent_gloss']
      ])
      @if ($step['is_uncertain']) (uncertain) @endif
      @if ($step['is_rejected']) (rejected) @endif
      @endforeach
      @if (($sources = $chains->pluck('0.source')->filter()->unique())->isNotEmpty())
      [{{ $sources->implode('; ') }}]
      @endif
    </li>
    @endforeach
  </ul>
</section>
@endif

@if (! empty($lexicalEntry->phonetic_developments))
<section class="details">
  <header><h4>Phonetic Developments</h4></header>
  <ul>
    @foreach (collect($lexicalEntry->phonetic_developments)->unique(fn ($chain) => json_encode(collect($chain)->map(fn ($step) => [$step['word'], $step['rule']]))) as $chain)
    <li>{{ collect($chain)->pluck('word')->map(fn ($word) => "[$word]")->implode(' > ') }}</li>
    @endforeach
  </ul>
</section>
@endif

@if (! empty($lexicalEntry->inflections))
<section class="details">
  <header><h4>Inflections</h4></header>
  <table class="table">
    <thead><tr><th>Word</th><th>Inflection</th><th>Source</th></tr></thead>
    <tbody>
      @foreach ($lexicalEntry->inflections as $group)
      <?php $first = $group->first(); ?>
      <tr>
        <td>
          @if ($first->is_rejected)<s>{{ $first->word }}</s> (rejected)@else{{ $first->word }}@endif
          @if ($first->is_neologism) (neologism) @endif
        </td>
        <td>{{ $first->speech?->name }} {{ $group->pluck('inflection.name')->filter()->implode(' ') }}</td>
        <td>
          @if ($first->sentence_url)
          <a href="{{ $first->sentence_url }}">{{ $first->sentence->name }}</a>
          @else
          {{ $first->source }}
          @endif
        </td>
      </tr>
      @endforeach
    </tbody>
  </table>
</section>
@endif
