@extends('aeris::layouts.app')
@section('title', \MM\Aeris\Support\Copy::text('pages.customers.delete-title'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.customers.breadcrumb')">
        <a href="{{ route('management.customers.index') }}">@copy('pages.customers.title')</a> /
        <a href="{{ route('management.customers.edit', $customer->id) }}">{{ $customer->name }}</a> /
        <span aria-current="page">@copy('pages.customers.delete-title')</span>
    </nav>
    <h1>@copy('pages.customers.delete-title')</h1>
    <p>@copy('pages.customers.delete-account-help')</p>
    <p>@copy('pages.customers.delete-owner-warning')</p>
    <form class="card" method="post" action="{{ route('management.customers.destroy', $customer->id) }}">
        @csrf @method('DELETE')
        <p><strong>{{ $customer->name }}</strong> · {{ $customer->email }}</p>
        <label for="delete-confirmation">@copy('pages.customers.confirm-email')</label>
        <input id="delete-confirmation" name="confirmation" type="email" value="{{ old('confirmation') }}" required autocomplete="off">
        <div class="form-actions">
            <button class="button-danger" type="submit">@copy('pages.customers.delete-account')</button>
            <a class="button-secondary" href="{{ route('management.customers.edit', $customer->id) }}">@copy('pages.customers.cancel')</a>
        </div>
    </form>
@endsection
