{{--
    A business-facing list of one document kind (section 44). Rows are read-only and link to the document page;
    there is deliberately no control here that could accept, decline, approve or void anything.
--}}
@extends('frontend::register-portal.commercial-documents-layout', ['docTitle' => $title, 'docActive' => $kind])

@section('billing-body')
    @php
        // Status colour is a display choice, so it lives here; the word itself comes from the stored status.
        $tone = static function (string $status): string {
            if (in_array($status, ['issued', 'approved', 'applied', 'collected', 'settled', 'succeeded', 'paid', 'processed'], true)) {
                return ' billing-pill--success';
            }
            return in_array($status, ['void', 'rejected', 'failed', 'cancelled', 'uncollectible', 'payment_failed', 'sync_failed'], true)
                ? ' billing-pill--danger' : '';
        };
    @endphp

    @if (! $available)
        <section class="card mb-0">
            <div class="card-body">
                <h4 class="billing-section-title">Not available yet</h4>
                <p class="billing-note mb-3">
                    Motonos has not enabled {{ strtolower($title) }} on your account yet. When one is raised you will
                    see it here with the reason and who approved it.
                </p>
                <a class="billing-invoice-action" href="{{ route('vender.commercial.billing') }}">Back to subscription</a>
            </div>
        </section>
    @else
        <section class="card mb-2">
            <div class="card-body">
                <h4 class="billing-section-title">{{ $title }}</h4>
                <div class="table-responsive billing-table-scroll" role="region" aria-label="{{ $title }}" tabindex="0">
                    <table class="table billing-table">
                        <thead>
                            <tr>
                                <th scope="col">Document</th>
                                <th scope="col">Status</th>
                                <th scope="col">Reason</th>
                                <th scope="col">Date</th>
                                <th scope="col" class="billing-currency">Amount</th>
                                <th scope="col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($rows as $row)
                                <tr>
                                    <td>{{ $row['number'] }}</td>
                                    <td><span class="billing-pill{{ $tone($row['status']) }}">{{ \Illuminate\Support\Str::headline($row['status']) }}</span></td>
                                    <td>
                                        <div>{{ $row['reason'] }}</div>
                                        <div class="billing-detail">{{ $row['detail'] }}</div>
                                    </td>
                                    <td>{{ $row['when'] }}</td>
                                    <td class="billing-currency">{{ $row['amount'] }}</td>
                                    <td><a class="billing-invoice-action" href="{{ $row['href'] }}">View {{ \Illuminate\Support\Str::singular($title) }}</a></td>
                                </tr>
                            @empty
                                <tr><td colspan="6">No {{ strtolower($title) }} on your account yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="text-muted mb-0">
                    {{ $kind === 'credit_note' ? 'A credit note reduces what you owe.' : ($kind === 'debit_note' ? 'A debit note adds a charge to a future invoice.' : 'A refund returns money to the card or account that paid.') }}
                    Every figure is decided and approved by Motonos staff; if you disagree with one, contact Motonos billing.
                </p>
            </div>
        </section>
    @endif
@endsection
