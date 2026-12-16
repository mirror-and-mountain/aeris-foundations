@extends('aeris::layouts.customer')
@section('title', \MM\Aeris\Support\Copy::text('pages.customer-portals.invoices-title'))
@section('content')
    <nav class="breadcrumb" aria-label="@copy('pages.customer-portals.invoices-breadcrumb-label')">
        <a href="{{ route('customer.organizations.index') }}">@copy('pages.customer-portals.invoices-back-to-organizations')</a>
        / <span aria-current="page">@copy('pages.customer-portals.invoices-title')</span>
    </nav>
    <h1>@copy('pages.customer-portals.invoices-title')</h1>
    <p class="mb-5 text-fg-muted">@copy('pages.customer-portals.invoices-description')</p>

    @if ($organizationErrors !== [])
        <section class="notice error mb-5" role="alert" aria-labelledby="invoice-errors-heading">
            <h2 id="invoice-errors-heading">@copy('pages.customer-portals.invoices-load-errors')</h2>
            <ul>
                @foreach ($organizationErrors as $error)
                    <li><strong>{{ $error['organization'] }}</strong>: @copy('pages.customer-portals.invoices-organization-error')</li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($invoices->total() > 0)
        <div class="card table-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">@copy('pages.customer-portals.invoices-organization')</th>
                        <th scope="col">@copy('pages.customer-portals.invoices-number')</th>
                        <th scope="col">@copy('pages.customer-portals.request-plan')</th>
                        <th scope="col">@copy('pages.customer-portals.invoices-amount-due')</th>
                        <th scope="col">@copy('pages.customer-portals.invoices-status')</th>
                        <th scope="col">@copy('pages.customer-portals.invoices-actions')</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoices as $invoice)
                        <tr>
                            <td><a href="{{ route('customer.organizations.show', $invoice['organization_id']) }}">{{ $invoice['organization'] }}</a></td>
                            <td>@if ($invoice['url'])<a href="{{ $invoice['url'] }}" target="_blank" rel="noopener noreferrer">{{ $invoice['number'] }}</a>@else {{ $invoice['number'] }} @endif</td>
                            <td>{{ $invoice['plan'] ?? '—' }}</td>
                            <td>{{ $invoice['currency'] }} {{ $invoice['amount_due'] }}</td>
                            <td>@if ($invoice['overdue']) @copy('pages.customer-portals.invoices-overdue') @else {{ $invoice['status'] }} @endif</td>
                            <td>
                                @if ($invoice['url'])
                                    <a class="icon-action" href="{{ $invoice['url'] }}" target="_blank" rel="noopener noreferrer"
                                        aria-label="@copy('pages.customer-portals.invoices-open-link', ['number' => $invoice['number']])"
                                        title="@copy('pages.customer-portals.invoices-open-link', ['number' => $invoice['number']])">
                                        <svg class="action-icon" aria-hidden="true"><use href="#icon-open-site"></use></svg>
                                    </a>
                                @else
                                    <span class="text-fg-muted">@copy('pages.customer-portals.invoices-link-unavailable')</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($invoices->lastPage() > 1)
            <nav class="mt-5 flex flex-wrap items-center justify-between gap-3" aria-label="@copy('pages.customer-portals.invoices-pagination-label')">
                <p class="text-sm text-fg-muted">@copy('pages.customer-portals.invoices-pagination-summary', [
                    'current' => $invoices->currentPage(),
                    'last' => $invoices->lastPage(),
                    'total' => $invoices->total(),
                ])</p>
                <div class="action-bar">
                    @if ($invoices->previousPageUrl())
                        <a class="button-secondary" rel="prev" href="{{ $invoices->previousPageUrl() }}">@copy('pages.customer-portals.invoices-previous')</a>
                    @endif
                    @if ($invoices->nextPageUrl())
                        <a class="button-secondary" rel="next" href="{{ $invoices->nextPageUrl() }}">@copy('pages.customer-portals.invoices-next')</a>
                    @endif
                </div>
            </nav>
        @endif
    @elseif ($organizationErrors === [])
        <p class="notice mt-5">@copy('pages.customer-portals.invoices-empty')</p>
    @endif
@endsection
