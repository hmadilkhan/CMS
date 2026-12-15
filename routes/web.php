<?php

use App\Http\Controllers\AiChatController;
use App\Http\Controllers\AuroraController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DeployController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\IntakeFormController;
use App\Http\Controllers\InverterTypeController;
use App\Http\Controllers\LaborCostController;
use App\Http\Controllers\ModuleTypeController;
use App\Http\Controllers\OfficeCostController;
use App\Http\Controllers\OperationController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\ZoneController;
use App\Livewire\AdminDashboard;
use App\Livewire\DynamicReport;
use App\Livewire\DynamicReportBuilder;
use App\Livewire\ReportRunner;
use Illuminate\Support\Facades\Route;
use Lab404\Impersonate\Controllers\ImpersonateController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/CRM', function () {
    return redirect('https://crm.solenenergyco.com');
});

// Route::get('/storage-link', function () {
//     $targetFolder = storage_path("app/public");
//     $linkFolder = $_SERVER['DOCUMENT_ROOT'] . "/storage";
//     symlink($targetFolder, $linkFolder);
// });

Route::get('/', function () {
    return auth()->check() ? redirect('/dashboard') : redirect('/login');
});

Route::get('/contact', function () {
    return view('contact');
});

Route::get('/about', function () {
    return view('about');
});

Route::get('/track-your-project', function () {
    return view('track-your-project');
});

// Deploying (and rolling back) production is Super Admin only: 'auth' alone let
// any signed-in user pull code onto the live site or reset it a commit back.
Route::middleware(['auth', 'role:Super Admin'])->group(function () {
    Route::get('/admin/deploy', [DeployController::class, 'deploy']);
    Route::post('/admin/deploy', [DeployController::class, 'deployAction'])->name('admin.deploy');
});

Route::post('store-ticket', [App\Http\Controllers\NewTicketController::class, 'store'])->name("store.ticket");
Route::get('check-website-project/{code}/{email}', [App\Http\Controllers\ProjectController::class, 'checkWebsiteProject'])->name('get.website.project');
Route::get('/track-your-project/{project_id}', [App\Http\Controllers\ProjectController::class, 'trackYourProject']);
Route::post('show-website-emails', [App\Http\Controllers\ImapController::class, 'showEmails'])->name("show.website.emails");

// Guest links: one project's activity, read-only, for someone without a CRM
// user (an outside sub-contractor). No login; the token is the key. GET only.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/guest/project/{token}', [App\Http\Controllers\GuestProjectController::class, 'show'])->name('guest.project');
    Route::get('/guest/project/{token}/file/{file}', [App\Http\Controllers\GuestProjectController::class, 'file'])->whereNumber('file')->name('guest.project.file');
});

