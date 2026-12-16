@extends('admin::admin.commercial.layout')
@section('commercial_title', $plan->exists ? 'Edit plan' : 'Add plan')

@section('css_custom')
<style>
.plan-fields { display: grid; gap: 16px; grid-template-columns: repeat(2, minmax(0, 1fr)); }
.plan-grid { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); gap: 16px; align-items: start; }
.plan-panel { min-width: 0; background: #fff; border: 1px solid #ddd; border-radius: 10px; padding: 16px; margin-bottom: 14px; }
.plan-panel > h4, .plan-panel > legend { color: #181818; font-size: 1.05rem; font-weight: 600; }
.plan-panel > h4 { padding-bottom: 12px; margin-bottom: 14px; border-bottom: 1px solid #e4e4e4; }
.plan-stack { display: grid; gap: 12px; }
.plan-editor .form-control { border-color: #ddd; }
.plan-editor .form-control:not(textarea) { min-height: 42px; border-radius: 22px; }
.plan-editor textarea.form-control { border-radius: 8px; }
.plan-editor :focus-visible { outline: 2px solid #087039; outline-offset: 2px; }
.plan-choice { display: flex; align-items: center; gap: 12px; border: 1px solid #dce1ea; border-radius: 8px; padding: 12px; cursor: pointer; }
.plan-choice:has(input:checked) { background: #f1faf4; border-color: #087039; }
.plan-choice input { order: 1; margin-left: auto; accent-color: #087039; }
.plan-choice i { color: #252525; font-size: 1.4rem; }
.plan-preview { position: sticky; top: 80px; overflow-wrap: anywhere; }
.plan-preview .plan-beta-price { font-size: 1.5rem; font-weight: 600; color: #171717; }
.plan-preview dt { font-weight: 500; }
.plan-preview hr { margin: 14px 0; }
.plan-preview .plan-trial { color: #087039; }
.plan-footer { background: white; border-top: 1px solid #ddd; padding: 12px 0; }
@media (max-width: 1050px) { .plan-grid { grid-template-columns: minmax(0, 1fr); } .plan-preview { position: static; } }
@media (max-width: 576px) { .plan-fields { grid-template-columns: minmax(0, 1fr); } }
</style>
@endsection

@section('commercial_content')
@php
    $selected = array_map('intval', (array) old('products', $plan->exists ? $plan->products->modelKeys() : []));
    $productData = $products->mapWithKeys(fn ($product) => [$product->id => [
        'name' => $product->name, 'features' => $product->active ? $product->features->pluck('name', 'id')->all() : [],
    ]]);
    $productDisplay = [
        'operations' => ['la-wrench', 'Day-to-day business management.'],
        'hub_listing' => ['la-map-marker', 'Public business profile and customer discovery.'],
        'hub_connect' => ['la-link', 'Online bookings and customer transactions.'],
    ];
    $dailyTestPlan = $plan->billing_interval === 'day';
    $priceInterval = $dailyTestPlan ? 'day' : 'month';
    $cadence = $dailyTestPlan ? 'daily' : 'monthly';
    $priceLabels = ['beta_base' => "Beta {$cadence} price", 'beta_unit' => 'Beta additional Trade Unit', 'standard_base' => "Post-beta {$cadence} price", 'standard_unit' => 'Post-beta additional Trade Unit'];
@endphp
<form id="plan-editor" class="plan-editor" method="POST" action="{{ $plan->exists ? route('admin.package.update', $plan) : route('admin.package.store') }}">
    @csrf
    @if ($plan->exists)
        @method('PUT')
    @endif
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div class="plan-grid">
        <div>
            <section class="plan-panel">
                <h4><i class="la la-sliders mr-50" aria-hidden="true"></i>Plan information</h4>
                <div class="plan-stack mb-1">
                    <div><label for="name">Plan name</label><input id="name" name="name" class="form-control" maxlength="255" value="{{ old('name', $plan->name) }}" required></div>
                    <div><label for="code">Plan code</label><input id="code" name="code" class="form-control" maxlength="100" pattern="[a-z][a-z0-9_]*" value="{{ $plan->exists ? $plan->code : old('code') }}" @if ($plan->exists) readonly @endif required><small class="text-muted">Lowercase letters, numbers and underscores.</small></div>
                </div>
                <label for="description">Description</label>
                <textarea class="form-control" name="description" id="description" rows="3" maxlength="5000">{{ old('description', $plan->description) }}</textarea>
            </section>

            <fieldset class="plan-panel">
                <legend class="h4 float-none w-auto"><i class="la la-cubes mr-50" aria-hidden="true"></i>Included products</legend>
                <p class="text-muted">Select at least one product.</p>
                @foreach ($products as $product)
                    @php([$icon, $description] = $productDisplay[$product->code] ?? ['la-cube', ''])
                    <label class="plan-choice mb-1">
                        <input type="checkbox" name="products[]" value="{{ $product->id }}" @checked(in_array((int) $product->id, $selected, true))>
                        <i class="la {{ $icon }}" aria-hidden="true"></i>
                        <span><strong class="d-block">{{ $product->name }}{{ $product->active ? '' : ' (inactive)' }}</strong>{{ $product->description ?: $description }}</span>
                    </label>
                @endforeach
            </fieldset>

            <section class="plan-panel">
                <h4><i class="la la-credit-card mr-50" aria-hidden="true"></i>Pricing configuration</h4>
                <div class="d-flex justify-content-between text-muted mb-1"><span>Currency: GBP (£)</span><span>{{ ucfirst($cadence) }} billing</span></div>
                <p class="text-muted">Enter amounts in pounds. A blank field leaves that price unconfigured.</p>
                @foreach (['beta' => 'Beta pricing', 'standard' => 'Post-beta pricing'] as $phase => $heading)
                    <h5 class="mt-1">{{ $heading }}</h5>
                    <div class="plan-stack">
                        @foreach (['base' => "Base price / {$priceInterval}", 'unit' => "Additional Trade Unit / {$priceInterval}"] as $type => $label)
                            @php($key = $phase . '_' . $type)
                            <div>
                                <label for="{{ $key }}">{{ $label }} (£)</label>
                                    <input class="form-control" name="{{ $key }}" id="{{ $key }}" inputmode="decimal" maxlength="9"
                                        pattern="[0-9]{1,6}(\.[0-9]{1,2})?" value="{{ old($key, $prices[$key]) }}"
                                        placeholder="{{ $phase === 'standard' ? 'To be confirmed' : 'Unconfigured' }}">
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </section>

            <section class="plan-panel">
                <h4><i class="la la-building mr-50" aria-hidden="true"></i>Trial &amp; capacity</h4>
                <div class="plan-fields">
                    <div><label for="free_period_months">Free period (months)</label><input id="free_period_months" name="free_period_months" type="number" min="0" max="120" class="form-control" value="{{ old('free_period_months', $plan->free_period_months ?? 1) }}" required><small class="text-muted">Starts when the subscription is activated.</small></div>
                    @foreach (['Included Trade Units' => $plan->included_trade_units ?? 1] as $label => $value)
                        <label>{{ $label }}<input class="form-control" value="{{ $value }}" readonly></label>
                    @endforeach
                </div>
            </section>

            <section class="plan-panel">
                <h4><i class="la la-eye mr-50" aria-hidden="true"></i>Availability</h4>
                <div class="plan-fields">
                    @foreach (['active' => ['Status', 'Active', 'Inactive', 1], 'public' => ['Visibility', 'Public', 'Private', 0]] as $key => [$label, $yes, $no, $default])
                        <div><label for="{{ $key }}">{{ $label }}</label>
                            @if ($key === 'public' && $dailyTestPlan)<input type="hidden" name="public" value="0">@endif
                            <select id="{{ $key }}" name="{{ $key }}" class="form-control" @disabled($key === 'public' && $dailyTestPlan)>
                                <option value="1" @selected(!($key === 'public' && $dailyTestPlan) && (int) old($key, $plan->$key ?? $default) === 1)>{{ $yes }}</option>
                                <option value="0" @selected(($key === 'public' && $dailyTestPlan) || (int) old($key, $plan->$key ?? $default) === 0)>{{ $no }}</option>
                            </select>
                        </div>
                    @endforeach
                    <div><label for="display_order">Display order</label><input id="display_order" name="display_order" class="form-control" type="number" min="0" max="100000" value="{{ old('display_order', $plan->display_order ?? 0) }}" required><small class="text-muted">Lower numbers appear first.</small></div>
                </div>
            </section>
        </div>

        <aside class="plan-preview" aria-label="Plan preview">
            <section class="plan-panel">
                <h4><i class="la la-eye mr-50" aria-hidden="true"></i>Live plan preview</h4>
                <h3 id="preview-name">Untitled plan</h3>
                <p id="preview-description" class="text-muted" hidden></p>
                <p class="mb-50"><span id="preview-beta_base" class="plan-beta-price"></span> <small>/ {{ $priceInterval }} during beta</small></p>
                <p id="preview-trial" class="plan-trial"></p>
                <hr>
                <h6>Included products</h6>
                <ul id="preview-products" class="list-unstyled mb-0"></ul>
                <hr>
                <dl>
                    @foreach (array_slice($priceLabels, 1, null, true) as $key => $label)
                        <dt>{{ $label }}</dt><dd id="preview-{{ $key }}"></dd>
                    @endforeach
                    <dt>Included Trade Units</dt><dd>{{ $plan->included_trade_units ?? 1 }}</dd>
                    <dt>Availability</dt><dd id="preview-availability"></dd>
                </dl>
            </section>
            <section class="plan-panel">
                <h4>Included features</h4>
                <p id="feature-count" class="text-muted" role="status"></p>
                <div id="feature-groups"></div>
            </section>
        </aside>
    </div>
    <div class="plan-footer d-flex justify-content-end">
        <a class="btn btn-outline-secondary mr-1" href="{{ route('admin.packages') }}">Cancel</a>
        <button id="save-plan" class="btn btn-dark round" type="submit">{{ $plan->exists ? 'SAVE CHANGES' : 'ADD' }}</button>
    </div>
</form>
@endsection

@section('script')
<script>
(() => {
    const products = {{ \Illuminate\Support\Js::from($productData) }};
    const field = id => document.getElementById(id);
    const set = (id, value) => { field(id).textContent = value; };
    const form = field('plan-editor');
    const choices = [...form.querySelectorAll('[name="products[]"]')];
    let manualCode = field('code').readOnly || Boolean(field('code').value);
    let dirty = false;
    let saving = false;
    function preview() {
        set('preview-name', field('name').value.trim() || 'Untitled plan');
        const description = field('description').value.trim();
        set('preview-description', description);
        field('preview-description').hidden = !description;
        ['beta_base', 'beta_unit', 'standard_base', 'standard_unit'].forEach(key => {
            const raw = field(key).value;
            const amount = raw.match(/^(\d{1,6})(?:\.(\d{1,2}))?$/);
            set('preview-' + key, amount ? '£' + Number(amount[1]).toLocaleString('en-GB') + '.' + (amount[2] || '').padEnd(2, '0')
                : raw ? 'Invalid amount' : key.startsWith('standard') ? 'To be confirmed' : 'Unconfigured');
        });
        const months = Number(field('free_period_months').value);
        set('preview-trial', months ? months + (months === 1 ? ' month' : ' months') + ' free during beta' : 'No free period');
        set('preview-availability', ['active', 'public'].map(id => field(id).selectedOptions[0].textContent).join(' · '));
        const selected = choices.filter(choice => choice.checked).map(choice => products[choice.value]);
        field('preview-products').replaceChildren(...(selected.length ? selected.map(product => product.name) : ['None selected']).map(name => {
            const item = document.createElement('li');
            item.className = 'mb-50';
            item.textContent = selected.length ? '✓ ' + name : name;
            return item;
        }));
        const unique = new Set();
        field('feature-groups').replaceChildren(...selected.map(product => {
            const items = Object.entries(product.features);
            const group = document.createElement('div');
            const title = document.createElement('h6');
            title.textContent = product.name + ' (' + items.length + ')';
            const list = document.createElement('ul');
            for (const [id, name] of items) {
                unique.add(id);
                const item = document.createElement('li');
                item.textContent = name + ' ✓';
                list.append(item);
            }
            group.append(title, list);
            return group;
        }));
        set('feature-count', selected.length ? unique.size + ' unique active features' : 'Select products to preview their features.');
    }
    form.addEventListener('input', event => {
        dirty = true;
        if (event.target.id === 'code' && !field('code').readOnly) manualCode = Boolean(field('code').value);
        if (!manualCode && event.target.id === 'name') {
            field('code').value = field('name').value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
                .replace(/^[^a-z]+/, '').replace(/[^a-z0-9]+/g, '_').replace(/_$/, '').slice(0, 100);
        }
        preview();
    });
    form.addEventListener('submit', event => {
        if (saving || !choices.some(choice => choice.checked)) {
            event.preventDefault();
            if (!saving && choices[0]) {
                choices[0].setCustomValidity('Select at least one product.');
                choices[0].reportValidity();
                choices[0].setCustomValidity('');
            }
            return;
        }
        saving = true;
        field('save-plan').disabled = true;
        set('save-plan', 'Saving…');
    });
    window.addEventListener('beforeunload', event => {
        if (dirty && !saving) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
    preview();
})();
</script>
@endsection
