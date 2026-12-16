<?php

use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\EmailController;
use Modules\Vender\Http\Controllers\JobController;
use Modules\Vender\Http\Controllers\SiteController;
use Modules\Vender\Http\Controllers\TeamController;
use Modules\Vender\Http\Controllers\UserController;
use Modules\Vender\Http\Controllers\ClientController;
use Modules\Vender\Http\Controllers\QuotesController;
use Modules\Vender\Http\Controllers\VenderController;
use Modules\Vender\Http\Controllers\AppDataController;
use Modules\Vender\Http\Controllers\BookingController;
use Modules\Vender\Http\Controllers\EarningController;
use Modules\Vender\Http\Controllers\InvoiceController;
use Modules\Vender\Http\Controllers\SettingController;
use Modules\Vender\Http\Controllers\BusinessController;
use Modules\Vender\Http\Controllers\UserGroupController;
use Modules\Vender\Http\Controllers\MainContactController;
use Modules\Vender\Http\Controllers\TradingUnitController;
use Modules\Vender\Http\Controllers\QuickProductController;
use Modules\Vender\Http\Controllers\SubscriptionController;
use Modules\Vender\Http\Controllers\ServiceProviderController;
use Modules\Vender\Http\Controllers\ServiceProviderGroupController;
use Modules\Vender\Http\Controllers\ServiceProviderHubSettingController;
use Modules\Vender\Http\Controllers\WorkStreamController;

Route::get('payment-link/complete', [InvoiceController::class, 'completePaymentLink'])->name('vender.invoice.payment-link.complete');
Route::get('payment-link/cancel', [InvoiceController::class, 'cancelPaymentLink'])->name('vender.invoice.payment-link.cancel');

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// routes under the writer



