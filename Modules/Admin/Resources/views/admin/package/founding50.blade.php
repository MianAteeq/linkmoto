@extends('admin::admin.commercial.layout')
@section('commercial_title', 'Founding settings')

@section('commercial_content')
@php
    $localDate = fn ($date) => $date ? \Carbon\CarbonImmutable::parse($date, 'UTC')->setTimezone('Europe/London') : null;
    $dates = [
        'beta_start' => ['Beta start date', $localDate($policy?->qualification_starts_at)],
        'beta_end' => ['Beta end date (inclusive)', $localDate($policy?->qualification_ends_at)?->subDay()],
        'activation' => ['Post-beta discount activation', $localDate($policy?->discount_effective_at)],
    ];
    $eligibility = app(\App\Services\Commercial\Founding50EligibilityService::class);
    $maxMembers = $eligibility->memberCap($policy);
    $awarded = (int) $programme->original_awards;
    $progress = min(100, (int) round($awarded / max(1, $maxMembers) * 100));
    $ratePercent = rtrim(rtrim(number_format((int) ($policy?->rate_bps ?? 0) / 100, 2), '0'), '.') ?: '0';
    $statusBadges = ['draft' => 'secondary', 'accepting' => 'success', 'paused' => 'warning', 'closed' => 'danger'];
    $progressBar = ['accepting' => 'bg-success', 'paused' => 'bg-warning'][$programme->status] ?? 'bg-secondary';
@endphp

<div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
    <div>
        <h4 class="mb-0 font-weight-bold">Founding programme</h4>
        <small class="text-muted">{{ $ratePercent }}% off for the first {{ $maxMembers }} verified beta businesses. All dates use UK time.</small>
    </div>
    <span class="badge badge-{{ $statusBadges[$programme->status] ?? 'warning' }} px-2 py-1">{{ ucfirst($programme->status) }}</span>
</div>

<div class="card mb-3" style="border-radius: 8px;">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-end mb-1">
            <span class="font-weight-bold">Memberships awarded</span>
            <span><strong>{{ $awarded }}</strong> of {{ $maxMembers }}</span>
        </div>
        <div class="progress" style="height: 10px;">
            <div class="progress-bar {{ $progressBar }}" role="progressbar" style="width: {{ $progress }}%"
                aria-valuenow="{{ $awarded }}" aria-valuemin="0" aria-valuemax="{{ $maxMembers }}"></div>
        </div>
        <div class="row mt-3">
            @foreach ($dates as [$label, $date])
                <div class="col-sm-4 mb-2">
                    <div class="border rounded p-2 h-100">
                        <small class="text-muted d-block">{{ $label }}</small>
                        <span class="font-weight-bold">{{ $date?->format('j M Y') ?? 'Not set' }}</span>
                    </div>
                </div>
            @endforeach
            <div class="col-sm-4 mb-2">
                <div class="border rounded p-2 h-100">
                    <small class="text-muted d-block">Discount rate</small>
                    <span class="font-weight-bold">{{ $ratePercent }}%</span>
                </div>
            </div>
            <div class="col-sm-4 mb-2">
                <div class="border rounded p-2 h-100">
                    <small class="text-muted d-block">Retention window</small>
                    <span class="font-weight-bold">{{ (int) ($policy?->retention_days ?? 0) }} days</span>
                </div>
            </div>
            <div class="col-sm-4 mb-2">
                <div class="border rounded p-2 h-100">
                    <small class="text-muted d-block">Policy version</small>
                    <span class="font-weight-bold">v{{ (int) ($policy?->version ?? 0) }}</span>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3" style="border-radius: 8px;">
    <div class="card-header bg-white font-weight-bold" style="border-radius: 8px 8px 0 0;">Programme settings</div>
    <div class="card-body">
        <form method="POST" action="{{ route('admin.founding50.update') }}">
            @csrf
            @method('PUT')
            <div class="form-row">
                @foreach ($dates as $key => [$label, $date])
                    <div class="form-group col-md-4">
                        <label for="{{ $key }}">{{ $label }}</label>
                        <input class="form-control" type="date" id="{{ $key }}" name="{{ $key }}"
                            value="{{ old($key, $date?->toDateString()) }}" required>
                        @error($key)<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                    </div>
                @endforeach
            </div>
            <div class="form-row">
                <div class="form-group col-md-4">
                    <label for="rate_percent">Discount rate (%)</label>
                    <input class="form-control" type="number" id="rate_percent" name="rate_percent"
                        step="0.01" min="0" max="100" value="{{ old('rate_percent', $ratePercent) }}" required>
                    @error('rate_percent')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="form-group col-md-4">
                    <label for="max_members">Member cap</label>
                    <input class="form-control" type="number" id="max_members" name="max_members"
                        min="1" max="100000" value="{{ old('max_members', $maxMembers) }}" required>
                    @error('max_members')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="form-group col-md-4">
                    <label for="retention_days">Retention window (days)</label>
                    <input class="form-control" type="number" id="retention_days" name="retention_days"
                        min="1" max="3650" value="{{ old('retention_days', (int) ($policy?->retention_days ?? 30)) }}" required>
                    @error('retention_days')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="form-group">
                <label for="reason">Reason for change</label>
                <textarea class="form-control" id="reason" name="reason" rows="2" maxlength="2000"
                    placeholder="Why are these settings being set or changed?" required>{{ old('reason') }}</textarea>
                @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
            </div>
            <small class="text-muted d-block mb-2">Saving snapshots a new policy version. Businesses already awarded keep
                the rate and terms they were awarded under; changes apply to future awards only.</small>
            <button type="submit" class="btn text-white" style="background:#000;border-radius:8px;">Save programme settings</button>
        </form>
    </div>
