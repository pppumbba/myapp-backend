<?php

use App\Http\Controllers\Api\V1\AccessController;
use App\Http\Controllers\Api\V1\AccessListController;
use App\Http\Controllers\Api\V1\ApiClientController;
use App\Http\Controllers\Api\V1\AppImageController;
use App\Http\Controllers\Api\V1\AssistantController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AvatarController;
use App\Http\Controllers\Api\V1\BankController;
use App\Http\Controllers\Api\V1\BatchController;
use App\Http\Controllers\Api\V1\ChartController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\ContentController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerInviteController;
use App\Http\Controllers\Api\V1\DesignImportsController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\EBarimtController;
use App\Http\Controllers\Api\V1\ExcelImportController;
use App\Http\Controllers\Api\V1\ExcelStructureController;
use App\Http\Controllers\Api\V1\ExchangeRatesController;
use App\Http\Controllers\Api\V1\GeneralLedgerController;
use App\Http\Controllers\Api\V1\GoogleAuthController;
use App\Http\Controllers\Api\V1\GridWidgetViewController;
use App\Http\Controllers\Api\V1\Integration\RecordController as IntegrationRecordController;
use App\Http\Controllers\Api\V1\Integration\ResourceController as IntegrationResourceController;
use App\Http\Controllers\Api\V1\Integration\WebhookController as IntegrationWebhookController;
use App\Http\Controllers\Api\V1\IntegrationsController;
use App\Http\Controllers\Api\V1\LanguageController;
use App\Http\Controllers\Api\V1\Market\BidController;
use App\Http\Controllers\Api\V1\Market\CategoryController;
use App\Http\Controllers\Api\V1\Market\CompanyController;
use App\Http\Controllers\Api\V1\Market\ContractController;
use App\Http\Controllers\Api\V1\Market\DanController;
use App\Http\Controllers\Api\V1\Market\EscrowController;
use App\Http\Controllers\Api\V1\Market\EvaluationController;
use App\Http\Controllers\Api\V1\Market\FeeController;
use App\Http\Controllers\Api\V1\Market\NegotiationController;
use App\Http\Controllers\Api\V1\Market\PaymentController;
use App\Http\Controllers\Api\V1\Market\ReviewController;
use App\Http\Controllers\Api\V1\Market\TenderApplicationController;
use App\Http\Controllers\Api\V1\Market\TenderController;
use App\Http\Controllers\Api\V1\MatrixController;
use App\Http\Controllers\Api\V1\MenuStyleController;
use App\Http\Controllers\Api\V1\MetaActionController;
use App\Http\Controllers\Api\V1\MetaController;
use App\Http\Controllers\Api\V1\MetaCopyController;
use App\Http\Controllers\Api\V1\MetaDataController;
use App\Http\Controllers\Api\V1\MetaLibraryController;
use App\Http\Controllers\Api\V1\MetaParamController;
use App\Http\Controllers\Api\V1\MetaStructureController;
use App\Http\Controllers\Api\V1\MetaTransferController;
use App\Http\Controllers\Api\V1\MetaTypeController;
use App\Http\Controllers\Api\V1\MetaUsageController;
use App\Http\Controllers\Api\V1\MetaVersionController;
use App\Http\Controllers\Api\V1\MobileController;
use App\Http\Controllers\Api\V1\MyAiKeyController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\NotificationRuleController;
use App\Http\Controllers\Api\V1\PageController;
use App\Http\Controllers\Api\V1\PatchController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\PlatformController;
use App\Http\Controllers\Api\V1\ProcessFlowController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicSiteController;
use App\Http\Controllers\Api\V1\QueryDesignController;
use App\Http\Controllers\Api\V1\RecordLogController;
use App\Http\Controllers\Api\V1\RecordPaymentsController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\RoleWorkspaceController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\ScreenController;
use App\Http\Controllers\Api\V1\ScriptRunController;
use App\Http\Controllers\Api\V1\SessionValueController;
use App\Http\Controllers\Api\V1\SheetSyncsController;
use App\Http\Controllers\Api\V1\SiteController;
use App\Http\Controllers\Api\V1\SiteDeskController;
use App\Http\Controllers\Api\V1\SocialWebhookController;
use App\Http\Controllers\Api\V1\StageQueryController;
use App\Http\Controllers\Api\V1\StructureController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\ThemeController;
use App\Http\Controllers\Api\V1\TranslationController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WhatsAppTemplatesController;
use App\Http\Controllers\Api\V1\WidgetController;
use App\Http\Controllers\Api\V1\WorkflowController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

// Signing up: a link emailed to the address opens the rest of sign-up (AuthController, SignUpLinks).
Route::post('/register/link', [AuthController::class, 'signUpLink'])->middleware(['multi', 'throttle:register']);
Route::post('/register', [AuthController::class, 'register'])->middleware(['multi', 'throttle:register']);
// The link in a set-password email: sets the password and signs in.
Route::post('/set-password', [AuthController::class, 'setPassword'])->middleware('throttle:login');
// Forgot password: emails a link to that same page.
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/auth/providers', [GoogleAuthController::class, 'providers']);
Route::post('/auth/google/exchange', [GoogleAuthController::class, 'exchange'])->middleware('throttle:login');

// Attached files: public ones open for anyone, the rest check the token (ContentController).
Route::get('/contents/{content}', [ContentController::class, 'show'])->whereNumber('content')->middleware('throttle:120,1');

// Pictures kept from Figma and Canva, by company and random uid; Canva's sign-in comes back here (DesignImportsController).
Route::get('/design-images/{customer}/{uid}', [DesignImportsController::class, 'show'])->where('uid', '[A-Za-z0-9]{40}')->middleware('throttle:300,1');
Route::get('/canva/callback', [DesignImportsController::class, 'callback'])->middleware('throttle:30,1');

