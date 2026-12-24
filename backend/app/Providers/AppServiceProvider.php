<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Audit\AuditContext;
use App\Platform\Authorization\BuiltInRoles;
use App\Platform\Authorization\Console\SyncRolesCommand;
use App\Platform\Authorization\Http\SetSchoolTenant;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\RoleRules;
use App\Platform\Authorization\SyncRolesAfterMigrating;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\DryRunDatabases;
use App\Platform\Files\Http\NoStoreFilePreview;
use App\Platform\Http\TrustedProxies;
use App\Platform\Identity\Console\LocalSignInLink;
use App\Platform\Identity\Console\MakePlatformOwner;
use App\Platform\Identity\LoginCodeService;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Sms\LogSmsSender;
use App\Platform\Identity\Sms\NoSmsSender;
use App\Platform\Identity\Sms\SmsSender;
use App\Platform\Identity\SmsSwitch;
use App\Platform\Modules\ModuleList;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Notifications\Console\RebuildSmsUsageCommand;
use App\Platform\Notifications\Push\FcmTransport;
use App\Platform\Notifications\Push\LogTransport;
use App\Platform\Notifications\Push\PushTransport;
use App\Platform\Notifications\SmsUsage;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Http\RequireModule;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\SettingDefinitions;
use App\Platform\Settings\Settings;
use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Navigation;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Features\SupportFileUploads\FilePreviewController;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Exceptions never record the arguments of the frames they passed through: a CID, a login code or a token
        // held as an argument would otherwise reach the log through a stack trace. Set here, in every
        // environment, so it does not depend on the server's php.ini (which keeps the same setting as well).
        if (ini_set('zend.exception_ignore_args', '1') === false) {
            throw new \RuntimeException('Could not switch off exception trace arguments (zend.exception_ignore_args).');
        }

        // The pilot dry run (APP_ENV=dryrun) refuses any database but a dry run's, before anything connects.
        DryRunDatabases::check((string) $this->app->environment(), [config('database.connections.pgsql.database'), config('database.connections.pgsql_owner.database')]);

        $this->app->scoped(CurrentSchool::class);
        $this->app->scoped(LoginCodeService::class);
        // The modules, read once; everything built from them is a singleton too (tests bind one ModuleList with
        // fixture manifests added, and rebuild these). Settings and SchoolModules remember a school's rows for one
        // request (or job) only.
        $modules = new ModuleList(ModuleRegistry::all());
        $this->app->instance(ModuleList::class, $modules);
        $this->app->singleton(PermissionRegistry::class, fn (): PermissionRegistry => new PermissionRegistry($this->app->make(ModuleList::class)));
        $this->app->singleton(RoleRules::class, fn (): RoleRules => new RoleRules($this->app->make(ModuleList::class), $this->app->make(PermissionRegistry::class)));
        $this->app->singleton(Navigation::class, fn (): Navigation => new Navigation($this->app->make(ModuleList::class)));
        $this->app->singleton(SettingDefinitions::class, fn (): SettingDefinitions => new SettingDefinitions($this->app->make(ModuleList::class)));
        $this->app->singleton(ReportRegistry::class, fn (): ReportRegistry => new ReportRegistry($this->app->make(ModuleList::class)));
        $this->app->scoped(Settings::class);
        $this->app->scoped(SchoolModules::class);
        $this->app->scoped(SmsUsage::class);
        // The approvals inbox's queues and counts, read once per request for a school and user (the shell asks on every page).
        $this->app->scoped(ApprovalQueues::class);
        $this->app->bind(SmsSender::class, fn (): SmsSender => ! SmsSwitch::on() ? new NoSmsSender : match (config('sms.driver')) {
            // Log texts would put live login codes in storage/logs/sms.log.
            'log' => $this->app->isProduction()
                ? throw new \RuntimeException('The log SMS driver cannot be used in production; configure a real gateway.')
                : new LogSmsSender,
            default => throw new \InvalidArgumentException('Unknown SMS driver.'),
        });

        // Push (S10): `fake` is installed by the test suite itself (tests/Pest.php), which binds its recorder here.
        $this->app->bind(PushTransport::class, fn (): PushTransport => match (config('push.driver')) {
            'fcm' => $this->app->make(FcmTransport::class),
            'log' => new LogTransport,
            default => throw new \InvalidArgumentException('Unknown push driver.'),
        });

        foreach ($modules->all as $manifest) {
            $this->app->register($manifest->provider);
        }
    }

    public function boot(): void
    {
        BlueprintMacros::register();

        // Every setting's default against its rules, now the validator exists (a manifest is read in register(), before
        // it): a bad default stops the app at boot, not at some request's first settings read.
        $this->app->make(SettingDefinitions::class);

        // Livewire's preview of a chosen upload is the file as uploaded, EXIF and all: never cached (NoStoreFilePreview).
        if (! in_array(NoStoreFilePreview::class, FilePreviewController::$middleware, true)) {
            FilePreviewController::$middleware[] = NoStoreFilePreview::class;
        }

        // Polymorphic references (audit subjects, Sanctum's tokenable) store stable aliases, never class names.
        // Platform registers its own; each module's provider merges in its own with Relation::morphMap([...]).
        Relation::requireMorphMap();
        Relation::morphMap([
            'identity.user' => User::class,
            'platform.support_grant' => SupportGrant::class,
            'platform.school_setting' => SchoolSetting::class,
            'platform.school_module' => SchoolModule::class,
            'platform.report_run' => ReportRun::class,
            'platform.school_role' => SchoolRole::class,
            'platform.school_role_permission' => SchoolRolePermission::class,
        ]);

        AuditContext::listen();
        TrustedProxies::apply();

        // Every new school gets the five built-in roles. CreateSchool saves it as the current school, so they exist
        // before its first admin is made. A school created inside a transaction while another (or none) is current
        // throws SchoolSwitchInTransaction; createQuietly() skips this (tests of the migration path).
        School::created(fn (School $school) => $this->app->make(BuiltInRoles::class)->seedFor($school));

        // The deploy step (plan P8): after every migrate that goes up, even with nothing pending, a release's new
        // permissions reach every school's roles, keeping what each school decided (SyncRolePermissions).
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], SyncRolesAfterMigrating::class);

        // The one place migrations are registered (beside database/migrations): every module's directory, plus
        // the test fixtures while running tests. `composer test` runs migrate:fresh with no --path, so it runs
        // exactly what `php artisan migrate` runs.
        $this->loadMigrationsFrom(self::migrationPaths($this->app->runningUnitTests()));

        // Every permission is a Gate ability answered by the request's AccessContext (ResolveSchool binds it).
        $this->app->make(PermissionRegistry::class)->defineGates();

        $this->bootStaffWeb();

        if ($this->app->runningInConsole()) {
            $this->commands([MakePlatformOwner::class, RebuildSmsUsageCommand::class, LocalSignInLink::class, SyncRolesCommand::class]);

            // `php artisan dev` (composer dev): the framework's worker serves `default` only, and login codes go
            // to `notifications`. Replace it with one that serves every queue.
            DevCommands::artisan('queue:listen --tries=1 --timeout=0 --queue='.Queues::WORKER_LIST, 'queue');
            // Heavy reports have their own connection, with a longer retry_after, and so their own worker.
            DevCommands::artisan('queue:listen '.Queues::REPORTS_CONNECTION.' --tries=1 --timeout=0 --queue='.Queues::REPORTS, 'reports');
        }

        // A new database session starts without app.school_id; put the current school back.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            $this->app->make(CurrentSchool::class)->reapplyTo($event);
        });
    }

    /**
     * The staff web (ARCHITECTURE 1.6): the UI kit's views as the anonymous component namespace `ui`
     * (`<x-ui::table>`, `<x-ui::field.text>`, ...) and the view namespaces `ui`, `identity`, `owner`, `support`, `settings` and `reporting`, and the
     * web tenant middleware and the owner guard as Livewire persistent middleware. Livewire re-runs persistent middleware on every update against
     * the page's original route; Authenticate and Authorize (the route's `can:`) are persistent by default.
     */
    private function bootStaffWeb(): void
    {
        $kit = app_path('Platform/Ui/Resources/views');

        Blade::anonymousComponentPath($kit, 'ui');
        View::addNamespace('ui', $kit);
        View::addNamespace('identity', app_path('Platform/Identity/Resources/views'));
        View::addNamespace('owner', app_path('Platform/Owner/Resources/views'));
        View::addNamespace('support', app_path('Platform/Support/Resources/views'));
        View::addNamespace('settings', app_path('Platform/Settings/Resources/views'));
        View::addNamespace('reporting', app_path('Platform/Reporting/Resources/views'));
        View::addNamespace('approvals', app_path('Platform/Approvals/Resources/views'));

        // The owner area's guard is re-run on every update of an owner screen, as the school one is on a school's;
        // and a switched-off module's open page is refused on its next update (`module:`).
        Livewire::addPersistentMiddleware([SetSchoolTenant::class, EnsurePlatformOwner::class, RequireModule::class]);
    }

    /**
     * @return list<string>
     */
    public static function migrationPaths(bool $testing): array
    {
        return [...app(ModuleList::class)->migrationPaths(), ...($testing ? [base_path('tests/Fixtures/Migrations')] : [])];
    }
}
