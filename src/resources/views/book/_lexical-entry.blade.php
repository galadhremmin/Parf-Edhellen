@inject('link', 'App\Helpers\LinkHelper')

<blockquote id="gloss-block-{{ $lexicalEntry->id }}"
  class="gloss{{ $lexicalEntry->is_canon ? '' : ' contribution' }}">
  <h3 rel="gloss-word" class="gloss-word">
    @if (!$lexicalEntry->is_canon || $lexicalEntry->is_uncertain)
    <span class="TextIcon TextIcon--asterisk fs-5" aria-hidden="true"></span>
    <span class="visually-hidden">Neologism/unattested:</span>
    @endif
    <span class="{{ $lexicalEntry->is_rejected ? 'rejected' : '' }}">
      @if ($linked ?? false)
      <a href="{{ $link->lexicalEntry($lexicalEntry->id) }}">{{ $lexicalEntry->word }}</a>
      @else
      {{ $lexicalEntry->word }}
      @endif
    </span>
    @if (isset($lexicalEntry->label) && ! empty($lexicalEntry->label))
    <span class="gloss-word__neologism">
      <span class="badge rounded-pill badge-sm bg-info position-absolute top-0 start-0 ms-1 translate-middle-y" title="{{ $lexicalEntry->label }}">{{ $lexicalEntry->label }}</span>
    </span>
    @endif
  </h3>

  <p>
    @if ($lexicalEntry->tengwar != null)
    &#32;@include('_shared._transcribed', ['text' => $lexicalEntry->tengwar ])
    @endif
    @if ($lexicalEntry->type)
      <span class="word-type" rel="trans-type">{{ $lexicalEntry->type }}.</span>
    @endif
    <span rel="trans-gloss">{{ $lexicalEntry->all_glosses }}</span>
  </p>

  @if (!isset($hideComments) || !$hideComments)
  <div class="word-comments" rel="trans-comments">{!! $lexicalEntry->comments !!}</div>
  @endif

  @if ($single ?? false)
  @include('book._lexical-entry-details', ['languages' => $entities['languages'] ?? collect()])
  @endif

  <footer class="word-footer">
    @if (is_object($lexicalEntry->language))
    {{ $lexicalEntry->language->name }}
    @endif

    @if (!empty($lexicalEntry->source))
      <span class="word-source" rel="trans-source">[{{ $lexicalEntry->source }}]</span>
    @endif
  
    @if (!empty($lexicalEntry->etymology))
      <span class="word-etymology" rel="trans-etymology">{{ $lexicalEntry->etymology }}.</span>
    @endif
  
    @if ($lexicalEntry->lexical_entry_group_id != null)
      Group: <span>{{ $lexicalEntry->lexical_entry_group_name }}</span>.
    @endif
  
    @if ($status = collect([$lexicalEntry->lexical_entry_group_label ?? null, $lexicalEntry->label ?? null])->filter()->implode(', '))
      Status: {{ $status }}.
    @endif

    Published @date($lexicalEntry->created_at) by 
    <a href="{{ $link->author($lexicalEntry->account_id, $lexicalEntry->account_name) }}" rel="author" title="View profile for {{ $lexicalEntry->account_name }}.">
      <span>{{ $lexicalEntry->account_name }}</span>
    </a>
  </footer>
</blockquote>
