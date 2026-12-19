<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountingHomeController;
use App\Http\Controllers\AccountingReportController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\CashAccountController;
use App\Http\Controllers\ChallanController;
use App\Http\Controllers\CompanyAddressController;
use App\Http\Controllers\CompanyDocumentController;
use App\Http\Controllers\CompanyDocumentDownloadController;
use App\Http\Controllers\CompanyProfileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeductionController;
use App\Http\Controllers\DocumentCategoryController;
use App\Http\Controllers\DocumentVerificationController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeVerificationController;
use App\Http\Controllers\EmployeeVisibilityController;
use App\Http\Controllers\FinancialYearController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\JournalController;
use App\Http\Controllers\MushakInvoiceController;
use App\Http\Controllers\OpeningBalanceController;
use App\Http\Controllers\PartyAddressController;
use App\Http\Controllers\PartyContactController;
use App\Http\Controllers\PartyController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PublicQuotationController;
use App\Http\Controllers\PublicSiteController;
use App\Http\Controllers\QuotationApprovalController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\QuotationShareController;
use App\Http\Controllers\QuotationWorkflowController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SystemStatusController;
use App\Http\Controllers\TaxRuleController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('quotation.share:read')->group(function (): void {
    Route::get('/q/{token}', [PublicQuotationController::class, 'show'])
        ->where('token', '[A-Za-z0-9_-]{43}')
        ->name('quotations.public.show');
    Route::get('/q/{token}/pdf/{downloadName?}', [PublicQuotationController::class, 'pdf'])
        ->where('token', '[A-Za-z0-9_-]{43}')
        ->where('downloadName', '[^/]+')
        ->name('quotations.public.pdf');
});

Route::get('/verify/employee/{code}', [EmployeeVerificationController::class, 'show'])
    ->middleware('verification.employee')
    ->where('code', '[A-Za-z0-9]{1,64}')
    ->name('employees.verify');
Route::get('/verify/employee/{code}/photo', [EmployeeVerificationController::class, 'photo'])
    ->middleware('verification.employee')
    ->where('code', '[A-Za-z0-9]{1,64}')
    ->name('employees.verify.photo');

Route::get('/verify/{code}', [DocumentVerificationController::class, 'show'])
    ->middleware('verification.public')
    ->where('code', '[A-Za-z0-9]{1,64}')
    ->name('documents.verify');

Route::post('/q/{token}/respond', [PublicQuotationController::class, 'respond'])
    ->middleware('quotation.share:respond')
    ->where('token', '[A-Za-z0-9_-]{43}')
    ->name('quotations.public.respond');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->name('password.store');
});

