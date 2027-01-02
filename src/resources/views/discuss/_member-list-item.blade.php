@inject('link', 'App\Helpers\LinkHelper')
<div class="r">
  <div class="c">
    @include('discuss._avatar', ['account' => $account])
  </div>
  <div class="c p2 member-list-account">
    <a href="{{ $link->author($account->id, $account->nickname) }}">{{ $account->nickname }}</a>
    @if (! empty($account->tengwar))
    @include('_shared._transcribed', ['text' => $account->tengwar])
    @endif
    <p class="profile-summary">
      Joined @date($account->created_at)
      &bull; 
      @markdownInline(mb_strimwidth($account->profile, 0, 64, '...'))
    </p>
  </div>
  <div class="c text-end member-list-number">
    @if (isset($detailsView))
      @include($detailsView, ['account' => $account, 'data' => isset($details) ? $details : null])
    @endif
  </div>
</div>