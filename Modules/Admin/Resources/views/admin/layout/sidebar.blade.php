<!-- BEGIN: Main Menu-->

<div class="main-menu menu-fixed menu-light menu-accordion    menu-shadow " data-scroll-to-active="true">
    <div class="main-menu-content">
        <ul class="navigation navigation-main" id="main-menu-navigation" data-menu="menu-navigation">
            
            @php
            
            $permissions=[];
            
            if(count(auth()->user()['roles'])>0){
            $permissions=auth()->user()['roles']['0']['permissions'];
            
            }
            
            @endphp
          



            <li class="{{ (request()->route()->uri == 'admin/dashboard') ? 'active' : '' }} nav-item"><a href="{{route('admin.dashboard')}}" style="padding-left: 28px "><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Dashboard">Dashboard</span></a></li>
             @if(
                auth()->user()->can('Admin User') ||
                auth()->user()->can('Admin User Group')
            )
            <li class=" navigation-header" style="padding-top: 1px;padding-left: 29px;"><span>Directory</span></li>
             @if(
                auth()->user()->can('Admin User') 
            )
            <li class="{{ str_contains(request()->route()->uri, 'admin/users') ==true ? 'actives' : '' }} nav-item"><a href="{{route('admin.users')}}" style=""><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Users">Users</span></a></li>
            @endif
             @if(
                
                auth()->user()->can('Admin User Group')
            )
            <li class="{{ str_contains(request()->route()->uri, 'admin/user/group') ==true ? 'actives' : '' }} nav-item"><a href="{{route('admin.user.group')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="User Group">User Group</span></a></li>
            @endif
            @endif
           
           @if(
    auth()->user()->can('Prospects') ||
    auth()->user()->can('Interests') ||
    auth()->user()->can('Applications') ||
    auth()->user()->can('Registered')
)
 <li class=" navigation-header" style="padding-top: 1px;padding-left: 29px;"><span>Business</span></li>
            <li class=" navigation-header has-sub open" style="padding-top: 1px;padding-left: 47px;"><span>Registrations</span>
                <ul class="menu-content" style="padding-top: 6px ">

                  @if(auth()->user()->can('Prospects')) 
                  <li class="{{str_contains(request()->route()->uri, 'admin/registration/prospects') ==true  ? 'active' : '' }} nav-item"><a href="{{route('admin.prospects')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Prospects">Prospects</span></a></li>
                  @endif
                   @if(auth()->user()->can('Interests')) 
                    <li class="{{ str_contains(request()->route()->uri, 'admin/registration/interests') ==true  ? 'active' : '' }} nav-item"><a href="{{route('admin.interests')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Interests">Interests</span></a></li>
                    @endif
                    @if(auth()->user()->can('Applications')) 
                    <li class="{{ str_contains(request()->route()->uri, 'admin/registration/application') ==true  ? 'active' : '' }} nav-item"><a href="{{route('admin.application')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Applications">Applications</span></a></li>
                    @endif
                    @if(auth()->user()->can('Registered')) 
                    <li class="{{ str_contains(request()->route()->uri, 'admin/registration/register') ==true  ? 'active' : '' }} nav-item"><a href="{{route('admin.register')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Registered">Registered</span></a></li>
                
                @endif
                </ul>
            </li>
            @endif
            {{-- <li class=" navigation-header has-sub open" style="padding-top: 1px;padding-left: 47px;"><span>Products</span>
                <ul class="menu-content" style="padding-top: 6px ">

                    <li class=" nav-item"><a href=""><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Business Manager">Business Manager</span></a></li>
                    <li class=" nav-item"><a href=""><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Service Provider">Service Provider</span></a></li>

                </ul>
            </li> --}}
            @if(
                auth()->user()->can('Subscriptions') ||
                auth()->user()->can('Finance Overview') ||
                auth()->user()->can('Commercial Invoices') ||
                auth()->user()->can('Payments') ||
                auth()->user()->can('Statements') ||
                auth()->user()->can('Adjustment Request') ||
                auth()->user()->can('Adjustment Approve') ||
                auth()->user()->can('Credit Notes') ||
                auth()->user()->can('Debit Notes') ||
                auth()->user()->can('Refunds') ||
                auth()->user()->can('VAT Configuration') ||
                auth()->user()->can('Reconciliation')
            )
            <li class=" navigation-header has-sub open" style="padding-top: 1px;padding-left: 47px;"><span>Billing</span>
                <ul class="menu-content" style="padding-top: 6px ">
                    @if(auth()->user()->can('Subscriptions'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/subscribers') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.subscribers') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Subscriptions">Subscriptions</span></a></li>
                    @endif
                    @if(auth()->user()->can('Finance Overview'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/overview') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.overview') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Billing overview">Billing overview</span></a></li>
                    @endif
                    @if(auth()->user()->can('Commercial Invoices'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/invoices') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.invoices.index') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Finance invoices">Invoices (VAT)</span></a></li>
                    @endif
                    @if(auth()->user()->can('Payments'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/payments') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.payments.index') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Finance payments">Payments (VAT)</span></a></li>
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/hub-fees') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.hub-fees.index') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Hub fees">Hub fees &amp; settlements</span></a></li>
                    @endif
                    @if(auth()->user()->can('Statements'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/statements') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.statements.index') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Statements">Statements</span></a></li>
                    @endif
                    {{-- Hidden on admin panel: Adjustments and Reconciliation --}}
                    @if(auth()->user()->can('VAT Configuration'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/vat') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.vat-reports') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="VAT reports">VAT reports</span></a></li>
                    @endif
                    @if(auth()->user()->can('VAT Configuration'))
                    <li class="{{ str_contains(request()->route()->uri, 'admin/finance/settings') == true ? 'active' : '' }} nav-item"><a href="{{ route('admin.finance.settings') }}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Billing settings">Billing &amp; tax settings</span></a></li>
                    @endif
                </ul>
            </li>
            @endif
             @if(
                auth()->user()->can('Subscriptions User') ||
                auth()->user()->can('Invoice User') ||
                auth()->user()->can('Payments User') ||
                auth()->user()->can('Hub User')
            )
            <li class=" navigation-header" style="padding-top: 1px;padding-left: 29px;"><span>Consumers</span></li>
             @if(auth()->user()->can('Hub User')) 
            <li class=" navigation-header has-sub open" style="padding-top: 1px;padding-left: 47px;"><span>Registrations</span>
                <ul class="menu-content" style="padding-top: 6px ">

                    <li class="{{str_contains(request()->route()->uri, 'admin/hub/users') ==true ? 'active' : '' }} nav-item"><a href="{{route('admin.hub.users')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Hub Users">Hub Users</span></a></li>


                </ul>
            </li>
            @endif
             @if(
                auth()->user()->can('Subscriptions User') ||
                auth()->user()->can('Invoice User') ||
                auth()->user()->can('Payments User')
            )
            <li class=" navigation-header has-sub open" style="padding-top: 1px;padding-left: 47px;"><span>Billing</span>
                <ul class="menu-content" style="padding-top: 6px ">
                    
                     @if(auth()->user()->can('Subscriptions User')) 


                    <li class=" nav-item"><a href=""><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Subscriptions">Subscriptions</span></a></li>
                    @endif
                     @if(auth()->user()->can('Invoice User')) 
                    <li class=" nav-item"><a href=""><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Invoices">Invoices</span></a></li>
                    @endif
                     @if(auth()->user()->can('Payments User')) 
                    <li class=" nav-item"><a href=""><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Payments">Payments</span></a></li>
                    @endif


                </ul>
            </li>
            @endif
            @endif
            @if(
                auth()->user()->can('Plans') ||
                auth()->user()->can('Products') ||
                auth()->user()->can('Reference Data')
            )
            <li class=" navigation-header" style="padding-top: 1px;padding-left: 29px;"><span>Product settings</span></li>
             @if(auth()->user()->can('Plans')) 
            <li class="{{ (str_contains(request()->route()->uri, 'admin/packages') ==true && !str_contains(request()->route()->uri, 'admin/packages/founding-50') && !str_contains(request()->route()->uri, 'admin/packages/promotions')) ? 'actives' : '' }} nav-item"><a href="{{route('admin.packages')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Plan">Plan</span></a></li>
            <li class="{{str_contains(request()->route()->uri, 'admin/packages/founding-50') ==true ? 'actives' : '' }} nav-item"><a href="{{route('admin.founding50.show')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Founding">Founding</span></a></li>
            <li class="{{str_contains(request()->route()->uri, 'admin/packages/promotions') ==true ? 'actives' : '' }} nav-item"><a href="{{route('admin.promotions.index')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Promotional discounts">Promotional discounts</span></a></li>
            @endif
             @if(auth()->user()->can('Products')) 
            <li class="{{str_contains(request()->route()->uri, 'admin/product') ==true ? 'actives' : '' }} nav-item"><a href="{{route('admin.products')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Products">Products</span></a></li>
            @endif
             @if(auth()->user()->can('Reference Data')) 
            <li class="{{str_contains(request()->route()->uri, 'admin/reference/data') ==true ? 'actives' : '' }} nav-item"><a href="{{route('admin.ref.data')}}"><i class="la la-home d-none"></i><span class="menu-title" data-i18n="Reference Data">Reference Data</span></a>
            </li>
            @endif
            @endif


            {{-- <li class="{{ (request()->route()->uri == 'admin/dashboard') ? 'active' : '' }} nav-item"><a href="{{route('admin.dashboard')}}"><span class="menu-title" data-i18n="Dashboard">Dashboard</span></a></li> --}}

           {{-- <li class="{{ (request()->route()->uri == 'admin/packages') ? 'open active' : '' }} nav-item"><a href="{{route('admin.packages')}}"><i class="la la-money"></i><span class="menu-title" data-i18n="Packages">Packages</span></a></li>

            <li class="{{ (request()->route()->uri == 'admin/vender') ? 'open active' : '' }} nav-item"><a href="{{route('admin.vender')}}"><i class="la la-group"></i><span class="menu-title" data-i18n="Subscribers">New Vender</span></a></li>
            <li class="{{ (request()->route()->uri == 'admin/subscribers') ? 'open active' : '' }} nav-item"><a href="{{route('admin.subscribers')}}"><i class="la la-group"></i><span class="menu-title" data-i18n="Subscribers">Subscribers</span></a></li>

            <li class="{{ (request()->route()->uri == 'admin/jobs') ? 'open active' : '' }} nav-item"><a href="{{route('admin.jobs')}}"><i class="la la-briefcase"></i><span class="menu-title" data-i18n="Subscribers">Jobs</span></a></li>

            <li class="{{ (request()->route()->uri == 'admin/job_type') ? 'open active' : '' }} nav-item"><a href="{{route('admin.job.type')}}"><i class="la la-newspaper-o"></i><span class="menu-title" data-i18n="Subscribers">Job Type</span></a></li>

            <li class="{{ (request()->route()->uri == 'admin/job_price_type') ? 'open active' : '' }} nav-item"><a href="{{route('admin.job.price')}}"><i class="la la-question-circle"></i><span class="menu-title" data-i18n="Subscribers">Job Price Type</span></a></li>

            <li class="{{ (request()->route()->uri == 'admin/users') ? 'open active' : '' }} nav-item"><a href="{{route('admin.users')}}"><i class="la la-user"></i><span class="menu-title" data-i18n="Users">Users/Clients</span></a></li>

            <li class="{{ (request()->route()->uri == 'admin/services') ? 'open active' : '' }} nav-item"><a href="{{route('admin.services')}}"><i class="la la-server"></i><span class="menu-title" data-i18n="Services">Services</span></a></li>



            <li class="nav-item has-sub"><a href="#"><i class="la la-car"></i><span class="menu-title" data-i18n="Maps">Car</span></a>
                <ul class="menu-content">
                   <li class="{{ (request()->route()->uri == 'admin/makers') ? 'open active' : '' }} nav-item">
                    <a class="menu-item"  href="{{route('admin.makers')}}">Car  Makers </span></a>
                   </li>
                   <li class="{{ (request()->route()->uri == 'admin/models') ? 'open active' : '' }} nav-item">
                    <a class="menu-item"  href="{{route('admin.models')}}">Car  Model </span></a>
                   </li>



                </ul>
            </li>
            <li class="{{ (request()->route()->uri == 'admin/withdraw_requests') ? 'open active' : '' }} nav-item"><a
                    href="{{route('admin.withdraws')}}"><i class="la la-money"></i><span class="menu-title"
                        data-i18n="Services">Withdraw Request</span></a></li>

            <li class="nav-item has-sub"><a href="#"><i class="la la-cogs"></i><span class="menu-title" data-i18n="Maps">Settings</span></a>
                <ul class="menu-content">
                    <li class="{{ (request()->route()->uri == 'admin/settings/admin/profile') ? 'is-shown active' : '' }}">
                        <a class="menu-item" href="{{route('admin.warranty.job')}}"><i></i><span data-i18n="Leaflet Maps">Warrenty Job</span></a>
                    </li>
                    <li class="{{ (request()->route()->uri == 'admin/settings/admin/profile') ? 'is-shown active' : '' }}">
                        <a class="menu-item" href="{{route('admin.vehicle.specialist')}}"><i></i><span data-i18n="Leaflet Maps">Vehicle Specialist</span></a>
                    </li>
                    <li class="{{ (request()->route()->uri == 'admin/settings/admin/profile') ? 'is-shown active' : '' }}">
                        <a class="menu-item" href="{{route('admin.accreditation')}}"><i></i><span data-i18n="Leaflet Maps">Accreditation</span></a>
                    </li>
                    <li class="{{ (request()->route()->uri == 'admin/settings/admin/profile') ? 'is-shown active' : '' }}">
                        <a class="menu-item" href="{{route('admin.settings')}}"><i></i><span data-i18n="Leaflet Maps">Site
                                Configuration</span></a>
                    </li>
                    <li class="{{ (request()->route()->uri == 'admin/settings/admin/profile') ? 'is-shown active' : '' }}">
                        <a class="menu-item" href="{{route('admin.profile')}}"><i></i><span data-i18n="Leaflet Maps">Profile</span></a>
                    </li>

                    <li>
                        <a class="menu-item" href="{{route('admin.logout')}}"><i></i><span data-i18n="Leaflet Maps">Logout</span></a>
                    </li>
                </ul>
            </li> --}}

        </ul>
    </div>
</div>

<!-- END: Main Menu-->