Route::middleware('auth')->group(function () {
    // Guest links (staff side): make, email, revoke.
    Route::middleware('can:Project Guest Links')->group(function () {
        Route::post('/projects/{project}/guest-links', [App\Http\Controllers\ProjectGuestLinkController::class, 'store'])->name('projects.guest-links.store');
        Route::post('/guest-links/{link}/send', [App\Http\Controllers\ProjectGuestLinkController::class, 'send'])->name('projects.guest-links.send');
        Route::post('/guest-links/{link}/revoke', [App\Http\Controllers\ProjectGuestLinkController::class, 'revoke'])->name('projects.guest-links.revoke');
    });

    Route::middleware(['can:SolenAssist', 'throttle:ai_chat'])->group(function () {
        Route::get('/ai-chat', [AiChatController::class, 'index'])->name('ai-chat.index');
        Route::post('/ai-chat/send', [AiChatController::class, 'send'])->middleware('ai.daily.limit')->name('ai-chat.send');
        Route::post('/ai-chat/{chat}/retry', [AiChatController::class, 'retry'])->middleware('ai.daily.limit')->name('ai-chat.retry');
        Route::post('/ai-chat/messages/{message}/feedback', [AiChatController::class, 'feedback'])->name('ai-chat.feedback');
        Route::get('/ai-chat/messages/{message}/export/{format}', [AiChatController::class, 'export'])->whereIn('format', ['csv', 'pdf'])->name('ai-chat.export');
        Route::patch('/ai-chat/{chat}', [AiChatController::class, 'rename'])->name('ai-chat.rename');
        Route::delete('/ai-chat/{chat}', [AiChatController::class, 'destroy'])->name('ai-chat.destroy');
        Route::get('/ai-chat/{chat}', [AiChatController::class, 'show'])->name('ai-chat.show');
    });

    Route::get('/dashboard', [App\Http\Controllers\HomeController::class, 'dashboard'])
        ->middleware('check.admin')
        ->name('dashboard');

    Route::get('/admin-dashboard', AdminDashboard::class)
        ->middleware('role:Super Admin')
        ->name('admin.dashboard');
    /* ADMIN ROUTES */
    Route::group(['middleware' => ['role:Super Admin']], function () {
        Route::get('register/{id?}', [App\Http\Controllers\Auth\RegisteredUserController::class, 'create'])->name('get.register');
        Route::post('store-user', [App\Http\Controllers\Auth\RegisteredUserController::class, 'store'])->name("store.register");
        Route::post('update-user', [App\Http\Controllers\Auth\RegisteredUserController::class, 'update'])->name("update.user");
        Route::post('delete-user', [App\Http\Controllers\Auth\RegisteredUserController::class, 'delete'])->name("delete.user");

        Route::get('role/{id?}', [App\Http\Controllers\RoleController::class, 'index'])->name('role');
        Route::post('save-role', [App\Http\Controllers\RoleController::class, 'store'])->name('save.role');
        Route::post('update-role', [App\Http\Controllers\RoleController::class, 'update'])->name('update.role');
        Route::post('delete-role', [App\Http\Controllers\RoleController::class, 'delete'])->name('delete.role');

        Route::get('permission/{id?}', [App\Http\Controllers\PermissionController::class, 'index'])->name('permission');
        Route::post('save-permission', [App\Http\Controllers\PermissionController::class, 'store'])->name('permission.store');
        Route::post('update-permission', [App\Http\Controllers\PermissionController::class, 'update'])->name('update.permission');
        Route::post('delete-permission', [App\Http\Controllers\PermissionController::class, 'delete'])->name('permission.delete');

        Route::get('role-permission/{id?}', [App\Http\Controllers\PermissionController::class, 'rolePermission'])->name('role.permission');
        Route::post('store-permission', [App\Http\Controllers\PermissionController::class, 'storeRolePermission'])->name('store.permission');
        Route::post('update-role-permission', [App\Http\Controllers\PermissionController::class, 'updateRolePermission'])->name('update.role.permission');
        Route::post('delete-role-permission', [App\Http\Controllers\PermissionController::class, 'deleteRolePermission'])->name('delete.role.permission');

        Route::get('user-permission/{id?}', [App\Http\Controllers\PermissionController::class, 'userPermission'])->name('user.permission');
        Route::post('store-user-permission', [App\Http\Controllers\PermissionController::class, 'storeUserPermission'])->name('store.user.permission');
        Route::post('update-user-permission', [App\Http\Controllers\PermissionController::class, 'updateUserPermission'])->name('update.user.permission');
        Route::post('delete-user-permission', [App\Http\Controllers\PermissionController::class, 'deleteUserPermission'])->name('delete.user.permission');

        Route::resource('tasks', TaskController::class);
    });

    /* ZONES - the funding-side pipeline. The board is a fragment of the
       projects page's Zones tab; `zones.index` only redirects there. */
    Route::middleware('can:View Zones')->group(function () {
        Route::get('zones', [ZoneController::class, 'index'])->name('zones.index');
        Route::get('zones/board', [ZoneController::class, 'board'])->name('zones.board');
        Route::post('zones/move', [ZoneController::class, 'move'])->name('zones.move');
        Route::get('zones/move-fields', [ZoneController::class, 'moveFields'])->name('zones.move-fields');
        Route::post('zones/fields', [ZoneController::class, 'fields'])->name('zones.fields');
        Route::post('zones/assign', [ZoneController::class, 'assign'])->name('zones.assign');
    });

    /* SOLAR QUOTES - what visitors sized and submitted on the public Solar Quote
       tool (routes/solar-quote.php, docs/solar-quote.md). */
    Route::middleware('can:Solar Quotes')->group(function () {
        Route::get('solar-quotes', [App\Http\Controllers\SolarQuoteLeadController::class, 'index'])->name('solar-quotes.index');
        Route::get('solar-quotes/{solarQuote}', [App\Http\Controllers\SolarQuoteLeadController::class, 'show'])->name('solar-quotes.show');
        Route::put('solar-quotes/{solarQuote}', [App\Http\Controllers\SolarQuoteLeadController::class, 'update'])->name('solar-quotes.update');
        Route::get('solar-quotes/{solarQuote}/bills/{bill}', [App\Http\Controllers\SolarQuoteLeadController::class, 'bill'])->name('solar-quotes.bill');
    });

    /* TRANSACTION PORTAL - money in and out, week by week. Each section has its
       own permission on top of this one; the controller checks it per row. */
    Route::middleware('can:View Transaction Portal')->group(function () {
        Route::get('transaction-portal', [App\Http\Controllers\TransactionPortalController::class, 'index'])->name('transaction-portal.index');
        Route::get('transaction-portal/data', [App\Http\Controllers\TransactionPortalController::class, 'data'])->name('transaction-portal.data');
        Route::get('transaction-portal/export', [App\Http\Controllers\TransactionPortalController::class, 'export'])->name('transaction-portal.export');
        Route::post('transaction-portal/settle', [App\Http\Controllers\TransactionPortalController::class, 'settle'])->name('transaction-portal.settle');
        Route::post('transaction-portal/reopen', [App\Http\Controllers\TransactionPortalController::class, 'reopen'])->name('transaction-portal.reopen');
        Route::post('transaction-portal/remove-payment', [App\Http\Controllers\TransactionPortalController::class, 'removePayment'])->name('transaction-portal.remove-payment');
        Route::get('transaction-portal/projects', [App\Http\Controllers\TransactionPortalController::class, 'projects'])->name('transaction-portal.projects');
        Route::post('transaction-portal/store', [App\Http\Controllers\TransactionPortalController::class, 'store'])->name('transaction-portal.store');
        Route::post('transaction-portal/pay-run', [App\Http\Controllers\TransactionPortalController::class, 'payRun'])->name('transaction-portal.pay-run');
        Route::get('transaction-portal/search', [App\Http\Controllers\TransactionPortalController::class, 'search'])->name('transaction-portal.search');
        Route::get('transaction-portal/duplicates', [App\Http\Controllers\TransactionPortalController::class, 'duplicates'])->name('transaction-portal.duplicates');
        Route::post('transaction-portal/delete-received', [App\Http\Controllers\TransactionPortalController::class, 'deleteReceived'])->name('transaction-portal.delete-received');

        // Import account transactions from a spreadsheet: upload -> preview -> import.
        Route::middleware('can:Account Transactions Edit')->group(function () {
            Route::get('transaction-portal/import', [App\Http\Controllers\TransactionPortalImportController::class, 'create'])->name('transaction-portal.import');
            Route::post('transaction-portal/import/preview', [App\Http\Controllers\TransactionPortalImportController::class, 'preview'])->name('transaction-portal.import.preview');
            Route::post('transaction-portal/import', [App\Http\Controllers\TransactionPortalImportController::class, 'store'])->name('transaction-portal.import.store');
            Route::get('transaction-portal/import/template', [App\Http\Controllers\TransactionPortalImportController::class, 'template'])->name('transaction-portal.import.template');
        });
    });

    // The only way into the employee screens is the sidebar link, which is
    // wrapped in @can('View Employees'). get-employees-with-department is left
    // out of the group on purpose: the projects list calls it to fill the
    // assignment dropdown, and every role uses that page.
    Route::resource('employees', EmployeeController::class)->middleware('can:View Employees');
    // The customer index view already gates its buttons with these permissions —
    // Create/Edit belong to Manager (and Super Admin through the Gate::before),
    // Delete to Super Admin alone. The routes now hold the same line, so the id
    // in the URL is no longer the only thing standing in front of them.
    // customers/create must be declared before the resource, or customers/{customer}
    // swallows it and the create screen 404s.
    // The customer / intake forms' live duplicate check (name, email, phone).
    // Declared before the resource for the same reason as customers/create; the
    // controller holds the permission line (create or edit customer, or intake).
    Route::get('customers/same-name-check', App\Http\Controllers\SameNameCheckController::class)->name('customers.same-name-check');
    Route::middleware('can:Create Customer')->group(function () {
        Route::get('customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
    });
    Route::middleware('can:Edit Customer')->group(function () {
        Route::get('customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::patch('customers/{customer}', [CustomerController::class, 'update']);
    });
    Route::middleware('can:Delete Customer')->group(function () {
        Route::delete('customers/{customer}', [CustomerController::class, 'destroy'])->name('customers.destroy');
        Route::post('delete-customer', [CustomerController::class, 'destroy'])->name('delete.customer');
    });
    Route::resource('customers', CustomerController::class)->only(['index', 'show']);
    Route::resource('intake-form', IntakeFormController::class);
    Route::resource('projects', ProjectController::class)->except(['show']);
    // The rest of the operations catalogue. Every one of these is linked from the
    // same @can('User Management') menu block as the OperationController screens,
    // and module/labor/office costs are internal cost data — the same figures the
    // redline page holds.
    Route::middleware('can:User Management')->group(function () {
        Route::resource('module-types', ModuleTypeController::class);
        Route::resource('office-costs', OfficeCostController::class);
        Route::resource('labor-costs', LaborCostController::class);

        // Payees: who an account transaction / finance milestone is paid to.
        Route::get('payees/{id?}', [App\Http\Controllers\PayeeController::class, 'index'])->whereNumber('id')->name('payees.index');
        Route::post('payees', [App\Http\Controllers\PayeeController::class, 'store'])->name('payees.store');
        Route::put('payees/{payee}', [App\Http\Controllers\PayeeController::class, 'update'])->name('payees.update');
        Route::post('payees/{payee}/toggle', [App\Http\Controllers\PayeeController::class, 'toggle'])->name('payees.toggle');
        Route::delete('payees/{payee}', [App\Http\Controllers\PayeeController::class, 'destroy'])->name('payees.destroy');

        Route::resource('tools', ToolController::class);
        Route::get('tools-index/{id?}', [App\Http\Controllers\ToolController::class, 'index'])->name('tools.manage');
        Route::post('tools-delete', [App\Http\Controllers\ToolController::class, 'toolDelete'])->name('tools.delete');
    });

    Route::post('get-employees-with-department', [App\Http\Controllers\EmployeeController::class, 'getDepartmentEmployees'])->name('get.employee.department');

    // The pricing an inverter or a loan carries is internal: these return base
    // cost, dealer fee and APR figures as JSON. The screens that read them are
    // the customer create/edit forms and the Super-Admin-only redline page, so
    // the endpoints ask for the same permissions the forms do — otherwise the
    // page is locked and its numbers are one POST away. get-adders stays open:
    // the project page uses it too.
    Route::middleware('permission:Create Customer|Edit Customer')->group(function () {
        Route::post('get-finance-option-by-id', [App\Http\Controllers\CustomerController::class, 'getFinanceOptionById'])->name('get.finance.option.by.id');
        Route::post('get-loan-terms', [App\Http\Controllers\CustomerController::class, 'getLoanTerms'])->name('get.loan.terms');
        Route::post('get-loan-aprs', [App\Http\Controllers\CustomerController::class, 'getLoanAprs'])->name('get.loan.aprs');
        Route::post('get-dealer-fee', [App\Http\Controllers\CustomerController::class, 'getDealerFee'])->name('get.dealer.fee');
        Route::post('get-redline-cost', [App\Http\Controllers\CustomerController::class, 'getRedlineCost'])->name('get.redline.cost');
        Route::post('get-module-types', [App\Http\Controllers\CustomerController::class, 'getModulTypevalue'])->name('get.module.types');
    });
    Route::post('get-sub-adders', [App\Http\Controllers\CustomerController::class, 'getSubAdders'])->name('get.sub.adders');
    Route::post('get-adders', [App\Http\Controllers\CustomerController::class, 'getAdderDetails'])->name('get.adders');
    // delete-customer is defined above, inside the 'can:Delete Customer' group.
    Route::post('delete-intake-form', [App\Http\Controllers\IntakeFormController::class, 'destroy'])->name('delete.intake-form');
    Route::post('get-sales-partner-users', [App\Http\Controllers\CustomerController::class, 'getSalesPartnerUsers'])->name('get.salespartnets.users');
    Route::post('get-sub-contractor-users', [App\Http\Controllers\CustomerController::class, 'getSubContractorUsers'])->name('get.subcontractors.users');

    Route::post('send-email', [App\Http\Controllers\CustomerController::class, 'sendEmail'])->name("send.email");

    Route::post('project-list', [App\Http\Controllers\ProjectController::class, 'getProjectList'])->name('projects.list');
    Route::post('get-sub-departments', [App\Http\Controllers\ProjectController::class, 'getSubDepartments'])->name('get.sub.departments');
    // Route::post('projects-move', [App\Http\Controllers\ProjectController::class, 'projectMove'])->name('projects.move'); // OLD Should be remove in Future
    Route::post('move-project', [App\Http\Controllers\ProjectController::class, 'moveProject'])->name('move.project'); // NEW
    Route::post('project-call-logs', [App\Http\Controllers\ProjectController::class, 'saveCallLogs'])->name('projects.call.logs');
    Route::post('project-call-script', [App\Http\Controllers\ProjectController::class, 'getCallScript'])->name('projects.call.script');
    Route::post('project-email-script', [App\Http\Controllers\ProjectController::class, 'getEmailScript'])->name('projects.email.script');
    Route::post('save-project-files', [App\Http\Controllers\ProjectController::class, 'saveProjectFiles'])->name('projects.files');
    Route::post('projects-adders', [App\Http\Controllers\ProjectController::class, 'projectAdders'])->name('projects.adders');
    Route::post('projects-assign-to-employee', [App\Http\Controllers\ProjectController::class, 'assignTaskToEmployee'])->name('projects.assign');
    Route::post('projects-design-details', [App\Http\Controllers\ProjectController::class, 'storeDesignDetails'])->name('projects.design-details');
    Route::post('projects-status', [App\Http\Controllers\ProjectController::class, 'projectStatus'])->name('projects.status');
    Route::get('projects-list', [App\Http\Controllers\ProjectController::class, 'getProjects'])->name('projects');
    Route::post('get-departments-fields', [App\Http\Controllers\ProjectController::class, 'getDepartmentFields'])->name('get.departments.fields');
    Route::post('save-department-notes', [App\Http\Controllers\ProjectController::class, 'saveDepartmentNotes'])->name('department.notes');
    Route::post('delete-file', [App\Http\Controllers\ProjectController::class, 'deleteFile'])->name('delete.file');
    Route::post('project-accept-file', [App\Http\Controllers\ProjectController::class, 'projectAcceptance'])->name('project.accept.file');
    Route::get('/pdf/{id}', [App\Http\Controllers\ProjectController::class, 'generatePDF'])->name('generate.pdf.file');
    Route::post('action-project-acceptance', [App\Http\Controllers\ProjectController::class, 'actionProjectAcceptance'])->name('action.project.acceptance');
    Route::post('toggle-adders-lock', [App\Http\Controllers\ProjectController::class, 'toggleAddersLock'])->name('toggle.adders.lock');
    Route::post('update-followup-status', [App\Http\Controllers\ProjectController::class, 'updateFollowUpStatus'])->name('followup.status.update');
    Route::post('document-followup/update', [App\Http\Controllers\DocumentFollowUpController::class, 'update'])->name('document.followup.update');
    Route::post('upcoming-ahj/remove', [App\Http\Controllers\UpcomingAhjController::class, 'remove'])->name('upcoming.ahj.remove');
    Route::post('upcoming-ahj/restore', [App\Http\Controllers\UpcomingAhjController::class, 'restore'])->name('upcoming.ahj.restore');
    // A mention's email/bell link: opens the project and lends the mentioned
    // user their own department's Notes and Files (signed, 7 days).
    Route::get('/projects/mention-link/{mention}', App\Http\Controllers\ProjectMentionLinkController::class)->name('projects.mention-link');
    Route::get('/projects/{project}/redesign', [App\Http\Controllers\ProjectController::class, 'show'])->name('projects.show-redesign');
    Route::get('/projects/{project}/{ghost?}', [App\Http\Controllers\ProjectController::class, 'show'])->name('projects.show');

    // SERVICE TICKETS
    Route::post('service-tickets', [App\Http\Controllers\ServiceTicketController::class, 'store'])->name('service-tickets.store');
    Route::put('service-tickets/{ticket}', [App\Http\Controllers\ServiceTicketController::class, 'update'])->name('service-tickets.update');
    Route::post('service-tickets/{ticket}/comment', [App\Http\Controllers\ServiceTicketController::class, 'addComment'])->name('service-tickets.comment');
    Route::delete('service-tickets/files/{file}', [App\Http\Controllers\ServiceTicketController::class, 'deleteFile'])->name('service-tickets.files.delete');
    Route::get('service-tickets/{ticket}/details', [App\Http\Controllers\ServiceTicketController::class, 'showDetails'])->name('service-tickets.details');
    Route::get('service-tickets/{ticket}/admin-details', [App\Http\Controllers\ServiceTicketController::class, 'showAdminDetails'])->name('service-tickets.admin-details');
    Route::get('service-dashboard', [App\Http\Controllers\ServiceTicketController::class, 'dashboard'])->name('service.dashboard');
    Route::get('service-admin-dashboard', [App\Http\Controllers\ServiceTicketController::class, 'adminDashboard'])->name('service.admin.dashboard');

    // SITE SURVEYS
    Route::get('site-surveys/schedule/{project}', [App\Http\Controllers\SiteSurveyController::class, 'showScheduleForm'])->name('site-surveys.schedule.form');
    Route::post('site-surveys/available-slots', [App\Http\Controllers\SiteSurveyController::class, 'getAvailableSlots'])->name('site-surveys.available-slots');
    Route::post('site-surveys/schedule', [App\Http\Controllers\SiteSurveyController::class, 'scheduleSurvey'])->name('site-surveys.schedule');
    Route::post('site-surveys/{survey}/start', [App\Http\Controllers\SiteSurveyController::class, 'startSurvey'])->name('site-surveys.start');
    Route::post('site-surveys/{survey}/complete', [App\Http\Controllers\SiteSurveyController::class, 'completeSurvey'])->name('site-surveys.complete');
    Route::post('site-surveys/update-location', [App\Http\Controllers\SiteSurveyController::class, 'updateLocation'])->name('site-surveys.update-location');
    Route::get('api/technician/surveys', [App\Http\Controllers\SiteSurveyController::class, 'getTechnicianSurveys'])->name('api.technician.surveys');
    Route::get('technician/surveys', function () {
        return view('site-surveys.technician-app');
    })->name('technician.surveys');

    // TEST ROUTE - GOOGLE CALENDAR
    // Route::get('test-google-calendar', [App\Http\Controllers\SiteSurveyController::class, 'testCalendarIntegration']);

    // ADDERS CONTROLLER
    Route::post('adders-store', [App\Http\Controllers\AdderController::class, 'store'])->name('adders.store');
    // adders-store and adders-remove are the project page's own adder controls,
    // which every role uses, so they stay open. There is no adders-update here:
    // the name is declared again further down inside the operations group, and
    // that later declaration is the one Laravel keeps.
    Route::post('adders-remove', [App\Http\Controllers\AdderController::class, 'destroy'])->name('adders.remove');

    // The whole operations catalogue — departments, finance options, dealer fees,
    // internal redline costs, partners, scripts — sits behind 'User Management',
    // the same permission the sidebar already uses to decide whether to show this
    // menu at all. Until now only the menu was hidden: any signed-in user could
    // still POST to these endpoints and create a department or read internal cost
    // rates. (Super Admin passes through the Gate::before in AuthServiceProvider.)
    // One window for the Operations screens. It opens the same pages, behind the
    // same permission; see config/operations_console.php.
    Route::get('operations', [App\Http\Controllers\OperationsConsoleController::class, 'index'])
        ->middleware('can:User Management')
        ->name('operations.console');

    Route::controller(OperationController::class)->middleware('can:User Management')->group(function () {
        // REDLINE COST
        Route::get('/view-redline-cost/{id?}', 'changeRedlineCostView')->name("view-redline-cost");
        Route::post('/get-redlines-cost', 'getRedlineCostByInverter')->name("get-redline-cost");
        Route::post('/redlinecost-store', 'redlineStore')->name("redlinecost.store");
        Route::post('/redlinecost-update', 'redlineUpdate')->name("redlinecost.update");
        Route::post('/redlinecost-delete', 'redlineDelete')->name("redlinecost.delete");

        // DEALER FEE
        Route::get('/view-dealer-fee/{id?}', 'dealerFeeView')->name("view-dealer-fee");
        Route::post('/dealerfee-store', 'dealerFeeStore')->name("dealerfee.store");
        Route::post('/dealerfee-update', 'dealerFeeUpdate')->name("dealerfee.update");
        Route::post('/dealerfee-delete', 'dealerFeeDelete')->name("dealerfee.delete");
        Route::post('/get-fianance-option', 'getFinanceOption')->name("finance.option");

        // ADDERS VIEW
        Route::get('/view-adder/{id?}', 'addersView')->name("view-adders");
        Route::post('/adder-store', 'addersStore')->name("adder.store");
        Route::post('/adders-update', 'addersUpdate')->name("adders.update");
        Route::post('/adders-delete', 'addersDelete')->name("adders.delete");
        Route::post('/get-sub-types', 'getSubTypes')->name("get.sub.types");

        // ADDERS TYPE VIEW
        Route::get('/view-adder-type/{id?}', 'addersTypeView')->name("view.adder.types");
        Route::post('/adders-type-store', 'addersTypeStore')->name("adder.type.store");
        Route::post('/adders-type-update', 'addersTypeUpdate')->name("adder.type.update");
        Route::post('/adders-type-delete', 'addersTypeDelete')->name("adder.type.delete");

        // UTILITY COMPANY
        Route::get('/view-utility-company/{id?}', 'utilityCompanyView')->name("view.utility.types");
        Route::post('/utility-company-store', 'utilityCompanyStore')->name("utility.type.store");
        Route::post('/utility-company-update', 'utilityCompanyUpdate')->name("utility.type.update");
        Route::post('/utility-company-delete', 'utilityCompanyDelete')->name("utility.type.delete");

        // DEPARTMENTS
        Route::get('/view-departments/{id?}', 'departmentList')->name("departments.list");
        Route::post('/department-store', 'departmentStore')->name("department.store");
        Route::post('/department-update', 'departmentUpdate')->name("department.update");
        Route::post('/department-delete', 'departmentDelete')->name("department.delete");

        // SUB DEPARTMENTS
        Route::get('/view-sub-departments/{id?}', 'subDepartmentList')->name("sub.departments.list");
        Route::post('/sub-department-store', 'subDepartmentStore')->name("sub.department.store");
        Route::post('/sub-department-update', 'subDepartmentUpdate')->name("sub.department.update");
        Route::post('/sub-department-delete', 'subDepartmentDelete')->name("sub.department.delete");

        // FINANCE OPTION VIEW
        Route::get('/view-finance-option/{id?}', 'financeOptionView')->name("finance.option.types");
        Route::post('/finance-option-store', 'financeOptionStore')->name("finance.option.store");
        Route::post('/finance-option-update', 'financeOptionUpdate')->name("finance.option.update");
        Route::post('/finance-option-delete', 'financeOptionDelete')->name("finance.option.delete");
        Route::post('/finance-milestone-payee-store', 'financeMilestonePayeeStore')->name("finance.milestone.payee.store");
        Route::post('/finance-milestone-recipient-store', 'financeMilestoneRecipientStore')->name("finance.milestone.recipient.store");
        Route::post('/finance-milestone-recipient-update', 'financeMilestoneRecipientUpdate')->name("finance.milestone.recipient.update");
        Route::post('/finance-milestone-recipient-delete', 'financeMilestoneRecipientDelete')->name("finance.milestone.recipient.delete");
        Route::post('/finance-milestone-email-mode-update', 'financeMilestoneEmailModeUpdate')->name("finance.milestone.email.mode.update");

        // SALES PARTNERS VIEW
        Route::get('/sales-partner-type/{id?}', 'salesPartnerView')->name("sales.partner.types");
        Route::post('/sales-partner-store', 'salesPartnerStore')->name("sales.partner.store");
        Route::post('/sales-partner-update', 'salesPartnerUpdate')->name("sales.partner.update");
        Route::post('/sales-partner-delete', 'salesPartnerDelete')->name("sales.partner.delete");
        Route::post('/sales-partner-overwrite-prices', 'salesPartnerOverwriteCost')->name("sales.partner.overwrite.prices");

        // SUB-CONTRACTORS VIEW
        Route::get('/sub-contractor-type/{id?}', 'subContractorView')->name("sub.contractor");
        Route::post('/sub-contractor-store', 'subContractorStore')->name("sub.contractor.store");
        Route::post('/sub-contractor-update', 'subContractorUpdate')->name("sub.contractor.update");
        Route::post('/sub-contractor-delete', 'subContractorDelete')->name("sub.contractor.delete");

        // CALL SCRIPTS
        Route::get('/view-call-types/{id?}', 'callTypeList')->name("call.types.list");
        Route::post('/call-types-store', 'callTypeStore')->name("call.types.store");
        Route::post('/call-types-update', 'callTypeUpdate')->name("call.types.update");
        Route::post('/call-types-delete', 'callTypeDelete')->name("call.types.delete");
        Route::get('/view-call-scripts/{id?}', 'callScriptList')->name("call.scripts.list");
        Route::post('/call-scripts-store', 'callScriptStore')->name("call.scripts.store");
        Route::post('/call-scripts-update', 'callScriptUpdate')->name("call.scripts.update");
        Route::post('/call-scripts-delete', 'callScriptDelete')->name("call.scripts.delete");

        // Email SCRIPTS
        Route::get('/view-email-types/{id?}', 'emailTypeList')->name("email.types.list");
        Route::post('/email-types-store', 'emailTypeStore')->name("email.types.store");
        Route::post('/email-types-update', 'emailTypeUpdate')->name("email.types.update");
        Route::post('/email-types-delete', 'emailTypeDelete')->name("email.types.delete");
        Route::get('/view-email-scripts/{id?}', 'emailScriptList')->name("email.scripts.list");
        Route::post('/email-scripts-store', 'emailScriptStore')->name("email.scripts.store");
        Route::post('/email-scripts-update', 'emailScriptUpdate')->name("email.scripts.update");
        Route::post('/email-scripts-delete', 'emailScriptDelete')->name("email.scripts.delete");
        Route::post('/notification-template-update', 'notificationTemplateUpdate')->name("notification.template.update");
        Route::post('/notification-template-reset', 'notificationTemplateReset')->name("notification.template.reset");

        // LOAN TERM VIEW
        Route::get('/view-loan-term/{id?}', 'loanTermView')->name("loan.term");
        Route::post('/loan-term-store', 'loanTermStore')->name("loan.term.store");
        Route::post('/loan-term-update', 'loanTermUpdate')->name("loan.term.update");
        Route::post('/loan-term-delete', 'loanTermDelete')->name("loan.term.delete");
    });

    // ASSIGN DEPARTMENT
    Route::controller(App\Http\Controllers\AssignDepartmentController::class)->middleware('can:User Management')->group(function () {
        Route::get('/assign-department/{id?}', 'index')->name('assign-department.index');
        Route::post('/assign-department-store', 'store')->name('assign-department.store');
        Route::post('/assign-department-update', 'update')->name('assign-department.update');
        Route::post('/assign-department-delete', 'destroy')->name('assign-department.destroy');
    });

    Route::controller(InverterTypeController::class)->middleware('can:User Management')->group(function () {
        Route::get('/view-inverter-type/{id?}', 'inverterTypeIndex')->name("view-inverter-type");
        Route::post('/inverter-type-store', 'inverterTypeStore')->name("inverter.type.store");
        Route::post('/inverter-type-update', 'inverterTypeUpdate')->name("inverter.type.update");
        Route::post('/inverter-type-delete', 'inverterTypeDelete')->name("inverter.type.delete");
    });

    // Each report is reached from one sidebar link, and each of those links is
    // already wrapped in its own @can — the export routes are then linked from
    // inside the report page itself. The routes ask for the same permission the
    // link does, so nobody's menu changes; without this, profitability, override
    // and transaction figures were a URL away for any signed-in user, exports
    // included.
    Route::controller(ReportController::class)->group(function () {
        Route::middleware('can:Profitability Report')->group(function () {
            Route::get('/reports-profilt', 'profitabilityReport')->name("reports.profit");
            Route::post('/reports-profilt', 'getProfitabilityReport');
            Route::get('/profitable-report-excel-export/{from}/{to}', 'getProfitableReportExport')->name("profitable.report.excel.export");
            Route::get('/profitable-report-pdf-export/{from}/{to}', 'getProfitableReportPdfExport')->name("profitable.report.pdf.export");
        });

        // FORECAST REPORT
        Route::middleware('can:Forecast Report')->group(function () {
            Route::get('/forecast-report', 'forecastReport')->name("forecast.report");
            Route::post('/forecast-report', 'getForecastReport');
            Route::get('/forecast-report-excel-export/{from}/{to}', 'getForecastReportExport')->name("forecast.report.excel.export");
            Route::get('/forecast-report-pdf-export/{from}/{to}', 'getForecastReportPdfExport')->name("forecast.report.pdf.export");
        });

        // OVERRIDE REPORT
        Route::middleware('can:Override Report')->group(function () {
            Route::get('/override-report', 'overrideReport')->name("override.report");
            Route::post('/override-report', 'getOverrideReport');
            Route::get('/override-report-excel-export/{salespartner}/{from}/{to}', 'getOverrideReportExport')->name("override.report.excel.export");
            Route::get('/override-report-pdf-export/{salespartner}/{from}/{to}', 'getOverrideReportPdfExport')->name("override.report.pdf.export");
        });

        // TRANSACTION REPORT
        Route::middleware('can:Transaction Report')->group(function () {
            Route::get('/transaction-report', 'transactionReport')->name("get.transaction.report");
            Route::post('/transaction-report', 'postTransactionReport')->name("transaction.report");
            Route::get('/transaction-report-excel-export/{start_date?}/{end_date?}', 'exportTransactionReportExcel')->name("transaction.report.excel.export");
            Route::get('/transaction-report-pdf-export/{start_date?}/{end_date?}', 'exportTransactionReportPdf')->name("transaction.report.pdf.export");
        });

        // The builder and runner links are already wrapped in @can('Report
        // Builder') in the sidebar, so the routes ask for the same permission -
        // the menu does not change for anyone, but the finance columns these
        // screens can report on are no longer a URL away for any signed-in user.
        Route::middleware('can:Report Builder')->group(function () {
            //  Route::get("dynamic-report","DynamicReport");
            Route::get("dynamic-report", DynamicReport::class);
            Route::get("report-builder", DynamicReportBuilder::class)->name("report-builder");
            Route::get("report-runner", ReportRunner::class)->name("report-runner");
            Route::get("dynamic-report-builder", DynamicReportBuilder::class)->name("dynamic-report-builder");
        });
    });

    Route::controller(AuroraController::class)->group(function () {
        Route::get('/get-aurora-projects', 'index')->name("aurora.projects");
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/logout', [ProfileController::class, 'logout'])->name('profile.logout');

    // NOTIFICATIONS
    Route::get('/notifications', [App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/mark-all-read', [App\Http\Controllers\NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
    Route::post('/notifications/{id}/mark-read', [App\Http\Controllers\NotificationController::class, 'markAsReadOnly'])->name('notifications.mark-read-only');
    Route::get('/notifications/{id}/mark-read', [App\Http\Controllers\NotificationController::class, 'markAsRead'])->name('notifications.mark-read');

    Route::get('tickets', [App\Http\Controllers\NewTicketController::class, 'index'])->name("tickets");
    Route::post('change-ticket-status', [App\Http\Controllers\NewTicketController::class, 'changeStatus'])->name("change.ticket.status");

    // IMAP SETUP
    Route::get('fetch-emails', [App\Http\Controllers\ImapController::class, 'fetchEmails']);
    Route::post('show-emails', [App\Http\Controllers\ImapController::class, 'showEmails'])->name("show.emails");
    Route::post('fetch-emails', [App\Http\Controllers\ImapController::class, 'fetchDepartmentMails'])->name("fetch.emails");
});

// Start impersonation — only Super Admins
Route::middleware(['web', 'auth', 'role:Super Admin'])
    ->get('/impersonate/take/{id}', [ImpersonateController::class, 'take'])
    ->name('impersonate');

// Stop impersonation — available only when impersonating
Route::middleware(['web', 'auth'])
    ->get('/impersonate/leave', [ImpersonateController::class, 'leave'])
    ->name('impersonate.leave');

require __DIR__ . '/auth.php';
