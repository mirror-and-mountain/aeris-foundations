@extends('aeris::sites.layout')
@section('title', 'Cloudflare status')
@section('content')
    <h1>Cloudflare status</h1>
    <p>Read the status of an existing Cloudflare for SaaS hostname or Tunnel. This does not create resources, verify DNS or configure routing.</p>
    @if (isset($error)) <p class="notice error" role="alert">{{ $error }}</p> @endif
    @if ($errors->any()) <div class="notice error" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div> @endif
    <form class="card" method="post" action="{{ route('settings.cloudflare.check') }}">
        @csrf
        <label for="type">Resource</label>
        <select id="type" name="type">
            <option value="hostname">Custom hostname</option>
            <option value="tunnel">Tunnel</option>
        </select>
        <label for="id">Resource ID</label>
        <input id="id" name="id" required>
        <button class="button" type="submit">Check status</button>
    </form>
    @if (isset($result))
        <div class="card">
            @if ($type === 'hostname')
                <p>Hostname: {{ $result['hostname'] }}</p>
                <p>Hostname status: {{ $result['status'] }}</p>
                <p>Certificate status: {{ $result['certificate'] }}</p>
            @else
                <p>Tunnel: {{ $result['name'] }}</p>
                <p>Tunnel status: {{ $result['status'] }}</p>
            @endif
            <p class="muted">These statuses do not prove that DNS, ingress, or the correct site route is ready.</p>
        </div>
    @endif
@endsection