// Profile pictures: an <img> sends no token, so open to anyone with the (random) name.
Route::get('/avatars/{file}', [AvatarController::class, 'show'])->middleware('throttle:300,1');
// Apps' pictures, the same way.
Route::get('/app-images/{file}', [AppImageController::class, 'show'])->middleware('throttle:300,1');

// The payment provider tells us an invoice changed; we ask the provider again rather than trust it.
// A payment gateway's call that a record form's invoice was paid; it names the company by its code (RecordPaymentsController).
Route::match(['get', 'post'], '/payments/callback/{customer}/{token}', [RecordPaymentsController::class, 'callback'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:60,1');
// Meta's webhook for a company's Facebook Page and Instagram messages (SocialWebhookController).
Route::get('/social/webhook/{customer}/{token}', [SocialWebhookController::class, 'verify'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');
Route::post('/social/webhook/{customer}/{token}', [SocialWebhookController::class, 'receive'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:600,1');
Route::match(['get', 'post'], '/market/payments/{payment}/callback', [PaymentController::class, 'callback'])->whereNumber('payment')->middleware('throttle:60,1');

// Signed in, inside a customer or not yet: the profile and leaving.
Route::middleware(['auth:sanctum', 'customer:optional'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [ProfileController::class, 'show']);
    Route::put('/user', [ProfileController::class, 'update']);
    Route::put('/user/preferences', [ProfileController::class, 'preferences']);
    Route::post('/user/avatar', [AvatarController::class, 'store'])->middleware('throttle:20,1');
    Route::delete('/user/avatar', [AvatarController::class, 'destroy']);
    Route::post('/customers', [CustomerController::class, 'store'])->middleware(['multi', 'throttle:customers']);
    Route::post('/customers/join', [CustomerController::class, 'join'])->middleware(['multi', 'throttle:customers-join']);
    Route::post('/customers/{customer}/use', [CustomerController::class, 'use'])->whereNumber('customer');
    Route::get('/me/customers', [CustomerController::class, 'mine']);
    Route::put('/me/customers/{customer}', [CustomerController::class, 'rename'])->whereNumber('customer');
    Route::delete('/me/customers/{customer}', [CustomerController::class, 'leave'])->whereNumber('customer');
    Route::get('/platform/customers', [PlatformController::class, 'customers']);
    Route::put('/user/password', [ProfileController::class, 'password'])->middleware('throttle:password');
});

// Everything else runs inside the customer the login token is for (UseCustomer).
Route::middleware(['auth:sanctum', 'customer'])->group(function () {
    // Several changes in one transaction (each runs through its own route and checks).
    Route::post('/batch', BatchController::class);
    Route::get('/meta-types', [MetaTypeController::class, 'index']);
    Route::get('/metas/options', [MetaController::class, 'options']);
    Route::get('/metas/library', [MetaLibraryController::class, 'index']);
    Route::put('/metas/{meta}/star', [MetaLibraryController::class, 'star']);
    Route::delete('/metas/{meta}/star', [MetaLibraryController::class, 'unstar']);
    Route::post('/metas/{meta}/viewed', [MetaLibraryController::class, 'viewed']);
    Route::get('/apps/frequent', [MetaLibraryController::class, 'frequent']);
    Route::get('/metas/{meta}/shares', [MetaLibraryController::class, 'shares']);
    Route::put('/metas/{meta}/shares', [MetaLibraryController::class, 'share']);

    // The market: verifying people (DAN) and the companies they act for (ХУР).
    Route::post('/market/dan/start', [DanController::class, 'start'])->middleware('throttle:login');
    Route::get('/market/me', [DanController::class, 'me']);
    Route::post('/market/companies', [CompanyController::class, 'store']);
    Route::post('/market/companies/{company}/representations', [CompanyController::class, 'requestRepresentation'])->whereNumber('company');
    Route::get('/market/companies/{company}/members', [CompanyController::class, 'members'])->whereNumber('company');
    Route::patch('/market/companies/{company}/members/{member}', [CompanyController::class, 'updateMember'])->whereNumber(['company', 'member']);
    Route::delete('/market/companies/{company}/members/{member}', [CompanyController::class, 'removeMember'])->whereNumber(['company', 'member']);
    Route::post('/market/companies/{company}/invites', [CompanyController::class, 'invite'])->whereNumber('company');
    Route::post('/market/invites/{token}/accept', [CompanyController::class, 'acceptInvite'])->middleware('throttle:30,1');
    Route::get('/market/approvals/{token}', [CompanyController::class, 'approval'])->middleware('throttle:60,1');
    Route::post('/market/approvals/{token}', [CompanyController::class, 'decideApproval'])->middleware('throttle:30,1');
    Route::get('/market/reviews', [ReviewController::class, 'index']);
    Route::get('/market/reviews/{representation}/file', [ReviewController::class, 'file'])->whereNumber('representation');
    Route::post('/market/reviews/{representation}/decide', [ReviewController::class, 'decide'])->whereNumber('representation');
    Route::get('/screens', [ScreenController::class, 'index']);
    Route::get('/market/categories', [CategoryController::class, 'index']);
    Route::post('/market/categories/{category}/follow', [CategoryController::class, 'follow']);
    Route::delete('/market/categories/{category}/follow', [CategoryController::class, 'unfollow']);
    Route::get('/market/tenders', [TenderController::class, 'index']);
    Route::get('/market/tenders/mine', [TenderController::class, 'mine']);
    Route::post('/market/tenders', [TenderController::class, 'store']);
    Route::get('/market/tenders/{tender}', [TenderController::class, 'show']);
    Route::put('/market/tenders/{tender}', [TenderController::class, 'update']);
    Route::post('/market/tenders/{tender}/publish', [TenderController::class, 'publish']);
    Route::post('/market/tenders/{tender}/cancel', [TenderController::class, 'cancel']);
    Route::post('/market/tenders/{tender}/files', [TenderController::class, 'addFile']);
    Route::post('/market/tenders/{tender}/bids', [BidController::class, 'store']);
    Route::get('/market/bids', [BidController::class, 'index']);
    Route::get('/market/bids/{bid}', [BidController::class, 'show']);
    Route::post('/market/bids/{bid}/withdraw', [BidController::class, 'withdraw']);
    Route::get('/market/bids/{bid}/files/{content}', [BidController::class, 'file']);
    Route::get('/market/tenders/{tender}/evaluation', [EvaluationController::class, 'show']);
    Route::post('/market/tenders/{tender}/evaluation/start', [EvaluationController::class, 'start']);
    Route::post('/market/bid-specs/{answer}/override', [EvaluationController::class, 'override']);
    Route::post('/market/tenders/{tender}/award', [EvaluationController::class, 'award']);
    Route::post('/market/bids/{bid}/overturn', [EvaluationController::class, 'overturn']);
    Route::post('/market/tenders/{tender}/shortlist', [NegotiationController::class, 'shortlist']);
    Route::post('/market/tenders/{tender}/final-round', [NegotiationController::class, 'finalRound']);
    Route::post('/market/tenders/{tender}/finish-negotiation', [NegotiationController::class, 'finish']);
    Route::get('/market/bids/{bid}/messages', [NegotiationController::class, 'messages']);
    Route::post('/market/bids/{bid}/messages', [NegotiationController::class, 'message']);
    Route::post('/market/bids/{bid}/revise', [NegotiationController::class, 'revise']);
    Route::get('/market/tenders/{tender}/applications', [TenderApplicationController::class, 'index']);
    Route::post('/market/tenders/{tender}/applications', [TenderApplicationController::class, 'store']);
    Route::post('/market/tender-applications/{application}/decide', [TenderApplicationController::class, 'decide']);
    Route::get('/market/tender-applications/{application}/files/{content}', [TenderApplicationController::class, 'file']);
    Route::get('/market/tender-files/{file}', [TenderController::class, 'file']);
    Route::delete('/market/tender-files/{file}', [TenderController::class, 'deleteFile']);
    Route::get('/market/fees', [FeeController::class, 'index']);
    Route::put('/market/fees', [FeeController::class, 'update']);
    Route::get('/market/contracts', [ContractController::class, 'index']);
    Route::post('/market/contracts', [ContractController::class, 'store']);
    Route::get('/market/contracts/{contract}', [ContractController::class, 'show'])->whereNumber('contract');
    Route::put('/market/contracts/{contract}', [ContractController::class, 'update'])->whereNumber('contract');
    Route::post('/market/contracts/{contract}/cancel', [ContractController::class, 'cancel'])->whereNumber('contract');
    Route::post('/market/contracts/{contract}/sign', [ContractController::class, 'sign'])->whereNumber('contract');
    foreach (['start', 'deliver', 'confirm', 'reject', 'rate'] as $action) {
        Route::post("/market/contracts/{contract}/{$action}", [ContractController::class, $action])->whereNumber('contract');
    }
    Route::get('/market/contracts/{contract}/pdf', [ContractController::class, 'pdf'])->whereNumber('contract');
    Route::post('/market/contracts/{contract}/disputes', [EscrowController::class, 'openDispute'])->whereNumber('contract');
    Route::post('/market/contract-steps/{step}/fund', [EscrowController::class, 'fund'])->whereNumber('step');
    Route::post('/market/contract-steps/{step}/request', [EscrowController::class, 'request'])->whereNumber('step');
    Route::post('/market/contract-steps/{step}/release', [EscrowController::class, 'release'])->whereNumber('step');
    Route::post('/market/contract-steps/{step}/reject-release', [EscrowController::class, 'rejectRelease'])->whereNumber('step');
    Route::get('/market/disputes', [EscrowController::class, 'disputes']);
    Route::post('/market/disputes/{dispute}/decide', [EscrowController::class, 'decide'])->whereNumber('dispute');
    Route::get('/market/payments', [PaymentController::class, 'index']);
    Route::get('/market/payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
    Route::get('/market/payments/{payment}/receipt', [PaymentController::class, 'receipt'])->whereNumber('payment');

    // The signed-in user's own profile.
    Route::put('/user/theme', [ThemeController::class, 'mine']);

    // The current customer's people and invite codes (its admins).
    Route::delete('/customer/members/{user}', [CustomerController::class, 'removeMember'])->whereNumber('user');
    Route::get('/customer/invites', [CustomerInviteController::class, 'index']);
    Route::post('/customer/invites', [CustomerInviteController::class, 'store'])->middleware('multi');
    Route::post('/customer/invites/{invite}/revoke', [CustomerInviteController::class, 'revoke'])->whereNumber('invite');

    // The messenger (polled; see ChatController).
    Route::get('/chats/poll', [ChatController::class, 'poll']);
    Route::get('/chats/realtime', [ChatController::class, 'realtime']);
    Route::get('/chats/people', [ChatController::class, 'people']);
    Route::get('/chats/search', [ChatController::class, 'search']);
    Route::post('/chats/direct', [ChatController::class, 'direct']);
    Route::post('/chats', [ChatController::class, 'store']);
    Route::put('/chats/{chat}', [ChatController::class, 'update'])->whereNumber('chat');
    Route::get('/chats/{chat}/messages', [ChatController::class, 'messages'])->whereNumber('chat');
    Route::post('/chats/{chat}/messages', [ChatController::class, 'send'])->whereNumber('chat');
    Route::post('/chats/{chat}/template', [WhatsAppTemplatesController::class, 'send'])->whereNumber('chat');
    Route::post('/chats/{chat}/read', [ChatController::class, 'read'])->whereNumber('chat');
    Route::post('/chats/{chat}/typing', [ChatController::class, 'typing'])->whereNumber('chat');
    Route::post('/chats/{chat}/members', [ChatController::class, 'addMembers'])->whereNumber('chat');
    Route::delete('/chats/{chat}/members/me', [ChatController::class, 'leave'])->whereNumber('chat');
    // A company's integrations with outside services (admins only).
    Route::get('/integrations', [IntegrationsController::class, 'index']);
    Route::get('/integrations/chats', [IntegrationsController::class, 'chats']);
    Route::get('/integrations/whatsapp', [WhatsAppTemplatesController::class, 'connections']);
    Route::get('/integrations/{integration}/templates', [WhatsAppTemplatesController::class, 'index'])->whereNumber('integration');
    // E-barimt receipts on record forms (EBarimtController).
    Route::get('/integrations/receipts', [EBarimtController::class, 'connections']);
    Route::get('/metas/{meta}/records/{id}/ebarimt', [EBarimtController::class, 'show']);
    Route::post('/metas/{meta}/records/{id}/ebarimt', [EBarimtController::class, 'issue'])->middleware('throttle:20,1');
    Route::get('/metas/{meta}/ebarimt/customer', [EBarimtController::class, 'customer'])->middleware('throttle:30,1');
    Route::post('/ebarimt-receipts/{id}/return', [EBarimtController::class, 'returnReceipt'])->whereNumber('id')->middleware('throttle:20,1');
    // Exchange rates: read by anyone signed in, kept by admins (ExchangeRatesController).
    Route::get('/exchange-rates', [ExchangeRatesController::class, 'index']);
    Route::get('/exchange-rates/rate', [ExchangeRatesController::class, 'rate']);
    Route::post('/exchange-rates', [ExchangeRatesController::class, 'store']);
    Route::delete('/exchange-rates/{id}', [ExchangeRatesController::class, 'destroy'])->whereNumber('id');
    Route::post('/exchange-rates/fetch', [ExchangeRatesController::class, 'fetch'])->middleware('throttle:6,1');
    // Payments on record forms (RecordPaymentsController).
    Route::get('/integrations/payments', [RecordPaymentsController::class, 'gateways']);
    Route::post('/metas/{meta}/records/{id}/payment', [RecordPaymentsController::class, 'open'])->whereNumber('meta')->middleware('throttle:20,1');
    Route::get('/payment-requests/{id}', [RecordPaymentsController::class, 'show'])->whereNumber('id');
    Route::post('/payment-requests/{id}/cancel', [RecordPaymentsController::class, 'cancel'])->whereNumber('id');
    // Bank statements and payment matching (admins).
    Route::get('/bank', [BankController::class, 'index']);
    Route::get('/bank/transactions', [BankController::class, 'transactions']);
    Route::post('/bank/read', [BankController::class, 'read'])->middleware('throttle:6,1');
    Route::post('/bank/integrations/{integration}/accounts', [BankController::class, 'refreshAccounts'])->whereNumber('integration');
    Route::put('/bank/accounts/{id}', [BankController::class, 'updateAccount'])->whereNumber('id');
    Route::delete('/bank/accounts/{id}', [BankController::class, 'destroyAccount'])->whereNumber('id');
    Route::post('/bank/import/preview', [BankController::class, 'importPreview'])->middleware('throttle:30,1');
    Route::post('/bank/import', [BankController::class, 'import'])->middleware('throttle:10,1');
    Route::get('/bank/columns', [BankController::class, 'columns']);
    Route::post('/bank/rules', [BankController::class, 'storeRule']);
    Route::put('/bank/rules/{id}', [BankController::class, 'updateRule'])->whereNumber('id');
    Route::delete('/bank/rules/{id}', [BankController::class, 'destroyRule'])->whereNumber('id');
    Route::get('/bank/transactions/{id}/candidates', [BankController::class, 'candidates'])->whereNumber('id');
    Route::post('/bank/transactions/{id}/match', [BankController::class, 'match'])->whereNumber('id');
    Route::post('/bank/transactions/{id}/unmatch', [BankController::class, 'unmatch'])->whereNumber('id');
    Route::post('/integrations', [IntegrationsController::class, 'store']);
    Route::put('/integrations/{integration}', [IntegrationsController::class, 'update'])->whereNumber('integration');
    Route::delete('/integrations/{integration}', [IntegrationsController::class, 'destroy'])->whereNumber('integration');
    Route::post('/integrations/{integration}/test', [IntegrationsController::class, 'test'])->whereNumber('integration');
    // Figma and Canva: pictures, drawings, Canva templates filled from records (DesignImportsController).
    Route::post('/integrations/{integration}/connect', [DesignImportsController::class, 'connect'])->whereNumber('integration');
    Route::get('/design/connections', [DesignImportsController::class, 'connections']);
    Route::post('/design/figma/frames', [DesignImportsController::class, 'frames'])->middleware('throttle:30,1');
    Route::post('/design/figma/drawing', [DesignImportsController::class, 'drawing'])->middleware('throttle:10,1');
    Route::get('/design/canva/{integration}/designs', [DesignImportsController::class, 'designs'])->whereNumber('integration');
    Route::get('/design/canva/{integration}/templates', [DesignImportsController::class, 'templates'])->whereNumber('integration');
    Route::get('/design/canva/{integration}/templates/{template}/dataset', [DesignImportsController::class, 'dataset'])->whereNumber('integration');
    Route::get('/design-imports', [DesignImportsController::class, 'index']);
    Route::post('/design-imports', [DesignImportsController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/design-imports/{id}/refresh', [DesignImportsController::class, 'refresh'])->whereNumber('id')->middleware('throttle:30,1');
    Route::delete('/design-imports/{id}', [DesignImportsController::class, 'destroy'])->whereNumber('id');
    Route::post('/metas/{meta}/files/design', [DesignImportsController::class, 'toFile'])->middleware('throttle:30,1');
    Route::post('/metas/{meta}/records/{id}/canva', [DesignImportsController::class, 'fill'])->middleware('throttle:10,1');
    Route::put('/user/locale', [LanguageController::class, 'mine']);
    Route::get('/languages', [LanguageController::class, 'index']);
    Route::post('/languages', [LanguageController::class, 'store']);
    Route::put('/languages/{language}', [LanguageController::class, 'update']);
    Route::delete('/languages/{language}', [LanguageController::class, 'destroy']);
    Route::get('/metas/{meta}/translations', [TranslationController::class, 'show']);
    Route::get('/metas/{meta}/translations/export', [TranslationController::class, 'export']);
    Route::put('/metas/{meta}/translations', [TranslationController::class, 'save'])->middleware('meta.version');
    Route::post('/metas/{meta}/translations/import', [TranslationController::class, 'import'])->middleware('meta.version');
    Route::get('/themes', [ThemeController::class, 'index']);
    Route::put('/metas/{meta}/theme', [ThemeController::class, 'save'])->middleware('meta.version');
    Route::put('/metas/{meta}/menu-style', [MenuStyleController::class, 'save'])->middleware('meta.version');
    // A phone app's launcher icon (MobileController).
    Route::post('/metas/{meta}/mobile-icon', [MobileController::class, 'saveIcon'])->middleware('meta.version');
    Route::delete('/metas/{meta}/mobile-icon', [MobileController::class, 'deleteIcon'])->middleware('meta.version');
    // The AI command chat: answers from the user's own data and offers buttons (AssistantController).
    Route::post('/assistant/chat', [AssistantController::class, 'chat'])->middleware('throttle:20,1');

    // An app's picture on its tile and card (AppImageController).
    Route::post('/metas/{meta}/app-image', [AppImageController::class, 'store'])->middleware(['meta.version', 'throttle:20,1']);
    Route::delete('/metas/{meta}/app-image', [AppImageController::class, 'destroy'])->middleware('meta.version');
    Route::get('/user/session', [SessionValueController::class, 'mine']);
    Route::post('/user/session/refresh', [SessionValueController::class, 'refresh']);
    Route::post('/session-values/test', [SessionValueController::class, 'test']);
    Route::apiResource('session-values', SessionValueController::class)->except('show');

    // The signed-in user's notifications.
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read']);
    Route::delete('/notifications/{notification}', [NotificationController::class, 'destroy']);

    // Admins only: roles, who has them, and what each role may do.
    Route::apiResource('roles', RoleController::class)->except('show');
    // One role's workspace: its people, its abilities on every meta and status, and its log.
    Route::get('/roles/{role}/workspace', [RoleWorkspaceController::class, 'show']);
    Route::put('/roles/{role}/users', [RoleWorkspaceController::class, 'users']);
    Route::put('/roles/{role}/metas', [RoleWorkspaceController::class, 'metas']);
    Route::put('/roles/{role}/statuses', [RoleWorkspaceController::class, 'statuses']);
    Route::get('/roles/{role}/log', [RoleWorkspaceController::class, 'log']);
    Route::get('/meta-tree', [RoleWorkspaceController::class, 'tree']);
    Route::get('/users', [UserController::class, 'index']);
    // User management's lists across everything, and one person's workspace (AccessListController).
    Route::get('/access/user-roles', [AccessListController::class, 'userRoles']);
    Route::get('/access/meta-permissions', [AccessListController::class, 'metaPermissions']);
    Route::get('/access/status-permissions', [AccessListController::class, 'statusPermissions']);
    Route::get('/users/{user}/workspace', [AccessListController::class, 'user']);
    Route::get('/access/workflows', [AccessListController::class, 'workflows']);
    Route::get('/access/workflows/{meta}/workspace', [AccessListController::class, 'workflow']);
    Route::put('/users/{user}/roles', [UserController::class, 'roles']);
    // Adding a person: their account here, roles, and an email to set their password.
    Route::post('/users', [UserController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/users/{user}/password-link', [UserController::class, 'passwordLink'])->middleware('throttle:30,1');
    Route::get('/metas/{meta}/permissions', [PermissionController::class, 'meta']);
    Route::put('/metas/{meta}/permissions', [PermissionController::class, 'saveMeta'])->middleware('meta.version');
    Route::get('/workflows/{meta}/permissions', [PermissionController::class, 'workflow']);
    Route::put('/workflows/{meta}/permissions', [PermissionController::class, 'saveWorkflow']);

    // meta.version: a change to a meta or its parts keeps how it was as a version (SavesMetaVersion).
    Route::apiResource('metas', MetaController::class)->except('show')->middlewareFor('update', 'meta.version');
    // A project's open tabs: how the page was left, not a design change (no version).
    Route::put('/metas/{meta}/tabs', [MetaController::class, 'tabs'])->middleware('throttle:120,1');
    // Tags saying what metas are for: anyone adds one, admins rename and remove them.
    Route::apiResource('tags', TagController::class)->except('show');
    Route::apiResource('metas.params', MetaParamController::class)->shallow()->except('index')->middlewareFor(['store', 'update', 'destroy'], 'meta.version');
    Route::post('/metas/{meta}/params/from-query', [MetaParamController::class, 'fromQuery'])->middleware('meta.version');
    Route::post('/metas/{meta}/params/from-excel', [MetaParamController::class, 'fromExcel'])->middleware('meta.version');

    // A datagrid's toolbar buttons and the forms they open.
    Route::middleware('meta.version')->group(function () {
        Route::post('/metas/{meta}/actions', [MetaActionController::class, 'store']);
        Route::put('/actions/{action}', [MetaActionController::class, 'update']);
        Route::delete('/actions/{action}', [MetaActionController::class, 'destroy']);
    });

    // Workflows: the designer's statuses and transitions, and moving records through them.
    Route::middleware('meta.version')->group(function () {
        Route::put('/workflows/{meta}/layout', [WorkflowController::class, 'layout']);
        Route::post('/workflows/{meta}/statuses', [WorkflowController::class, 'storeStatus']);
        Route::get('/wfm-statuses', [WorkflowController::class, 'globalStatuses']);
        Route::post('/wfm-statuses', [WorkflowController::class, 'storeGlobalStatus']);
        Route::put('/wfm-statuses/{status}', [WorkflowController::class, 'updateStatus']);
        Route::delete('/wfm-statuses/{status}', [WorkflowController::class, 'destroyStatus']);
        Route::post('/workflows/{meta}/transitions', [WorkflowController::class, 'storeTransition']);
        Route::put('/wfm-transitions/{transition}', [WorkflowController::class, 'updateTransition']);
        Route::delete('/wfm-transitions/{transition}', [WorkflowController::class, 'destroyTransition']);
    });
    Route::get('/workflows/{meta}/records/{id}', [WorkflowController::class, 'record'])->whereNumber('id');
    Route::post('/workflows/{meta}/records/{id}/move', [WorkflowController::class, 'move'])->whereNumber('id');

    // Stage queries: SQL that changes data, run with named parameters.
    Route::post('/metas/{meta}/run', [StageQueryController::class, 'run']);

    // Charts: their numbers, and for the builder a preview and the columns to pick from.
    Route::post('/metas/{meta}/chart/preview', [ChartController::class, 'preview']);
    Route::get('/metas/{meta}/columns', [ChartController::class, 'columns']);

    // Records behind a datagrid or form meta: printing them, their log, changing and deleting them.
    Route::get('/metas/{meta}/data/{id}/pdf', [DocumentController::class, 'record'])->where('id', '[A-Za-z0-9_.:-]+');
    Route::get('/metas/{meta}/data/{id}/log', [RecordLogController::class, 'index'])->whereNumber('id');
    Route::match(['put', 'patch'], '/metas/{meta}/data/{id}', [MetaDataController::class, 'update'])->where('id', '[A-Za-z0-9_.:-]+');
    Route::delete('/metas/{meta}/data/{id}', [MetaDataController::class, 'destroy'])->where('id', '[A-Za-z0-9_.:-]+');

    // Report metas as PDF documents, laid out in the document designer.
    Route::get('/metas/{meta}/layout', [DocumentController::class, 'show']);
    Route::put('/metas/{meta}/layout', [DocumentController::class, 'save'])->middleware('meta.version');
    Route::post('/metas/{meta}/layout/preview', [DocumentController::class, 'preview']);
    Route::post('/metas/{meta}/documents/{param}', [DocumentController::class, 'fill']);
    Route::get('/metas/{meta}/pdf', [DocumentController::class, 'many']);
    Route::post('/metas/{meta}/document-assets', [DocumentController::class, 'upload']);
    Route::get('/metas/{meta}/document-assets/{name}', [DocumentController::class, 'asset']);

    // Excel: any data meta's records as a file, and excel_import metas loading files into a table.
    Route::get('/metas/{meta}/export', [MetaDataController::class, 'export']);
    Route::get('/metas/{meta}/sheet-syncs', [SheetSyncsController::class, 'index']);
    Route::post('/metas/{meta}/sheet-syncs', [SheetSyncsController::class, 'store']);
    Route::put('/metas/{meta}/sheet-syncs/{sync}', [SheetSyncsController::class, 'update'])->whereNumber('sync');
    Route::delete('/metas/{meta}/sheet-syncs/{sync}', [SheetSyncsController::class, 'destroy'])->whereNumber('sync');
    Route::post('/metas/{meta}/sheet-syncs/{sync}/run', [SheetSyncsController::class, 'run'])->whereNumber('sync');
    Route::get('/metas/{meta}/import/template', [ExcelImportController::class, 'template']);
    Route::post('/metas/{meta}/import', [ExcelImportController::class, 'store']);

    // The page builder: the widget library, and pages laid out from widget metas.
    Route::apiResource('widgets', WidgetController::class)->except('show');
    Route::put('/metas/{meta}/page', [PageController::class, 'save'])->middleware('meta.version');
    // A datagrid's widget views: its rows shown as library widgets, columns mapped to settings.
    Route::put('/metas/{meta}/widget-views', [GridWidgetViewController::class, 'save'])->middleware('meta.version');
    // The builder studio: an app's menu, a grid's columns, a form's fields or a tab set's tabs in one save.
    Route::put('/metas/{meta}/structure', [StructureController::class, 'save'])->middleware('meta.version');
    Route::put('/metas/{meta}/app', [StructureController::class, 'saveApp'])->middleware('meta.version');

    // The notification builder: what a notification meta would send, sending it, and its log.
    Route::get('/metas/{meta}/notification/preview', [NotificationRuleController::class, 'preview']);
    Route::post('/metas/{meta}/notification/send', [NotificationRuleController::class, 'send']);
    Route::get('/metas/{meta}/notification/log', [NotificationRuleController::class, 'log']);

    // The query builder: tables and views to drag in, and query metas designed from them (QueryDesign).
    Route::post('/metas/{meta}/copy', [MetaCopyController::class, 'copy']);
    Route::post('/metas/{meta}/replace', [MetaCopyController::class, 'replace'])->middleware('meta.version');
    Route::get('/metas/{meta}/derive', [MetaCopyController::class, 'targets']);
    Route::post('/metas/{meta}/derive', [MetaCopyController::class, 'derive']);

    // Metas to and from a file, for moving them to another installation (MetaTransfer).
    Route::get('/meta-transfer/export', [MetaTransferController::class, 'export']);
    Route::post('/meta-transfer/import', [MetaTransferController::class, 'import']);
    // Where each meta is used (MetaUsage).
    Route::get('/meta-usage', [MetaUsageController::class, 'index']);
    Route::get('/metas/{meta}/usage', [MetaUsageController::class, 'show']);

    // Patches: metas shipped as released files, and files installed here with rollback (Patches).
    Route::get('/patches/changed', [PatchController::class, 'changed']);
    Route::post('/patches/tables', [PatchController::class, 'tables']);
    Route::get('/patches', [PatchController::class, 'index']);
    Route::post('/patches', [PatchController::class, 'store']);
    Route::put('/patches/{patch}', [PatchController::class, 'update']);
    Route::delete('/patches/{patch}', [PatchController::class, 'destroy']);
    Route::post('/patches/{patch}/release', [PatchController::class, 'release']);
    Route::get('/patches/{patch}/download', [PatchController::class, 'download']);
    Route::get('/patch-installs', [PatchController::class, 'installs']);
    Route::post('/patch-installs', [PatchController::class, 'install']);
    Route::post('/patch-installs/{install}/rollback', [PatchController::class, 'rollback']);
    Route::get('/patch-installs/{install}/download', [PatchController::class, 'downloadInstall']);

    Route::post('/excel-structure', [ExcelStructureController::class, 'upload']);
    Route::get('/metas/{meta}/structure', [MetaStructureController::class, 'show']);
    Route::post('/metas/{meta}/structure/apply', [MetaStructureController::class, 'apply']);
    Route::get('/excel-structure/{token}', [ExcelStructureController::class, 'show']);
    Route::post('/excel-structure/{token}/columns', [ExcelStructureController::class, 'columns']);
    Route::post('/excel-structure/{token}/create', [ExcelStructureController::class, 'create']);

    Route::get('/query-builder/tables', [QueryDesignController::class, 'tables']);
    Route::get('/query-builder/tables/{table}', [QueryDesignController::class, 'table']);
    Route::get('/query-builder/sources', [QueryDesignController::class, 'sources']);
    Route::get('/query-builder/sources/{meta}', [QueryDesignController::class, 'source']);
    Route::get('/metas/{meta}/query-design', [QueryDesignController::class, 'show']);
    Route::put('/metas/{meta}/query-design', [QueryDesignController::class, 'save'])->middleware('meta.version');
    Route::post('/metas/{meta}/query-design/preview', [QueryDesignController::class, 'preview']);
    Route::get('/metas/{meta}/query-design/rows', [QueryDesignController::class, 'rows']);
    Route::post('/metas/{meta}/query-design/grid', [QueryDesignController::class, 'grid']);

    // Matrices: a value for each pair of records from two grids (e.g. bidder × item prices).
    Route::put('/metas/{meta}/matrix', [MatrixController::class, 'save']);

    // Version control: saved versions of a meta, comparing them and restoring one.
    Route::get('/meta-versions/deleted', [MetaVersionController::class, 'deleted']);
    Route::delete('/meta-versions/deleted/{metaId}', [MetaVersionController::class, 'purge'])->whereNumber('metaId');
    Route::get('/metas/{meta}/versions', [MetaVersionController::class, 'index']);
    Route::post('/metas/{meta}/versions', [MetaVersionController::class, 'store']);
    Route::get('/meta-versions/{version}/diff', [MetaVersionController::class, 'diff']);
    Route::post('/meta-versions/{version}/restore', [MetaVersionController::class, 'restore']);

    // Process flows: the forms a form's new record runs next, and the values they take.
    Route::get('/metas/{meta}/process-flow', [ProcessFlowController::class, 'show']);
    Route::get('/metas/{meta}/process-flow/ports', [ProcessFlowController::class, 'ports']);
    Route::put('/metas/{meta}/process-flow', [ProcessFlowController::class, 'save'])->middleware('meta.version');

    // Websites: pages from the page builder with addresses, domains, checks, publishing and visits (Sites).
    Route::get('/sites', [SiteController::class, 'index']);
    // Across every website: the Website management app (SiteDeskController).
    Route::get('/sites/overview', [SiteDeskController::class, 'overview']);
    Route::get('/site-releases', [SiteDeskController::class, 'releases']);
    Route::get('/site-domains', [SiteDeskController::class, 'domains']);
    Route::get('/site-messages', [SiteDeskController::class, 'messages']);
    Route::get('/site-visits', [SiteDeskController::class, 'visits']);
    Route::post('/sites', [SiteController::class, 'store']);
    Route::get('/sites/{meta}', [SiteController::class, 'show'])->whereNumber('meta');
    Route::put('/sites/{meta}', [SiteController::class, 'save'])->whereNumber('meta')->middleware('meta.version');
    Route::get('/sites/{meta}/preview', [SiteController::class, 'preview']);
    Route::get('/sites/{meta}/stats', [SiteController::class, 'stats']);
    Route::get('/sites/{meta}/forms', [SiteController::class, 'forms']);
    Route::get('/sites/{meta}/pages/{param}/check', [SiteController::class, 'check']);
    Route::get('/sites/{meta}/pages/{param}/releases', [SiteController::class, 'releases']);
    Route::post('/sites/{meta}/pages/{param}/publish', [SiteController::class, 'publish']);
    Route::post('/sites/{meta}/pages/{param}/unpublish', [SiteController::class, 'unpublish']);
    Route::post('/site-releases/{release}/restore', [SiteController::class, 'restore']);
    Route::delete('/site-releases/{release}', [SiteController::class, 'cancel']);

    // Scheduled forms: when each schedule runs, and which form it runs over which grid's rows.
    Route::apiResource('schedules', ScheduleController::class)->except('show');
    Route::post('/schedules/{schedule}/forms', [ScheduleController::class, 'addForm']);
    Route::delete('/meta-schedules/{metaSchedule}', [ScheduleController::class, 'removeForm']);
    Route::post('/schedules/{schedule}/run', [ScheduleController::class, 'run']);

    // Administrators' API keys for other apps, and their webhooks (ApiClientController).
    Route::get('/api-clients', [ApiClientController::class, 'index']);
    Route::post('/api-clients', [ApiClientController::class, 'store'])->middleware('throttle:30,1');
    Route::put('/api-clients/{client}', [ApiClientController::class, 'update'])->whereNumber('client');
    Route::delete('/api-clients/{client}', [ApiClientController::class, 'destroy'])->whereNumber('client');
});

/*
 * The integration API for other apps: API keys only (api.client), each inside the customer it was
 * made in, limited per key (throttle:api-client) and to the resources its scopes name (ApiClients).
 */
Route::prefix('v1')->name('v1.')->middleware(['auth:sanctum', 'api.client', 'customer', 'throttle:api-client'])->group(function () {
    Route::get('/openapi.json', [IntegrationResourceController::class, 'openApi'])->name('openapi');
    Route::get('/resources', [IntegrationResourceController::class, 'index'])->name('resources.index');
    Route::get('/resources/{resource}', [IntegrationResourceController::class, 'show'])->name('resources.show');
    Route::get('/resources/{resource}/records', [IntegrationRecordController::class, 'index'])->name('records.index');
    Route::post('/resources/{resource}/records', [IntegrationRecordController::class, 'store'])->name('records.store');
    Route::get('/resources/{resource}/records/{id}', [IntegrationRecordController::class, 'show'])->where('id', '[A-Za-z0-9_.:-]+')->name('records.show');
    Route::match(['put', 'patch'], '/resources/{resource}/records/{id}', [IntegrationRecordController::class, 'update'])->where('id', '[A-Za-z0-9_.:-]+')->name('records.update');
    Route::delete('/resources/{resource}/records/{id}', [IntegrationRecordController::class, 'destroy'])->where('id', '[A-Za-z0-9_.:-]+')->name('records.destroy');
    Route::get('/webhooks', [IntegrationWebhookController::class, 'index'])->name('webhooks.index');
    Route::post('/webhooks', [IntegrationWebhookController::class, 'store'])->name('webhooks.store');
    Route::patch('/webhooks/{webhook}', [IntegrationWebhookController::class, 'update'])->whereNumber('webhook')->name('webhooks.update');
    Route::delete('/webhooks/{webhook}', [IntegrationWebhookController::class, 'destroy'])->whereNumber('webhook')->name('webhooks.destroy');
    Route::post('/webhooks/{webhook}/ping', [IntegrationWebhookController::class, 'ping'])->whereNumber('webhook')->name('webhooks.ping');
});

/*
 * What running a meta reads and sends, open to guests too: signed in or not, Access decides
 * (public metas may be opened and added to by anyone, e.g. a portal). Guests are rate limited.
 * Registered last, so fixed paths such as /metas/options win over /metas/{meta}.
 */
$publicRoutes = function () {
    Route::get('/user/access', [AccessController::class, 'show']);
    // Their own AI key for the assistant (used before the company's).
    Route::get('/user/ai', [MyAiKeyController::class, 'show']);
    Route::put('/user/ai', [MyAiKeyController::class, 'update'])->middleware('throttle:10,1');
    Route::delete('/user/ai', [MyAiKeyController::class, 'destroy']);
    // A website's published page, by its domain or code (PublicSiteController).
    Route::get('/site', [PublicSiteController::class, 'show']);
    Route::get('/metas/{meta}', [MetaController::class, 'show'])->whereNumber('meta');
    Route::get('/metas/{meta}/params', [MetaParamController::class, 'index']);
    Route::get('/metas/{meta}/actions', [MetaActionController::class, 'index']);
    Route::get('/workflows/{meta}', [WorkflowController::class, 'show']);
    // Menu styles, so a portal app keeps its own menu for guests too (MenuStyleController).
    Route::get('/menu-styles', [MenuStyleController::class, 'index']);
    // A phone app's name and colour, shown before signing in.
    Route::get('/mobile/{meta}', [MobileController::class, 'show'])->whereNumber('meta');
    Route::get('/mobile/{meta}/icon', [MobileController::class, 'icon'])->whereNumber('meta');

    // The values a form opens with, from a get meta.
    Route::get('/metas/{meta}/fill', [MetaDataController::class, 'fill']);
    // A form's gl field: its journal line form, and the lines its get meta gives for the form's values.
    Route::get('/gl/forms', [GeneralLedgerController::class, 'forms']);
    Route::get('/metas/{meta}/gl/{param}', [GeneralLedgerController::class, 'show']);
    Route::post('/metas/{meta}/gl/{param}/lines', [GeneralLedgerController::class, 'lines']);
    // Form scripts' run(code, params, field): a get, form or stage query by code (ScriptRunController).
    Route::post('/run', [ScriptRunController::class, 'run']);
    // fill(code, filter, detail, map): a grid's rows by code; getConfig(code): the config tables.
    Route::post('/run/rows', [ScriptRunController::class, 'rows']);
    Route::get('/run/config', [ScriptRunController::class, 'config']);
    // call(code, …): which meta a code opens.
    Route::get('/run/meta', [ScriptRunController::class, 'meta']);
    Route::post('/metas/{meta}/consolidate/{action}', [MetaDataController::class, 'consolidate']);
    Route::get('/metas/{meta}/chart', [ChartController::class, 'show']);
    Route::get('/metas/{meta}/page', [PageController::class, 'show']);
    Route::get('/metas/{meta}/widget-views', [GridWidgetViewController::class, 'index']);
    Route::get('/metas/{meta}/matrix', [MatrixController::class, 'show']);

    // Records behind a datagrid or form meta.
    Route::get('/metas/{meta}/data', [MetaDataController::class, 'index']);
    Route::get('/metas/{meta}/statement', [MetaDataController::class, 'statement']);
    Route::get('/metas/{meta}/facets', [MetaDataController::class, 'facets']);
    Route::post('/metas/{meta}/data', [MetaDataController::class, 'store']);
    Route::get('/metas/{meta}/autonumber', [MetaDataController::class, 'autonumber']);
    Route::get('/metas/{meta}/data/{id}', [MetaDataController::class, 'show'])->where('id', '[A-Za-z0-9_.:-]+');

    // Files for a form's singlefile and multifile fields, attached to the record when it saves.
    Route::post('/metas/{meta}/files', [ContentController::class, 'store']);
};

// Guests find the customer from the address: /c/{code}/… or, for old links and own domains, without it.
Route::middleware(['auth.optional', 'customer:optional', 'customer.public', 'throttle:public'])->group($publicRoutes);
Route::prefix('c/{customer_code}')->middleware(['auth.optional', 'customer:optional', 'customer.public', 'throttle:public'])->group($publicRoutes);
