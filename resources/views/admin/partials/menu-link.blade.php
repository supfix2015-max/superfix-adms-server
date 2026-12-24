@php($active = $isActiveNavLeaf($item))
@php($count = $navCount($item))
<a href="{{ $item['route'] }}" class="nav-link sidebar-subitem {{ $active ? 'active' : '' }}" @if($active) aria-current="page" @endif>
    <i class="bi {{ $item['icon'] }}" aria-hidden="true"></i>
    <span>{{ $item['label'] }}</span>
    @if ($count)<b class="sidebar-count" title="{{ $count }} to look at">{{ $count > 99 ? '99+' : $count }}</b>@endif
</a>
