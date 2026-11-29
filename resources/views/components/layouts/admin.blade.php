@props(['title' => null])
@extends('keystone::layouts.admin')

@section('title', $title ?? page()->title)
@section('sidebar-navigation')
    @include('admin.partials.navigation')
@endsection
@section('account-actions')
    @if (app()->environment('local') && auth()->user()?->canPublishSite())
        <li><a href="{{ route('admin.local-reset.show') }}" class="sidebar-account-link">Reset site</a></li>
    @endif
@endsection
@section('content-heading')
    <h1>{{ $title ?? page()->title }}</h1>
@endsection
@section('content')
    <div id="content">{{ $slot }}</div>
@endsection