</div>

@if ($programme->status === 'accepting')
    <div class="card mb-3" style="border-radius: 8px; border-color: #dc3545;">
        <div class="card-body d-flex flex-wrap align-items-start justify-content-between">
            <div style="max-width: 420px;">
                <strong class="d-block">Stop awarding</strong>
                <small class="text-muted">Immediately stops new Founding awards and hides the programme from checkout.
                    Businesses already awarded keep their discount. Awards can be resumed later.</small>
            </div>
            <form method="POST" action="{{ route('admin.founding50.stop') }}" class="mt-2 mt-sm-0" style="max-width: 360px;">
                @csrf
                <div class="form-group mb-2">
                    <label class="small" for="stop_reason">Reason for stopping</label>
                    <textarea class="form-control form-control-sm" id="stop_reason" name="reason" rows="2" maxlength="2000" required>{{ old('reason') }}</textarea>
                    @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
                <div class="form-check mb-2">
                    <input class="form-check-input" type="checkbox" id="confirm_stop" name="confirm_stop" value="1" required>
                    <label class="form-check-label small" for="confirm_stop">I understand new awards stop immediately.</label>
                </div>
                <button class="btn btn-danger">Stop programme</button>
            </form>
        </div>
    </div>
@elseif ($programme->status === 'paused')
    <div class="alert alert-warning">
        Awards are stopped. Qualifying businesses are not awarded and the programme is hidden from checkout.
        Businesses already awarded keep their discount.
    </div>
    @if (config('commercial_billing.mode') === 'test')
        <div class="card mb-3" style="border-radius: 8px;">
            <div class="card-body d-flex flex-wrap align-items-start justify-content-between">
                <div style="max-width: 420px;">
                    <strong class="d-block">Resume awards</strong>
                    <small class="text-muted">Reopens automatic awarding from verified qualification events in test mode,
                        using the current policy version above.</small>
                </div>
                <form method="POST" action="{{ route('admin.founding50.resume') }}" class="mt-2 mt-sm-0" style="max-width: 360px;">
                    @csrf
                    <div class="form-group mb-2">
                        <label class="small" for="resume_reason">Reason for resuming</label>
                        <textarea class="form-control form-control-sm" id="resume_reason" name="reason" rows="2" maxlength="2000" required>{{ old('reason') }}</textarea>
                        @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="confirm_resume" name="confirm_resume" value="1" required>
                        <label class="form-check-label small" for="confirm_resume">I understand awards will begin automatically.</label>
                    </div>
                    <button class="btn btn-outline-primary">Resume awards</button>
                </form>
            </div>
        </div>
    @else
        <small class="text-muted d-block mb-3">Resuming awards requires test billing mode.</small>
    @endif
@elseif ($programme->status === 'draft')
    @if ($policy?->qualification_starts_at && config('commercial_billing.mode') === 'test')
        <div class="card" style="border-radius: 8px;">
            <div class="card-body d-flex flex-wrap align-items-start justify-content-between">
                <div>
                    <strong class="d-block">Open test awards</strong>
                    <small class="text-muted">Starts automatic awarding from verified qualification events in test mode.
                        Awards can be stopped at any time from this page.</small>
                </div>
                <form method="POST" action="{{ route('admin.founding50.open-test-awards') }}" class="mt-2 mt-sm-0">
                    @csrf
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="confirm_test_awards" name="confirm_test_awards" value="1" required>
                        <label class="form-check-label small" for="confirm_test_awards">I understand awards will begin automatically.</label>
                    </div>
                    <button class="btn btn-outline-primary">Open test awards</button>
                </form>
            </div>
        </div>
    @else
        <div class="alert alert-info mb-0">
            Save the programme schedule above, then open test awards (test billing mode) to start awarding.
        </div>
    @endif
@endif
@endsection