@extends('_layouts.default')

@section('title', 'Developers')
@section('description', 'How to look up and search for entries in Parf Edhellen from your own programs and agents.')
@section('body')

<h1>Developers</h1>
<p>
  You can look up and search for entries from your own programs and agents. You don't need a key or an account. There is
  an <a href="/openapi.json">OpenAPI description</a> as well.
</p>

<div class="about-container">
<div class="about-section">
  <h2>Search</h2>
  <pre><code>GET {{ $api = app(\App\Helpers\LinkHelper::class)->canonical(route('api.entries', [], false)) }}?q=headland&amp;lang=sjn</code></pre>
  <p>
    <code>q</code> is an Elvish word or an English meaning, and <code>*</code> is a wildcard. <code>lang</code> is optional.
    You get the best matches in <code>entries</code>, at most {{ \App\Http\Controllers\Api\v3\EntryApiController::MAX_RESULTS }}.
  </p>
</div>

<div class="about-section">
  <h2>Look up an entry</h2>
  <pre><code>GET {{ $api }}/386642</code></pre>
  <p>The same facts are available as Markdown. Add <code>.md</code> to the address of any entry:</p>
  <pre><code>GET {{ app(\App\Helpers\LinkHelper::class)->canonical('/wt/386642.md') }}</code></pre>
  <p>An entry looks like this:</p>
  <pre><code>{
  "id": 386642,
  "word": "cuida-",
  "language": { "name": "Sindarin", "code": "sjn", "period": "Late Period (1950-1973)" },
  "part_of_speech": "verb",
  "meaning": "to bring to life, enliven, energize",
  "status": "neologism/reconstruction",
  "source": "Eldamo",
  "updated_at": "2025-09-08",
  "phrases": [],
  "eldamo_url": "http://eldamo.org/content/words/word-943996217.html",
  "url": "https://www.elfdict.com/wt/386642"
}</code></pre>
</div>

<div class="about-section">
  <h2>Getting it right</h2>
  <ul>
    <li>Say so when <code>status</code> isn't <em>attested</em>. Neologisms are made by the community, not by Tolkien.</li>
    <li>Don't mix words from different languages or periods.</li>
    <li>Cite the entry's <code>url</code> rather than a page of search results.</li>
  </ul>
</div>

<div class="about-section">
  <h2>Limits</h2>
  <p>
    Each IP address can make @number(config('ed.entry_searches_per_day')) searches and look up
    @number(config('ed.entry_requests_per_day')) entries a day. If you exceed a limit you get status 429, and
    <code>Retry-After</code> tells you how many seconds to wait. There is no bulk export.
  </p>
</div>

<div class="about-section">
  <h2>Terms</h2>
  @include('about._terms')
</div>

<div class="about-section">
  <h2>Languages</h2>
  <p>These are the values for <code>lang</code>. Sindarin and Quenya also go by <code>sjn</code> and <code>qya</code>.</p>
  <table class="table">
    <thead><tr><th>Language</th><th>Period</th><th>Value</th></tr></thead>
    <tbody>
      @foreach ($languages as $language)
      <tr><td>{{ $language->name }}</td><td>{{ $language->category }}</td><td><code>{{ $language->short_name }}</code></td></tr>
      @endforeach
    </tbody>
  </table>
</div>
</div>
@endsection
