@props([
    'content' => [],
])
<div class="sidebar-inner">
    Sidebar
    <ul>
        @foreach ($content as $item)
        @endforeach
    </ul>
</div>