Route::name('vender.')->middleware(['auth:web', \App\Http\Middleware\RequireCommercialActivation::class])->group(function () {

    Route::get('vender', [VenderController::class, 'index'])->name('index');
    Route::get('vender/agreements', [VenderController::class, 'agreements'])->name('agreements');
    Route::post('vender/agreements', [VenderController::class, 'agreementSubmit'])->name('agreements.submit');

    // Business Route

    Route::get('vender/business/detail', [BusinessController::class, 'businessDetail'])->name('business.detail');
    Route::get('vender/business/information', [BusinessController::class, 'businessInformation'])->name('business.information');
    Route::get('vender/business/information', [BusinessController::class, 'businessInformation'])->name('business.information');
    Route::get('vender/business/information/update', [BusinessController::class, 'businessInformationEdit'])->name('business.information.edit');
    Route::post('vender/business/information/update', [BusinessController::class, 'businessInformationUpdate'])->name('business.information.update');
    Route::get('vender/business/vat', [BusinessController::class, 'businessVAT'])->name('business.vat');
    Route::get('vender/business/vat/update', [BusinessController::class, 'businessVATedit'])->name('business.vat.edit');
    Route::post('vender/business/vat/update', [BusinessController::class, 'businessVATupdate'])->name('business.vat.update');

    Route::get('vender/main/contact', [MainContactController::class, 'mainContact'])->name('main.contact');
    Route::get('vender/main/contact/view/{id}', [MainContactController::class, 'mainContactView'])->name('main.contact.view');
    Route::get('vender/main/contact/edit/{id}', [MainContactController::class, 'mainContactEdit'])->name('main.contact.edit');
    Route::get('vender/main/contact/cancel/verify/{id}', [MainContactController::class, 'mainContactVerify'])->name('main.contact.verify');
    Route::get('vender/main/contact/add', [MainContactController::class, 'addMainContact'])->name('main.contact.add');
    Route::post('vender/main/contact/store', [MainContactController::class, 'storeMainContact'])->name('main.contact.store');
    Route::post('vender/main/contact/update', [MainContactController::class, 'updateMainContact'])->name('main.contact.update');

    Route::get('vender/trading/name', [TradingUnitController::class, 'tradingName'])->name('trading.name');
    Route::get('vender/trading/name/view/{id}', [TradingUnitController::class, 'tradingNameView'])->name('trading.name.view');
    Route::get('vender/trading/name/edit/{id}', [TradingUnitController::class, 'tradingNameEdit'])->name('trading.name.edit');
    Route::get('vender/trading/name/add', [TradingUnitController::class, 'addTradingName'])->name('trading.name.add');
    Route::post('vender/trading/name/store', [TradingUnitController::class, 'storeTradingName'])->name('trading.name.store');
    Route::post('vender/trading/name/update', [TradingUnitController::class, 'updateTradingName'])->name('trading.name.update');

    Route::get('vender/sites', [SiteController::class, 'site'])->name('site');
    Route::get('vender/sites/view/{id}', [SiteController::class, 'SiteView'])->name('site.view');
    Route::get('vender/sites/edit/{id}', [SiteController::class, 'SiteEdit'])->name('site.edit');
    Route::get('vender/sites/add', [SiteController::class, 'addSite'])->name('site.add');
    Route::post('vender/sites/store', [SiteController::class, 'storeSite'])->name('site.store');
    Route::post('vender/sites/update', [SiteController::class, 'updateSite'])->name('site.update');

    Route::get('vender/banks', [BankAccountController::class, 'bank'])->name('bank');
    Route::get('vender/banks/view/{id}', [BankAccountController::class, 'bankView'])->name('bank.view');
    Route::get('vender/banks/edit/{id}', [BankAccountController::class, 'bankEdit'])->name('bank.edit');
    Route::get('vender/banks/add', [BankAccountController::class, 'addbank'])->name('bank.add');
    Route::post('vender/banks/store', [BankAccountController::class, 'storebank'])->name('bank.store');
    Route::post('vender/banks/update', [BankAccountController::class, 'updatebank'])->name('bank.update');
    Route::get('vender/bank/cancel/verify/{id}', [BankAccountController::class, 'mainBankVerify'])->name('main.bank.verify');

    Route::get('vender/payout/account', [BankAccountController::class, 'payout'])->name('payout');
    Route::get('vender/payout/account/edit', [BankAccountController::class, 'editPayout'])->name('payout.edit');
    Route::post('vender/payout/account/save', [BankAccountController::class, 'savePayout'])->name('payout.save');
    Route::get('vender/verification', [BusinessController::class, 'verfication'])->name('verification');

    Route::get('vender/email/address', [EmailController::class, 'Mail'])->name('mail');
    Route::get('vender/email/address/view/{id}', [EmailController::class, 'MailView'])->name('mail.view');
    Route::get('vender/email/address/edit/{id}', [EmailController::class, 'MailEdit'])->name('mail.edit');
    Route::get('vender/email/address/add', [EmailController::class, 'addMail'])->name('mail.add');
    Route::post('vender/email/address/store', [EmailController::class, 'storeMail'])->name('mail.store');
    Route::post('vender/email/address/update', [EmailController::class, 'updateMail'])->name('mail.update');

    Route::get('vender/user', [UserController::class, 'user'])->name('user');
    Route::get('vender/user/view/{id}', [UserController::class, 'userView'])->name('user.view');
    Route::get('vender/user/information/{id}', [UserController::class, 'userInformation'])->name('user.information');
    Route::get('vender/user/edit/{id}', [UserController::class, 'userEdit'])->name('user.edit');
    Route::get('vender/user/add', [UserController::class, 'addUser'])->name('user.add');
    Route::post('vender/user/store', [UserController::class, 'storeUser'])->name('user.store');
    Route::post('vender/user/update', [UserController::class, 'updateUser'])->name('user.update');
    Route::post('vender/password/update', [UserController::class, 'passwordChange'])->name('user.password.update');
    Route::get('vender/user/password/{id}', [UserController::class, 'userPassword'])->name('user.password');

    Route::get('vender/suspend/user/{id}', [UserController::class, 'userSuspend'])->name('user.suspend');
    Route::get('vender/active/user/{id}', [UserController::class, 'userActive'])->name('user.active');
    Route::get('vender/inactive/user/{id}', [UserController::class, 'userInActive'])->name('user.in.active');


    Route::get('vender/user/app/{id}', [UserController::class, 'userApp'])->name('user.app');
    Route::get('vender/app/view/{id}', [UserController::class, 'userAppView'])->name('user.app.view');
    Route::get('vender/app/edit/{id}', [UserController::class, 'userAppEdit'])->name('user.app.edit');
    Route::post('vender/app/update', [UserController::class, 'userAppUpdate'])->name('user.app.update');

    Route::get('vender/app/settings', [UserGroupController::class, 'appSetting'])->name('app.setting');
    Route::get('vender/user/group', [UserGroupController::class, 'userGroup'])->name('user.group');
    Route::get('vender/user/group/view/{id}', [UserGroupController::class, 'userGroupView'])->name('user.group.view');
    Route::get('vender/user/group/edit/{id}', [UserGroupController::class, 'userGroupEdit'])->name('user.group.edit');
    Route::get('vender/user/group/add', [UserGroupController::class, 'addUserGroup'])->name('user.group.add');
    Route::post('vender/user/group/store', [UserGroupController::class, 'storeUserGroup'])->name('user.group.store');
    Route::post('vender/user/group/update', [UserGroupController::class, 'updateUserGroup'])->name('user.group.update');


    Route::get('vender/service/provider', [ServiceProviderController::class, 'serviceProvider'])->name('service.provider');
    Route::get('vender/service/provider/app/data', [ServiceProviderController::class, 'appData'])->name('service.provider.app.data');

    Route::get('vender/service/provider/trading/unit', [ServiceProviderController::class, 'tradingUnit'])->name('service.provider.trading.unit');
    Route::get('vender/service/provider/trading/unit/add', [ServiceProviderController::class, 'tradingUnitAdd'])->name('service.provider.trading.unit.add');
    Route::get('vender/service/provider/trading/unit/edit/{id}', [ServiceProviderController::class, 'tradingUnitEdit'])->name('service.provider.trading.unit.edit');
    Route::post('vender/service/provider/trading/unit/store', [ServiceProviderController::class, 'tradingUnitStore'])->name('service.provider.trading.unit.store');
    Route::post('vender/service/provider/trading/unit/update', [ServiceProviderController::class, 'tradingUnitUpdate'])->name('service.provider.trading.unit.update');
    Route::get('vender/service/provider/trading/unit/view/{id}', [ServiceProviderController::class, 'tradingUnitView'])->name('service.provider.trading.unit.view');

    Route::get('vender/service/provider/trading/unit/booking/setting/{id}', [ServiceProviderController::class, 'bookingSetting'])->name('service.provider.trading.unit.booking.setting');
    Route::post('vender/service/provider/trading/unit/booking/setting', [ServiceProviderController::class, 'bookingSettingSubmit'])->name('service.provider.trading.unit.booking.setting.submit');

    Route::get('vender/service/provider/trading/unit/invoice/sample/{id}', [ServiceProviderController::class, 'invoiceSample'])->name('service.provider.trading.unit.invoice.sample');
    Route::get('vender/service/provider/trading/unit/invoice/setting/{id}', [ServiceProviderController::class, 'invoiceSetting'])->name('service.provider.trading.unit.invoice.setting');
    Route::post('vender/service/provider/trading/unit/invoice/setting', [ServiceProviderController::class, 'invoiceSettingSubmit'])->name('service.provider.trading.unit.invoice.setting.submit');

    Route::get('vender/service/provider/trading/unit/vat/setting/{id}', [ServiceProviderController::class, 'vatSetting'])->name('service.provider.trading.unit.vat.setting');
    Route::post('vender/service/provider/trading/unit/vat/setting', [ServiceProviderController::class, 'vatSettingSubmit'])->name('service.provider.trading.unit.vat.setting.submit');

    Route::get('vender/service/provider/trading/unit/active/{id}', [ServiceProviderController::class, 'tradingUnitActive'])->name('service.provider.trading.unit.active');
    Route::get('vender/service/provider/trading/unit/in/active/{id}', [ServiceProviderController::class, 'tradingUnitInActive'])->name('service.provider.trading.unit.in.active');

    Route::get('vender/service/provider/trading/unit/online/{id}', [ServiceProviderController::class, 'tradingUnitOnLine'])->name('service.provider.trading.unit.Online');
    Route::get('vender/service/provider/trading/unit/offline/{id}', [ServiceProviderController::class, 'tradingUnitOffLine'])->name('service.provider.trading.unit.offline');

    Route::get('vender/service/provider/trading/unit/app/setting/{id}', [ServiceProviderController::class, 'appSetting'])->name('service.provider.trading.unit.app.setting');
    Route::get('vender/service/provider/trading/unit/app/data/{id}', [ServiceProviderController::class, 'appTradingData'])->name('service.provider.trading.unit.app.data');
    Route::get('vender/service/provider/trading/unit/hub/setting/{id}', [ServiceProviderController::class, 'hubSetting'])->name('service.provider.trading.unit.hub.setting');

    Route::get('vender/service/provider/trading/unit/add/work/stream/{id}', [WorkStreamController::class, 'add'])->name('service.provider.trading.unit.add.work.stream');
    Route::post('vender/service/provider/trading/unit/add/work/stream', [WorkStreamController::class, 'submit'])->name('service.provider.trading.unit.add.work.stream.submit');
    Route::post('vender/service/provider/trading/unit/update/work/stream', [WorkStreamController::class, 'update'])->name('service.provider.trading.unit.update.work.stream.submit');

    Route::get('vender/service/provider/trading/unit/edit/work/stream/{id}/{trading_id}', [WorkStreamController::class, 'editWorkStream'])->name('service.provider.trading.unit.edit.work.stream');
    Route::get('vender/service/provider/trading/unit/view/work/stream/{id}/{trading_id}', [WorkStreamController::class, 'viewWorkStream'])->name('service.provider.trading.unit.view.work.stream');


    Route::get('vender/service/provider/trading/unit/hub/setting/online/status/{id}', [ServiceProviderHubSettingController::class, 'onlineStatus'])->name('service.provider.trading.unit.hub.setting.online.status');
    Route::post('vender/service/provider/trading/unit/hub/setting/online/status', [ServiceProviderHubSettingController::class, 'onlineStatusSubmit'])->name('service.provider.trading.unit.hub.setting.online.status.submit');
    Route::get('vender/service/provider/trading/unit/hub/setting/edit/opening/hour/{id}', [ServiceProviderHubSettingController::class, 'openingHour'])->name('service.provider.trading.unit.hub.setting.opening.hour');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/opening/hour', [ServiceProviderHubSettingController::class, 'openingHourSubmit'])->name('service.provider.trading.unit.hub.setting.opening.hour.submit');

    Route::get('vender/service/provider/trading/unit/hub/setting/edit/social/media/{id}', [ServiceProviderHubSettingController::class, 'socialMedia'])->name('service.provider.trading.unit.hub.setting.social.media');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/social/media', [ServiceProviderHubSettingController::class, 'socialMediaSubmit'])->name('service.provider.trading.unit.hub.setting.social.media.submit');

    Route::get('vender/service/provider/trading/unit/hub/setting/edit/job/types/{id}', [ServiceProviderHubSettingController::class, 'jobTypes'])->name('service.provider.trading.unit.hub.setting.job.type');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/job/types', [ServiceProviderHubSettingController::class, 'jobTypesSubmit'])->name('service.provider.trading.unit.hub.setting.job.type.submit');

    Route::get('vender/service/provider/trading/unit/hub/setting/edit/warranty/job/{id}', [ServiceProviderHubSettingController::class, 'warrantyJob'])->name('service.provider.trading.unit.hub.setting.warranty.job');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/warranty/job', [ServiceProviderHubSettingController::class, 'warrantyJobSubmit'])->name('service.provider.trading.unit.hub.setting.warranty.job.submit');

    Route::get('vender/service/provider/trading/unit/hub/setting/edit/vehicle/specialist/{id}', [ServiceProviderHubSettingController::class, 'vehicleSpecialist'])->name('service.provider.trading.unit.hub.setting.vehicle.specialist');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/vehicle/specialist', [ServiceProviderHubSettingController::class, 'vehicleSpecialistSubmit'])->name('service.provider.trading.unit.hub.setting.vehicle.specialist.submit');

    Route::get('vender/service/provider/trading/unit/hub/setting/edit/accreditation/{id}', [ServiceProviderHubSettingController::class, 'accreditation'])->name('service.provider.trading.unit.hub.setting.accreditation');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/accreditation', [ServiceProviderHubSettingController::class, 'accreditationSubmit'])->name('service.provider.trading.unit.hub.setting.accreditation.submit');

    Route::get('vender/service/provider/trading/unit/hub/setting/edit/payment/method/{id}', [ServiceProviderHubSettingController::class, 'paymentMethod'])->name('service.provider.trading.unit.hub.setting.payment.method');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/payment/method', [ServiceProviderHubSettingController::class, 'paymentMethodSubmit'])->name('service.provider.trading.unit.hub.setting.payment.method.submit');
    Route::get('vender/service/provider/trading/unit/hub/setting/edit/add/product/offer/{id}', [ServiceProviderHubSettingController::class, 'productOffer'])->name('service.provider.trading.unit.hub.setting.product.offer');
    Route::get('vender/service/provider/trading/unit/hub/setting/edit/edit/product/offer/{id}/{trading_id}', [ServiceProviderHubSettingController::class, 'editProductOffer'])->name('service.provider.trading.unit.hub.setting.edit.product.offer');
    Route::get('vender/service/provider/trading/unit/hub/setting/edit/view/product/offer/{id}/{trading_id}', [ServiceProviderHubSettingController::class, 'viewProductOffer'])->name('service.provider.trading.unit.hub.setting.view.product.offer');
    Route::delete('vender/service/provider/trading/unit/hub/setting/product/offer/delete/{id}/{trading_id}', [ServiceProviderHubSettingController::class, 'deleteProductOffer'])->name('service.provider.trading.unit.hub.setting.delete.product.offer');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/add/product/offer', [ServiceProviderHubSettingController::class, 'addProductOffer'])->name('service.provider.trading.unit.hub.setting.product.offer.submit');
    Route::post('vender/service/provider/trading/unit/hub/setting/edit/update/product/offer', [ServiceProviderHubSettingController::class, 'updateProductOffer'])->name('service.provider.trading.unit.hub.setting.product.offer.update');

    Route::get('vender/service/provider/trading/unit/app/data/contact/{id}', [ServiceProviderController::class, 'contact'])->name('service.provider.trading.unit.app.data.contact');
    Route::get('vender/service/provider/trading/unit/app/data/contact_detail/{id}', [ServiceProviderController::class, 'contactDetail'])->name('service.provider.trading.unit.app.data.contact.detail');
    Route::get('vender/service/provider/trading/unit/app/data/vehicle/{id}', [ServiceProviderController::class, 'vehicle'])->name('service.provider.trading.unit.app.data.vehicle');
    Route::get('vender/service/provider/trading/unit/app/data/vehicle_detail/{id}', [ServiceProviderController::class, 'vehicleDetail'])->name('service.provider.trading.unit.app.data.vehicle.detail');
    Route::get('vender/service/provider/trading/unit/app/data/quotes/{id}', [ServiceProviderController::class, 'quotes'])->name('service.provider.trading.unit.app.data.quotes');
    Route::get('vender/service/provider/trading/unit/app/data/quote_detail/{id}', [ServiceProviderController::class, 'quoteDetail'])->name('service.provider.trading.unit.app.data.quote.detail');
    Route::get('vender/service/provider/trading/unit/app/data/booking/{id}', [ServiceProviderController::class, 'booking'])->name('service.provider.trading.unit.app.data.booking');
    Route::get('vender/service/provider/trading/unit/app/data/booking_detail/{id}', [ServiceProviderController::class, 'bookingDetail'])->name('service.provider.trading.unit.app.data.booking.detail');
    Route::get('vender/service/provider/trading/unit/app/data/jobs/{id}', [ServiceProviderController::class, 'jobs'])->name('service.provider.trading.unit.app.data.jobs');
    Route::get('vender/service/provider/trading/unit/app/data/job_detail/{id}', [ServiceProviderController::class, 'jobDetail'])->name('service.provider.trading.unit.app.data.job.detail');
    Route::get('vender/service/provider/trading/unit/app/data/invoices/{id}', [ServiceProviderController::class, 'invoices'])->name('service.provider.trading.unit.app.data.invoices');
    Route::get('vender/service/provider/trading/unit/app/data/invoice_detail/{id}', [ServiceProviderController::class, 'invoiceDetail'])->name('service.provider.trading.unit.app.data.invoice.detail');
    Route::get('vender/service/provider/trading/unit/app/data/payment_detail/{id}', [ServiceProviderController::class, 'paymentDetail'])->name('service.provider.trading.unit.app.data.payment.detail');
    Route::get('vender/service/provider/trading/unit/app/data/payments/{id}', [ServiceProviderController::class, 'payments'])->name('service.provider.trading.unit.app.data.payments');

    Route::get('vender/service/provider/app/settings', [ServiceProviderGroupController::class, 'appSetting'])->name('service.provider.app.setting');
    Route::get('vender/service/provider/user/group', [ServiceProviderGroupController::class, 'userGroup'])->name('service.provider.user.group');
    Route::get('vender/service/provider/user/group/view/{id}', [ServiceProviderGroupController::class, 'userGroupView'])->name('service.provider.user.group.view');
    Route::get('vender/service/provider/user/group/edit/{id}', [ServiceProviderGroupController::class, 'userGroupEdit'])->name('service.provider.user.group.edit');
    Route::get('vender/service/provider/user/group/add', [ServiceProviderGroupController::class, 'addUserGroup'])->name('service.provider.user.group.add');
    Route::post('vender/service/provider/user/group/store', [ServiceProviderGroupController::class, 'storeUserGroup'])->name('service.provider.user.group.store');
    Route::post('vender/service/provider/user/group/update', [ServiceProviderGroupController::class, 'updateUserGroup'])->name('service.provider.user.group.update');

    Route::get('vender/service/provider/app/data/contact', [AppDataController::class, 'contact'])->name('service.provider.app.data.contact');
    Route::get('vender/service/provider/app/data/vehicle', [AppDataController::class, 'vehicle'])->name('service.provider.app.data.vehicle');
    Route::get('vender/service/provider/app/data/quotes', [AppDataController::class, 'quotes'])->name('service.provider.app.data.quotes');
    Route::get('vender/service/provider/app/data/booking', [AppDataController::class, 'booking'])->name('service.provider.app.data.booking');
    Route::get('vender/service/provider/app/data/jobs', [AppDataController::class, 'jobs'])->name('service.provider.app.data.jobs');
    Route::get('vender/service/provider/app/data/invoices', [AppDataController::class, 'invoices'])->name('service.provider.app.data.invoices');
    Route::get('vender/service/provider/app/data/payments', [AppDataController::class, 'payments'])->name('service.provider.app.data.payments');

    Route::get('vender/package', [VenderController::class, 'package'])->name('package.index');
    Route::get('vender/checkout/{id?}', [VenderController::class, 'viewPackage'])->name('package.checkout');
    Route::post('vender/checkout/submit', [VenderController::class, 'checkoutSubmit'])->name('package.checkout.submit');
    /* Team */
    Route::get('vender/team', [TeamController::class, 'index'])->name('team');
    Route::get('vender/team/add', [TeamController::class, 'add'])->name('team.add');
    Route::post('vender/team/save', [TeamController::class, 'store'])->name('team.store');
    Route::post('vender/search/team', [TeamController::class, 'search'])->name('team.search');
    Route::post('vender/team/update', [TeamController::class, 'update'])->name('team.update');
    Route::get('vender/team/edit/{id}', [TeamController::class, 'edit'])->name('team.edit');
    /* Team */
    /* Clients */
    Route::get('vender/client', [ClientController::class, 'index'])->name('client');
    Route::get('vender/client/add', [ClientController::class, 'add'])->name('client.add');
    Route::get('vender/client/edit', [ClientController::class, 'edit'])->name('client.edit');
    /* Clients */

    /* Invoice */
    Route::get('vender/invoice', [InvoiceController::class, 'index'])->name('invoice');
    Route::get('vender/invoices/print/{id?}', [InvoiceController::class, 'printInvoice'])->name('print.invoices');
    Route::get('vender/invoice/add', [InvoiceController::class, 'add'])->name('invoice.add');
    Route::get('vender/invoice/edit', [InvoiceController::class, 'edit'])->name('invoice.edit');
    Route::get('vender/invoice/view', [InvoiceController::class, 'view'])->name('invoice.view');
    /* Booking */

    /*   Report  */

    Route::get('vender/reports', [EarningController::class, 'index'])->name('reports');
    Route::get('vender/report/search', [EarningController::class, 'search'])->name('report.search');

    /* job */
    Route::get('vender/job', [JobController::class, 'index'])->name('job');
    Route::get('vender/job/add', [JobController::class, 'add'])->name('job.add');
    Route::get('vender/job/edit', [JobController::class, 'edit'])->name('job.edit');
    Route::get('vender/job/view', [JobController::class, 'view'])->name('job.view');
    /* job */

    /* quotes */
    Route::get('vender/quote', [QuotesController::class, 'index'])->name('quote');
    Route::get('vender/print/invoice/{id?}', [QuotesController::class, 'printInvoice'])->name('print.invoice');
    /* quotes */
    /* quotes */
    Route::get('vender/booking', [BookingController::class, 'index'])->name('booking');
    Route::get('vender/booking/print/invoice/{id?}', [BookingController::class, 'printInvoice'])->name('print.booking');
    /* quotes */
    /* Setting */
    Route::get('vender/under/review', [SettingController::class, 'comming_soon'])->name('comming_soon');

    // Route::get('vender/service', [SettingController::class, 'service'])->name('service');
    // Route::post('vender/service', [SettingController::class, 'serviceUpdate'])->name('service.update');

    // Route::get('vender/setting', [SettingController::class, 'index'])->name('setting');
    // Route::post('vender/setting', [SettingController::class, 'profileUpdate'])->name('setting.profile.update');
    // Route::post('vender/setting/social/update', [SettingController::class, 'socialUpdate'])->name('setting.social.update');

    // Route::get('vender/end/subscription', [SettingController::class, 'endSubscription'])->name('end.subscription');
    // Route::get('vender/resume/subscription', [SettingController::class, 'resumeSubscription'])->name('resume.subscription');
    // Route::post('vender/subscription/car/update', [SettingController::class, 'paymentMethodUpdate'])->name('payment.method.update');


    Route::get('vender/profile', [SettingController::class, 'vendorProfile'])->name('profiles');
    Route::get('vender/billing', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'show'])->name('commercial.billing');
    Route::post('vender/billing/promotion', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'redeemPromotion'])
        ->middleware('throttle:6,1')->name('commercial.billing.promotion');
    Route::post('vender/billing/test-renewal', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'createTestRenewal'])
        ->middleware('throttle:6,1')->name('commercial.billing.test-renewal');
    Route::post('vender/billing/collection-day', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'saveCollectionDay'])
        ->name('commercial.billing.collection-day');
    Route::get('vender/billing/payment-setup', [\Modules\Vender\Http\Controllers\CommercialConnectController::class, 'show'])->name('commercial.connect.show');
    Route::post('vender/billing/payment-setup/onboard', [\Modules\Vender\Http\Controllers\CommercialConnectController::class, 'onboard'])->name('commercial.connect.onboard');
    Route::post('vender/billing/payment-setup/refresh', [\Modules\Vender\Http\Controllers\CommercialConnectController::class, 'refresh'])->name('commercial.connect.refresh');
    Route::get('vender/profile/card-verification', [\Modules\Vender\Http\Controllers\CommercialCardController::class, 'show'])->name('commercial.card.show');
    Route::post('vender/profile/card-verification', [\Modules\Vender\Http\Controllers\CommercialCardController::class, 'start'])->name('commercial.card.start');
    Route::get('vender/profile/card-verification/return', [\Modules\Vender\Http\Controllers\CommercialCardController::class, 'complete'])->name('commercial.card.complete');
    Route::post('vender/billing/checkout', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'checkout'])->name('commercial.checkout');
    Route::post('vender/billing/portal', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'portal'])->name('commercial.portal');
    Route::post('vender/billing/cancel', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'cancel'])->name('commercial.cancel');
    Route::post('vender/billing/change-plan', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'requestPlanChange'])->name('commercial.change-plan');
    Route::get('vender/billing/plans', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'plans'])->name('commercial.plans');
    Route::get('vender/billing/plans/review', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'plans'])->name('commercial.plans.review');
    Route::post('vender/billing/plans/card', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'startPlanCard'])->name('commercial.plans.card');
    Route::get('vender/billing/plans/card/return', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'finishPlanCard'])->name('commercial.plans.card.return');
    Route::post('vender/billing/change-plan/confirm', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'confirmPlanChange'])->name('commercial.change-plan.confirm');

    // Phase 7 business-side documents. Reads only: there is deliberately no route here that can approve, issue, void
    // or refund anything, because the approver must never be the party affected by the decision.
    Route::get('vender/billing/statement', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'statement'])->name('commercial.statement.index');
    Route::get('vender/billing/statement/pdf', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'statementPdf'])->name('commercial.statement.pdf');
    Route::get('vender/billing/statement/csv', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'statementCsv'])->name('commercial.statement.csv');
    Route::get('vender/billing/receipts/{payment}', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'receipt'])->whereNumber('payment')->name('commercial.invoice.receipt');
    Route::get('vender/billing/credit-notes', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'creditNotes'])->name('commercial.credit-notes');
    Route::get('vender/billing/debit-notes', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'debitNotes'])->name('commercial.debit-notes');
    Route::get('vender/billing/refunds', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'refunds'])->name('commercial.refunds');
    Route::get('vender/billing/documents/{type}/{document}', [\Modules\Vender\Http\Controllers\CommercialBillingController::class, 'document'])
        ->whereIn('type', ['invoice', 'credit_note', 'debit_note', 'refund'])->whereNumber('document')->name('commercial.documents.show');
    Route::post('vender/profile/start', [SettingController::class, 'vendorProfileStart'])->name('profile.start');
    Route::get('vender/profile/back/{id}', [SettingController::class, 'vendorProfileBack'])->name('profile.back');
    Route::get('vender/profile/step/{id}', [SettingController::class, 'vendorProfileStep'])->name('profile.step');
    Route::post('vender/profile/business/info', [SettingController::class, 'vendorProfileBusinessInfo'])->name('profile.business.info');
    Route::post('vender/profile/vat', [SettingController::class, 'vendorProfileVAT'])->name('profile.vat');
    Route::post('vender/profile/business/activities', [SettingController::class, 'vendorProfileBusinessActivities'])->name('profile.business.activities');
    Route::post('vender/profile/trading/unt', [SettingController::class, 'vendorProfileTradingUnit'])->name('profile.trading.unit');

    Route::post('vender/profile/main/account', [SettingController::class, 'vendorProfileMainAccount'])->name('profile.main.account');
    Route::post('vender/profile/bank/account', [SettingController::class, 'vendorProfileBankAccount'])->name('profile.bank.account');

    Route::post('vender/profile/select/plan', [SettingController::class, 'vendorProfilePlanSelect'])->name('profile.plan.select');
    Route::post('vender/profile/request-commercial-plan', [SettingController::class, 'requestCommercialPlan'])->name('profile.commercial-plan.request');
    Route::get('vender/profile/payment/intent', [SettingController::class, 'paymentIntent'])->name('profile.payment.intent');
    Route::get('vender/profile/term/condition', [SettingController::class, 'termCondition'])->name('profile.term');
    Route::get('vender/profile/save/bank/turbo', [SettingController::class, 'saveBankForTurbo'])->name('profile.save.bank.turbo');
    Route::post('vender/profile/term/and/condition', [SettingController::class, 'termConditionUpdate'])->name('profile.terms');
    Route::get('vender/profile/submit', [SettingController::class, 'submitApplication'])->name('profile.submit');

    Route::get('vender/profile/trading/name/next', [SettingController::class, 'vendorProfileTradingName'])->name('profile.trading.name.next');
    Route::post('vender/profile/trading/name', [SettingController::class, 'addTradingName'])->name('profile.trading.name');
    Route::get('vender/profile/trading/name/delete/{id}', [SettingController::class, 'TradingNameDel'])->name('profile.trading.delete');


    /* Setting */



    /*********************** Product & Offer  *****************/


    Route::get('vender/product/offer', [QuickProductController::class, 'index'])->name('product.offer.index');
    Route::get('vender/product/offer/create', [QuickProductController::class, 'create'])->name('product.offer.create');
    Route::get('vender/product/offer/edit/{id?}', [QuickProductController::class, 'edit'])->name('product.offer.edit');
    Route::get('vender/product/offer/delete/{id?}', [QuickProductController::class, 'delete'])->name('product.offer.delete');
    Route::post('vender/product/offer/save', [QuickProductController::class, 'store'])->name('product.offer.save');
    Route::post('vender/product/offer/update', [QuickProductController::class, 'update'])->name('product.offer.update');


    Route::get('vender/subscription', [SubscriptionController::class, 'index'])->name('subscription.index');
    Route::get('vender/subscription/detail/{id}', [SubscriptionController::class, 'subscriptionDetail'])->name('subscription.detail');
    Route::get('vender/invoice', [SubscriptionController::class, 'invoice'])->name('invoice.index');
    Route::get('vender/billing/invoices/{id}', [SubscriptionController::class, 'commercialInvoiceDetail'])
        ->whereNumber('id')->name('commercial.invoice.show');
    Route::get('vender/billing/invoices/{id}/pdf', [SubscriptionController::class, 'commercialInvoiceDetail'])
        ->whereNumber('id')->name('commercial.invoice.pdf');
    Route::get('vender/invoice/detail/{id}', [SubscriptionController::class, 'invoiceDetail'])->name('invoice.detail');
    Route::get('vender/invoice/pay/{id}', [SubscriptionController::class, 'invoicePay'])->name('invoice.pay');
});

