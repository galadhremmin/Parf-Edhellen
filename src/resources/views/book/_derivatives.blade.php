<ul>
  @foreach ($nodes as $node)
  <li>
    {{ $languages->firstWhere('id', $node['language_id'])?->name }}
    @include('book._reference', ['form' => $node['word'] ?: $node['form'], 'url' => $node['url'], 'gloss' => $node['gloss']])
    @if (! empty($node['children']))
    @include('book._derivatives', ['nodes' => $node['children']])
    @endif
  </li>
  @endforeach
</ul>