Route::post('/logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::middleware('auth')->group(function (): void {
    Route::get('/', DashboardController::class)
        ->middleware('permission:dashboard.view')
        ->name('dashboard');

    Route::get('/users', [UserController::class, 'index'])
        ->middleware('permission:users.view')
        ->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])
        ->middleware('permission:users.create')
        ->name('users.create');
    Route::post('/users', [UserController::class, 'store'])
        ->middleware('permission:users.create')
        ->name('users.store');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])
        ->middleware('permission:users.update')
        ->name('users.edit');
    Route::put('/users/{user}', [UserController::class, 'update'])
        ->middleware('permission:users.update')
        ->name('users.update');

    Route::get('/roles', [RoleController::class, 'index'])
        ->middleware('permission:roles.view')
        ->name('roles.index');
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])
        ->middleware('permission:roles.manage')
        ->name('roles.edit');
    Route::put('/roles/{role}', [RoleController::class, 'update'])
        ->middleware('permission:roles.manage')
        ->name('roles.update');

    Route::get('/audit', [AuditLogController::class, 'index'])
        ->middleware('permission:audit.view')
        ->name('audit.index');

    Route::get('/system', SystemStatusController::class)
        ->middleware('permission:system.view')
        ->name('system.status');

    Route::get('/public-site', [PublicSiteController::class, 'edit'])
        ->middleware('permission:public_site.manage')
        ->name('public-site.edit');
    Route::put('/public-site', [PublicSiteController::class, 'update'])
        ->middleware('permission:public_site.manage')
        ->name('public-site.update');

    Route::get('/units', [UnitController::class, 'index'])
        ->middleware('permission:units.view')
        ->name('units.index');
    Route::post('/units', [UnitController::class, 'store'])
        ->middleware('permission:units.manage')
        ->name('units.store');
    Route::put('/units/{unit}', [UnitController::class, 'update'])
        ->middleware('permission:units.manage')
        ->name('units.update');
    Route::delete('/units/{unit}', [UnitController::class, 'destroy'])
        ->middleware('permission:units.manage')
        ->name('units.destroy');

    Route::get('/accounting', AccountingHomeController::class)
        ->middleware('permission:accounting.view')
        ->name('accounting.home');

    Route::get('/accounting/accounts', [AccountController::class, 'index'])
        ->middleware('permission:chart_of_accounts.view')
        ->name('accounts.index');
    Route::post('/accounting/accounts', [AccountController::class, 'store'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('accounts.store');
    Route::put('/accounting/accounts/{account}', [AccountController::class, 'update'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('accounts.update');
    Route::delete('/accounting/accounts/{account}', [AccountController::class, 'destroy'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('accounts.destroy');

    Route::get('/accounting/cash-accounts', [CashAccountController::class, 'index'])
        ->middleware('permission:chart_of_accounts.view')
        ->name('cash-accounts.index');
    Route::post('/accounting/bank-accounts', [CashAccountController::class, 'storeBank'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('bank-accounts.store');
    Route::put('/accounting/bank-accounts/{bankAccount}', [CashAccountController::class, 'updateBank'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('bank-accounts.update');
    Route::delete('/accounting/bank-accounts/{bankAccount}', [CashAccountController::class, 'destroyBank'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('bank-accounts.destroy');
    Route::post('/accounting/mfs-accounts', [CashAccountController::class, 'storeMfs'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('mfs-accounts.store');
    Route::put('/accounting/mfs-accounts/{mfsAccount}', [CashAccountController::class, 'updateMfs'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('mfs-accounts.update');
    Route::delete('/accounting/mfs-accounts/{mfsAccount}', [CashAccountController::class, 'destroyMfs'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('mfs-accounts.destroy');

    Route::get('/accounting/financial-years', [FinancialYearController::class, 'index'])
        ->middleware('permission:chart_of_accounts.view')
        ->name('financial-years.index');
    Route::post('/accounting/financial-years', [FinancialYearController::class, 'store'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('financial-years.store');
    Route::put('/accounting/financial-years/{financialYear}', [FinancialYearController::class, 'update'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('financial-years.update');
    Route::delete('/accounting/financial-years/{financialYear}', [FinancialYearController::class, 'destroy'])
        ->middleware('permission:chart_of_accounts.manage')
        ->name('financial-years.destroy');
    Route::post('/accounting/financial-years/{financialYear}/close', [FinancialYearController::class, 'close'])
        ->middleware('permission:periods.manage')
        ->name('financial-years.close');
    Route::post('/accounting/financial-years/{financialYear}/reopen', [FinancialYearController::class, 'reopen'])
        ->middleware('permission:periods.manage')
        ->name('financial-years.reopen');

    Route::get('/accounting/opening-balances', [OpeningBalanceController::class, 'edit'])
        ->middleware('permission:opening_balances.manage')
        ->name('opening-balances.edit');
    Route::post('/accounting/opening-balances', [OpeningBalanceController::class, 'store'])
        ->middleware('permission:opening_balances.manage')
        ->name('opening-balances.store');

    Route::get('/accounting/journals', [JournalController::class, 'index'])
        ->middleware('permission:journals.view')
        ->name('journals.index');
    Route::get('/accounting/journals/create', [JournalController::class, 'create'])
        ->middleware('permission:journals.create')
        ->name('journals.create');
    Route::post('/accounting/journals', [JournalController::class, 'store'])
        ->middleware('permission:journals.create')
        ->name('journals.store');
    Route::get('/accounting/journals/{journal}', [JournalController::class, 'show'])
        ->middleware('permission:journals.view')
        ->name('journals.show');
    Route::get('/accounting/journals/{journal}/edit', [JournalController::class, 'edit'])
        ->middleware('permission:journals.create')
        ->name('journals.edit');
    Route::put('/accounting/journals/{journal}', [JournalController::class, 'update'])
        ->middleware('permission:journals.create')
        ->name('journals.update');
    Route::delete('/accounting/journals/{journal}', [JournalController::class, 'destroy'])
        ->middleware('permission:journals.create')
        ->name('journals.destroy');
    Route::post('/accounting/journals/{journal}/post', [JournalController::class, 'post'])
        ->middleware('permission:journals.post')
        ->name('journals.post');
    Route::post('/accounting/journals/{journal}/reverse', [JournalController::class, 'reverse'])
        ->middleware('permission:journals.reverse')
        ->name('journals.reverse');

    Route::get('/accounting/receipts', [ReceiptController::class, 'index'])
        ->middleware('permission:accounting.view')
        ->name('receipts.index');
    Route::get('/accounting/receipts/create', [ReceiptController::class, 'create'])
        ->middleware('permission:receipts.create')
        ->name('receipts.create');
    Route::post('/accounting/receipts', [ReceiptController::class, 'store'])
        ->middleware('permission:receipts.create')
        ->name('receipts.store');
    Route::get('/accounting/receipts/{receipt}', [ReceiptController::class, 'show'])
        ->middleware('permission:accounting.view')
        ->name('receipts.show');
    Route::post('/accounting/receipts/{receipt}/void', [ReceiptController::class, 'void'])
        ->middleware('permission:receipts.create')
        ->name('receipts.void');

    Route::get('/accounting/payments', [PaymentController::class, 'index'])
        ->middleware('permission:accounting.view')
        ->name('payments.index');
    Route::get('/accounting/payments/create', [PaymentController::class, 'create'])
        ->middleware('permission:payments.create')
        ->name('payments.create');
    Route::post('/accounting/payments', [PaymentController::class, 'store'])
        ->middleware('permission:payments.create')
        ->name('payments.store');
    Route::get('/accounting/payments/{payment}', [PaymentController::class, 'show'])
        ->middleware('permission:accounting.view')
        ->name('payments.show');
    Route::post('/accounting/payments/{payment}/void', [PaymentController::class, 'void'])
        ->middleware('permission:payments.create')
        ->name('payments.void');

    Route::get('/accounting/trial-balance', [AccountingReportController::class, 'trialBalance'])
        ->middleware('permission:reports.view')
        ->name('reports.trial-balance');
    Route::get('/accounting/general-ledger', [AccountingReportController::class, 'generalLedger'])
        ->middleware('permission:reports.view')
        ->name('reports.general-ledger');
    Route::get('/accounting/receivables-aging', [AccountingReportController::class, 'receivablesAging'])
        ->middleware('permission:reports.view')
        ->name('reports.receivables-aging');
    Route::get('/accounting/payables-aging', [AccountingReportController::class, 'payablesAging'])
        ->middleware('permission:reports.view')
        ->name('reports.payables-aging');
    Route::get('/accounting/profit-and-loss', [AccountingReportController::class, 'profitAndLoss'])
        ->middleware('permission:reports.view')
        ->name('reports.profit-and-loss');
    Route::get('/accounting/balance-sheet', [AccountingReportController::class, 'balanceSheet'])
        ->middleware('permission:reports.view')
        ->name('reports.balance-sheet');
    Route::get('/accounting/cash-flow', [AccountingReportController::class, 'cashFlow'])
        ->middleware('permission:reports.view')
        ->name('reports.cash-flow');

    Route::get('/company', [CompanyProfileController::class, 'show'])
        ->middleware('permission:company.view')
        ->name('company.show');
    Route::get('/company/profile/edit', [CompanyProfileController::class, 'edit'])
        ->middleware('permission:company.update')
        ->name('company.edit');
    Route::put('/company/profile', [CompanyProfileController::class, 'update'])
        ->middleware('permission:company.update')
        ->name('company.update');
    Route::get('/company/profile/logo', [CompanyProfileController::class, 'logo'])
        ->middleware('permission:company.view')
        ->name('company.logo');
    Route::get('/company/profile/signature', [CompanyProfileController::class, 'signature'])
        ->middleware('permission:company.view')
        ->name('company.signature');
    Route::get('/company/profile/seal', [CompanyProfileController::class, 'seal'])
        ->middleware('permission:company.view')
        ->name('company.seal');

    Route::get('/company/addresses', [CompanyAddressController::class, 'index'])
        ->middleware('permission:company.address.manage')
        ->name('company.addresses.index');
    Route::get('/company/addresses/create', [CompanyAddressController::class, 'create'])
        ->middleware('permission:company.address.manage')
        ->name('company.addresses.create');
    Route::post('/company/addresses', [CompanyAddressController::class, 'store'])
        ->middleware('permission:company.address.manage')
        ->name('company.addresses.store');
    Route::get('/company/addresses/{address}/edit', [CompanyAddressController::class, 'edit'])
        ->middleware('permission:company.address.manage')
        ->name('company.addresses.edit');
    Route::put('/company/addresses/{address}', [CompanyAddressController::class, 'update'])
        ->middleware('permission:company.address.manage')
        ->name('company.addresses.update');
    Route::post('/company/addresses/{address}/close', [CompanyAddressController::class, 'close'])
        ->middleware('permission:company.address.manage')
        ->name('company.addresses.close');

    Route::get('/company/document-categories', [DocumentCategoryController::class, 'index'])
        ->middleware('permission:company.document_categories.manage')
        ->name('company.categories.index');
    Route::post('/company/document-categories', [DocumentCategoryController::class, 'store'])
        ->middleware('permission:company.document_categories.manage')
        ->name('company.categories.store');
    Route::put('/company/document-categories/{category}', [DocumentCategoryController::class, 'update'])
        ->middleware('permission:company.document_categories.manage')
        ->name('company.categories.update');

    Route::get('/company/documents', [CompanyDocumentController::class, 'index'])
        ->middleware('permission:company.documents.view')
        ->name('company.documents.index');
    Route::get('/company/documents/expiring', [CompanyDocumentController::class, 'expiring'])
        ->middleware('permission:company.documents.view')
        ->name('company.documents.expiring');
    Route::get('/company/documents/create', [CompanyDocumentController::class, 'create'])
        ->middleware('permission:company.documents.create')
        ->name('company.documents.create');
    Route::post('/company/documents', [CompanyDocumentController::class, 'store'])
        ->middleware('permission:company.documents.create')
        ->name('company.documents.store');
    Route::get('/company/documents/{document}', [CompanyDocumentController::class, 'show'])
        ->middleware('permission:company.documents.view')
        ->name('company.documents.show');
    Route::get('/company/documents/{document}/edit', [CompanyDocumentController::class, 'edit'])
        ->middleware('permission:company.documents.update')
        ->name('company.documents.edit');
    Route::put('/company/documents/{document}', [CompanyDocumentController::class, 'update'])
        ->middleware('permission:company.documents.update')
        ->name('company.documents.update');
    Route::post('/company/documents/{document}/versions', [CompanyDocumentController::class, 'storeVersion'])
        ->middleware('permission:company.documents.update')
        ->name('company.documents.versions.store');
    Route::post('/company/documents/{document}/retire', [CompanyDocumentController::class, 'destroy'])
        ->middleware('permission:company.documents.delete')
        ->name('company.documents.destroy');
    Route::get('/company/documents/{document}/versions/{version}/download', CompanyDocumentDownloadController::class)
        ->middleware('permission:company.documents.download')
        ->name('company.documents.download');

    Route::get('/employees', [EmployeeController::class, 'index'])
        ->middleware('permission:employees.view')
        ->name('employees.index');
    Route::get('/employees/create', [EmployeeController::class, 'create'])
        ->middleware('permission:employees.create')
        ->name('employees.create');
    Route::post('/employees', [EmployeeController::class, 'store'])
        ->middleware('permission:employees.create')
        ->name('employees.store');
    Route::get('/employees/visibility', [EmployeeVisibilityController::class, 'edit'])
        ->middleware('permission:employees.visibility.manage')
        ->name('employees.visibility.edit');
    Route::put('/employees/visibility', [EmployeeVisibilityController::class, 'update'])
        ->middleware('permission:employees.visibility.manage')
        ->name('employees.visibility.update');
    Route::get('/employees/{employee}', [EmployeeController::class, 'show'])
        ->middleware('permission:employees.view')
        ->name('employees.show');
    Route::get('/employees/{employee}/edit', [EmployeeController::class, 'edit'])
        ->middleware('permission:employees.update')
        ->name('employees.edit');
    Route::put('/employees/{employee}', [EmployeeController::class, 'update'])
        ->middleware('permission:employees.update')
        ->name('employees.update');
    Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy'])
        ->middleware('permission:employees.delete')
        ->name('employees.destroy');
    Route::post('/employees/{employee}/mark-left', [EmployeeController::class, 'markLeft'])
        ->middleware('permission:employees.update')
        ->name('employees.mark-left');
    Route::post('/employees/{employee}/reactivate', [EmployeeController::class, 'reactivate'])
        ->middleware('permission:employees.update')
        ->name('employees.reactivate');
    Route::post('/employees/{employee}/regenerate-code', [EmployeeController::class, 'regenerateCode'])
        ->middleware('permission:employees.update')
        ->name('employees.regenerate-code');
    Route::get('/employees/{employee}/qr', [EmployeeController::class, 'qr'])
        ->middleware('permission:employees.view')
        ->name('employees.qr');
    Route::get('/employees/{employee}/photo', [EmployeeController::class, 'photo'])
        ->middleware('permission:employees.view')
        ->name('employees.photo');

    Route::get('/customers', [PartyController::class, 'customers'])
        ->middleware('permission:customers.view')
        ->name('customers.index');
    Route::get('/customers/create', [PartyController::class, 'createCustomer'])
        ->middleware('permission:customers.manage')
        ->name('customers.create');
    Route::post('/customers', [PartyController::class, 'store'])
        ->middleware('permission:customers.manage')
        ->name('customers.store');

    Route::get('/suppliers', [PartyController::class, 'suppliers'])
        ->middleware('permission:suppliers.view')
        ->name('suppliers.index');
    Route::get('/suppliers/create', [PartyController::class, 'createSupplier'])
        ->middleware('permission:suppliers.manage')
        ->name('suppliers.create');
    Route::post('/suppliers', [PartyController::class, 'store'])
        ->middleware('permission:suppliers.manage')
        ->name('suppliers.store');

    Route::get('/parties', [PartyController::class, 'index'])
        ->middleware('permission:parties.view')
        ->name('parties.index');
    Route::get('/parties/create', [PartyController::class, 'create'])
        ->middleware('permission:parties.create')
        ->name('parties.create');
    Route::post('/parties', [PartyController::class, 'store'])
        ->middleware('permission:parties.create')
        ->name('parties.store');
    Route::get('/parties/{party}', [PartyController::class, 'show'])
        ->middleware('permission:parties.view,customers.view,suppliers.view')
        ->name('parties.show');
    Route::get('/parties/{party}/edit', [PartyController::class, 'edit'])
        ->middleware('permission:parties.update,customers.manage,suppliers.manage')
        ->name('parties.edit');
    Route::put('/parties/{party}', [PartyController::class, 'update'])
        ->middleware('permission:parties.update,customers.manage,suppliers.manage')
        ->name('parties.update');
    Route::post('/parties/{party}/archive', [PartyController::class, 'archive'])
        ->middleware('permission:parties.archive')
        ->name('parties.archive');

    Route::get('/parties/{party}/contacts/create', [PartyContactController::class, 'create'])
        ->middleware('permission:parties.contacts.manage')
        ->name('parties.contacts.create');
    Route::post('/parties/{party}/contacts', [PartyContactController::class, 'store'])
        ->middleware('permission:parties.contacts.manage')
        ->name('parties.contacts.store');
    Route::get('/parties/{party}/contacts/{contact}/edit', [PartyContactController::class, 'edit'])
        ->middleware('permission:parties.contacts.manage')
        ->name('parties.contacts.edit');
    Route::put('/parties/{party}/contacts/{contact}', [PartyContactController::class, 'update'])
        ->middleware('permission:parties.contacts.manage')
        ->name('parties.contacts.update');
    Route::post('/parties/{party}/contacts/{contact}/archive', [PartyContactController::class, 'archive'])
        ->middleware('permission:parties.contacts.manage')
        ->name('parties.contacts.archive');

    Route::get('/parties/{party}/addresses/create', [PartyAddressController::class, 'create'])
        ->middleware('permission:parties.addresses.manage')
        ->name('parties.addresses.create');
    Route::post('/parties/{party}/addresses', [PartyAddressController::class, 'store'])
        ->middleware('permission:parties.addresses.manage')
        ->name('parties.addresses.store');
    Route::get('/parties/{party}/addresses/{address}/edit', [PartyAddressController::class, 'edit'])
        ->middleware('permission:parties.addresses.manage')
        ->name('parties.addresses.edit');
    Route::put('/parties/{party}/addresses/{address}', [PartyAddressController::class, 'update'])
        ->middleware('permission:parties.addresses.manage')
        ->name('parties.addresses.update');
    Route::post('/parties/{party}/addresses/{address}/close', [PartyAddressController::class, 'close'])
        ->middleware('permission:parties.addresses.manage')
        ->name('parties.addresses.close');

    Route::get('/quotations', [QuotationController::class, 'index'])
        ->middleware('permission:quotations.view')
        ->name('quotations.index');
    Route::get('/quotations/create', [QuotationController::class, 'create'])
        ->middleware('permission:quotations.create')
        ->name('quotations.create');
    Route::post('/quotations', [QuotationController::class, 'store'])
        ->middleware('permission:quotations.create')
        ->name('quotations.store');
    Route::post('/quotations/calculate', [QuotationController::class, 'calculate'])
        ->name('quotations.calculate');
    Route::get('/quotations/approvals', [QuotationApprovalController::class, 'index'])
        ->middleware('permission:quotations.approve')
        ->name('quotations.approvals');
    Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])
        ->middleware('permission:quotations.view')
        ->name('quotations.show');
    Route::get('/quotations/{quotation}/revisions/{revision}', [QuotationController::class, 'revision'])
        ->middleware('permission:quotations.view')
        ->whereNumber('revision')
        ->name('quotations.revisions.show');
    Route::get('/quotations/{quotation}/revisions/{revision}/pdf/{downloadName?}', [QuotationController::class, 'pdf'])
        ->middleware('permission:quotations.view')
        ->whereNumber('revision')
        ->where('downloadName', '[^/]+')
        ->name('quotations.pdf');
    Route::get('/quotations/{quotation}/edit', [QuotationController::class, 'edit'])
        ->middleware('permission:quotations.update')
        ->name('quotations.edit');
    Route::put('/quotations/{quotation}', [QuotationController::class, 'update'])
        ->middleware('permission:quotations.update')
        ->name('quotations.update');
    Route::post('/quotations/{quotation}/revisions', [QuotationController::class, 'storeRevision'])
        ->middleware('permission:quotations.update')
        ->name('quotations.revisions.store');
    Route::post('/quotations/{quotation}/submit', [QuotationWorkflowController::class, 'submit'])
        ->middleware('permission:quotations.submit')
        ->name('quotations.submit');
    Route::post('/quotations/{quotation}/approve', [QuotationWorkflowController::class, 'approve'])
        ->middleware('permission:quotations.approve')
        ->name('quotations.approve');
    Route::post('/quotations/{quotation}/return', [QuotationWorkflowController::class, 'returnToDraft'])
        ->middleware('permission:quotations.approve')
        ->name('quotations.return');
    Route::post('/quotations/{quotation}/send', [QuotationWorkflowController::class, 'send'])
        ->middleware('permission:quotations.send')
        ->name('quotations.send');
    Route::post('/quotations/{quotation}/cancel', [QuotationWorkflowController::class, 'cancel'])
        ->middleware('permission:quotations.cancel')
        ->name('quotations.cancel');
    Route::post('/quotations/{quotation}/expire', [QuotationWorkflowController::class, 'expire'])
        ->middleware('permission:quotations.update')
        ->name('quotations.expire');
    Route::post('/quotations/{quotation}/respond', [QuotationWorkflowController::class, 'respond'])
        ->middleware('permission:quotations.respond')
        ->name('quotations.respond');
    Route::post('/quotations/{quotation}/revert', [QuotationWorkflowController::class, 'revert'])
        ->middleware('permission:quotations.revert')
        ->name('quotations.revert');
    Route::delete('/quotations/{quotation}', [QuotationWorkflowController::class, 'destroy'])
        ->middleware('permission:quotations.revert')
        ->name('quotations.destroy');
    Route::post('/quotations/{quotation}/shares', [QuotationShareController::class, 'store'])
        ->middleware('permission:quotations.share')
        ->name('quotations.shares.store');
    Route::post('/quotations/{quotation}/shares/{share}/revoke', [QuotationShareController::class, 'revoke'])
        ->middleware('permission:quotations.share')
        ->name('quotations.shares.revoke');

    Route::get('/challans', [ChallanController::class, 'index'])
        ->middleware('permission:challans.view')
        ->name('challans.index');
    Route::get('/challans/create', [ChallanController::class, 'create'])
        ->middleware('permission:challans.create')
        ->name('challans.create');
    Route::post('/challans', [ChallanController::class, 'store'])
        ->middleware('permission:challans.create')
        ->name('challans.store');
    Route::get('/challans/{challan}', [ChallanController::class, 'show'])
        ->middleware('permission:challans.view')
        ->name('challans.show');
    Route::get('/challans/{challan}/edit', [ChallanController::class, 'edit'])
        ->middleware('permission:challans.update')
        ->name('challans.edit');
    Route::put('/challans/{challan}', [ChallanController::class, 'update'])
        ->middleware('permission:challans.update')
        ->name('challans.update');
    Route::post('/challans/{challan}/issue', [ChallanController::class, 'issue'])
        ->middleware('permission:challans.issue')
        ->name('challans.issue');
    Route::post('/challans/{challan}/dispatch', [ChallanController::class, 'dispatch'])
        ->middleware('permission:challans.dispatch')
        ->name('challans.dispatch');
    Route::post('/challans/{challan}/acknowledge', [ChallanController::class, 'acknowledge'])
        ->middleware('permission:challans.acknowledge')
        ->name('challans.acknowledge');
    Route::post('/challans/{challan}/void', [ChallanController::class, 'void'])
        ->middleware('permission:challans.void')
        ->name('challans.void');
    Route::post('/challans/{challan}/revert', [ChallanController::class, 'revert'])
        ->middleware('permission:challans.revert')
        ->name('challans.revert');
    Route::delete('/challans/{challan}', [ChallanController::class, 'destroy'])
        ->middleware('permission:challans.revert')
        ->name('challans.destroy');
    Route::get('/challans/{challan}/pdf/{downloadName?}', [ChallanController::class, 'pdf'])
        ->middleware('permission:challans.pdf')
        ->where('downloadName', '[^/]+')
        ->name('challans.pdf');

    Route::get('/invoices', [InvoiceController::class, 'index'])
        ->middleware('permission:invoices.view')
        ->name('invoices.index');
    Route::get('/invoices/create', [InvoiceController::class, 'create'])
        ->middleware('permission:invoices.create')
        ->name('invoices.create');
    Route::post('/invoices', [InvoiceController::class, 'store'])
        ->middleware('permission:invoices.create')
        ->name('invoices.store');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])
        ->middleware('permission:invoices.view')
        ->name('invoices.show');
    Route::get('/invoices/{invoice}/edit', [InvoiceController::class, 'edit'])
        ->middleware('permission:invoices.update')
        ->name('invoices.edit');
    Route::put('/invoices/{invoice}', [InvoiceController::class, 'update'])
        ->middleware('permission:invoices.update')
        ->name('invoices.update');
    Route::post('/invoices/{invoice}/issue', [InvoiceController::class, 'issue'])
        ->middleware('permission:invoices.issue')
        ->name('invoices.issue');
    Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void'])
        ->middleware('permission:invoices.void')
        ->name('invoices.void');
    Route::post('/invoices/{invoice}/revert', [InvoiceController::class, 'revert'])
        ->middleware('permission:invoices.revert')
        ->name('invoices.revert');
    Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])
        ->middleware('permission:invoices.revert')
        ->name('invoices.destroy');
    Route::get('/invoices/{invoice}/pdf/{downloadName?}', [InvoiceController::class, 'pdf'])
        ->middleware('permission:invoices.pdf')
        ->where('downloadName', '[^/]+')
        ->name('invoices.pdf');

    Route::get('/tax/rules', [TaxRuleController::class, 'index'])
        ->middleware('permission:tax_rules.view')
        ->name('tax.rules.index');
    Route::get('/tax/rules/create', [TaxRuleController::class, 'create'])
        ->middleware('permission:tax_rules.create')
        ->name('tax.rules.create');
    Route::post('/tax/rules', [TaxRuleController::class, 'store'])
        ->middleware('permission:tax_rules.create')
        ->name('tax.rules.store');
    Route::get('/tax/rules/{rule}', [TaxRuleController::class, 'show'])
        ->middleware('permission:tax_rules.view')
        ->name('tax.rules.show');
    Route::get('/tax/rules/{rule}/edit', [TaxRuleController::class, 'edit'])
        ->middleware('permission:tax_rules.update')
        ->name('tax.rules.edit');
    Route::put('/tax/rules/{rule}', [TaxRuleController::class, 'update'])
        ->middleware('permission:tax_rules.update')
        ->name('tax.rules.update');
    Route::post('/tax/rules/{rule}/approve', [TaxRuleController::class, 'approve'])
        ->middleware('permission:tax_rules.approve')
        ->name('tax.rules.approve');
    Route::post('/tax/rules/{rule}/retire', [TaxRuleController::class, 'retire'])
        ->middleware('permission:tax_rules.retire')
        ->name('tax.rules.retire');
    Route::post('/tax/rules/{rule}/amend', [TaxRuleController::class, 'amend'])
        ->middleware('permission:tax_rules.update')
        ->name('tax.rules.amend');

    Route::get('/tax/mushak', [MushakInvoiceController::class, 'index'])
        ->middleware('permission:mushak.view')
        ->name('mushak.index');
    Route::get('/tax/mushak/create', [MushakInvoiceController::class, 'create'])
        ->middleware('permission:mushak.create')
        ->name('mushak.create');
    Route::post('/tax/mushak/calculate', [MushakInvoiceController::class, 'calculate'])
        ->middleware('permission:mushak.update')
        ->name('mushak.calculate');
    Route::post('/tax/mushak', [MushakInvoiceController::class, 'store'])
        ->middleware('permission:mushak.create')
        ->name('mushak.store');
    Route::get('/tax/mushak/{mushak}', [MushakInvoiceController::class, 'show'])
        ->middleware('permission:mushak.view')
        ->name('mushak.show');
    Route::get('/tax/mushak/{mushak}/edit', [MushakInvoiceController::class, 'edit'])
        ->middleware('permission:mushak.update')
        ->name('mushak.edit');
    Route::put('/tax/mushak/{mushak}', [MushakInvoiceController::class, 'update'])
        ->middleware('permission:mushak.update')
        ->name('mushak.update');
    Route::post('/tax/mushak/{mushak}/issue', [MushakInvoiceController::class, 'issue'])
        ->middleware('permission:mushak.issue')
        ->name('mushak.issue');
    Route::post('/tax/mushak/{mushak}/void', [MushakInvoiceController::class, 'void'])
        ->middleware('permission:mushak.void')
        ->name('mushak.void');
    Route::post('/tax/mushak/{mushak}/revert', [MushakInvoiceController::class, 'revert'])
        ->middleware('permission:mushak.revert')
        ->name('mushak.revert');
    Route::get('/tax/mushak/{mushak}/pdf/{downloadName?}', [MushakInvoiceController::class, 'pdf'])
        ->middleware('permission:mushak.pdf')
        ->where('downloadName', '[^/]+')
        ->name('mushak.pdf');

    Route::get('/tax/{kind}', [DeductionController::class, 'index'])
        ->whereIn('kind', ['vds', 'ait'])
        ->middleware('permission:vds.view,ait.view')
        ->name('deductions.index');
    Route::get('/tax/{kind}/create', [DeductionController::class, 'create'])
        ->whereIn('kind', ['vds', 'ait'])
        ->middleware('permission:vds.create,ait.create')
        ->name('deductions.create');
    Route::post('/tax/{kind}', [DeductionController::class, 'store'])
        ->whereIn('kind', ['vds', 'ait'])
        ->middleware('permission:vds.create,ait.create')
        ->name('deductions.store');
    Route::get('/tax/{kind}/{record}', [DeductionController::class, 'show'])
        ->whereIn('kind', ['vds', 'ait'])
        ->whereNumber('record')
        ->middleware('permission:vds.view,ait.view')
        ->name('deductions.show');
    Route::get('/tax/{kind}/{record}/edit', [DeductionController::class, 'edit'])
        ->whereIn('kind', ['vds', 'ait'])
        ->whereNumber('record')
        ->middleware('permission:vds.update,ait.update')
        ->name('deductions.edit');
    Route::put('/tax/{kind}/{record}', [DeductionController::class, 'update'])
        ->whereIn('kind', ['vds', 'ait'])
        ->whereNumber('record')
        ->middleware('permission:vds.update,ait.update')
        ->name('deductions.update');
    Route::post('/tax/{kind}/{record}/record', [DeductionController::class, 'record'])
        ->whereIn('kind', ['vds', 'ait'])
        ->whereNumber('record')
        ->middleware('permission:vds.update,ait.update')
        ->name('deductions.record');
    Route::post('/tax/{kind}/{record}/void', [DeductionController::class, 'void'])
        ->whereIn('kind', ['vds', 'ait'])
        ->whereNumber('record')
        ->middleware('permission:vds.void,ait.void')
        ->name('deductions.void');
    Route::get('/tax/{kind}/{record}/pdf/{downloadName?}', [DeductionController::class, 'pdf'])
        ->whereIn('kind', ['vds', 'ait'])
        ->whereNumber('record')
        ->where('downloadName', '[^/]+')
        ->middleware('permission:vds.view,ait.view')
        ->name('deductions.pdf');
});
