<?php

namespace Goldnead\Marketing;

use Goldnead\BrandContext\Map\MapObjectRegistry;
use Goldnead\BrandContext\Settings\SettingsRegistry;
use Goldnead\Events\Events\OccurrenceCancelled;
use Goldnead\Events\Events\OccurrencePresaleChanged;
use Goldnead\Events\Events\OccurrenceRescheduled;
use Goldnead\Events\Events\OccurrenceScheduled;
use Goldnead\Leadhub\Facades\LeadHub;
use Goldnead\Marketing\Console\AbTestCampaignsCommand;
use Goldnead\Marketing\Console\ConsentIntegrityCommand;
use Goldnead\Marketing\Console\MigrateFlatBrandsCommand;
use Goldnead\Marketing\Console\ReleaseStaleSendsCommand;
use Goldnead\Marketing\Console\SendAbWinnersCommand;
use Goldnead\Marketing\Console\SendScheduledCampaignsCommand;
use Goldnead\Marketing\Console\SeriesSyncCommand;
use Goldnead\Marketing\Contracts\FrequencyCap as FrequencyCapContract;
use Goldnead\Marketing\Contracts\PostalLineResolver;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\EmailTemplateRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Contracts\SenderIdentityResolver;
use Goldnead\Marketing\Integrations\Automations\AutomationsBridge;
use Goldnead\Marketing\Integrations\Insights\ClickRate;
use Goldnead\Marketing\Integrations\Insights\MailsSent;
use Goldnead\Marketing\Integrations\Insights\OpenRate;
use Goldnead\Marketing\Integrations\Insights\Subscribed;
use Goldnead\Marketing\Integrations\Insights\SubscribersActive;
use Goldnead\Marketing\Integrations\Insights\Unsubscribed;
use Goldnead\Marketing\Integrations\Leadhub\ContactSubscriptionsPanel;
use Goldnead\Marketing\Integrations\Leadhub\TimelineRecorder;
use Goldnead\Marketing\Integrations\Map\NewsletterMapObjects;
use Goldnead\Marketing\Integrations\WebhookManager\WebhookManagerBridge;
use Goldnead\Marketing\Jobs\SyncSeriesJob;
use Goldnead\Marketing\Repositories\Eloquent\EloquentCampaignRepository;
use Goldnead\Marketing\Repositories\Eloquent\EloquentEmailTemplateRepository;
use Goldnead\Marketing\Repositories\Eloquent\EloquentMailingListRepository;
use Goldnead\Marketing\Repositories\FlatFile\FlatFileCampaignRepository;
use Goldnead\Marketing\Repositories\FlatFile\FlatFileEmailTemplateRepository;
use Goldnead\Marketing\Repositories\FlatFile\FlatFileMailingListRepository;
use Goldnead\Marketing\Repositories\FlatFile\YamlStore;
use Goldnead\Marketing\Sending\BrandSenderIdentity;
use Goldnead\Marketing\Sending\DatabaseFrequencyCap;
use Goldnead\Marketing\Series\SeriesSync;
use Goldnead\Marketing\Support\ConfiguredPostalLine;
use Goldnead\Marketing\Support\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Statamic\CP\Navigation\NavItem;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;
use Throwable;

class ServiceProvider extends AddonServiceProvider
{
    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
        'web' => __DIR__.'/../routes/web.php',
    ];

    // Registered manually in register() under the exact `marketing` namespace
    // (see LeadHub for the boot-order rationale).
    protected $translations = false;

    protected $config = true;

    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /*
     * `$tags` is deliberately absent.
     *
     * `AddonServiceProvider::bootTags()` merges the property with an autoload
     * of `src/Tags/` and de-duplicates, so naming the class here changes
     * nothing except that the list can go stale — a tag added later without an
     * entry looks unregistered to a reader while working perfectly, and the
     * opposite mistake (an entry for a class that was renamed) is a fatal at
     * boot. `tests/Feature/TagsTest.php` holds the contract that replaces it.
     */

    protected $commands = [
        ReleaseStaleSendsCommand::class,
        SendScheduledCampaignsCommand::class,
        SendAbWinnersCommand::class,
        AbTestCampaignsCommand::class,
        MigrateFlatBrandsCommand::class,
        ConsentIntegrityCommand::class,
        SeriesSyncCommand::class,
    ];

    public function register(): void
    {
        parent::register();

        // Die eigene Config zusammenfuehren, und zwar hier und nicht im Boot.
        //
        // `brand-context` haelt sich beim ersten Anwenden die Paketwerte als
        // Baseline fest (`SettingsManager::baselineFor()`), und das laeuft aus
        // `app->booted()`. Statamic ruft `bootAddon()` aus einem *eigenen*
        // `app->booted()`-Rueckruf, der spaeter dran ist. Solange das Merge
        // dort hing, war `config('marketing')` im Moment der Baseline noch
        // leer — und `??=` friert diese Leere fuer den Rest des Prozesses ein.
        //
        // Was das kostet: `packagedDefault()` antwortet dann fuer jeden
        // Schluessel mit `null`, kein gespeicherter Wert entspricht je seinem
        // Paket-Default, und die Zeile in `brand_settings` wird nie geloescht.
        // Jede Einstellung bleibt auf ihrem Wert festgenagelt und die
        // Installation gegen kuenftige Paket-Updates eingefroren, ohne Fehler
        // und ohne Meldung. Gefallen ist das an `SettingsEditorTest > es
        // speichert eine Aenderung und laesst unveraenderte Werte
        // ungespeichert`, ab brand-context 1.13.0.
        //
        // In `register()` ist ausserdem die Stelle, an der Laravel das Merge
        // ohnehin erwartet, und an der es die Geschwister-Addons der Suite
        // auch machen. Nur `publishes()` bleibt im Boot: das braucht die
        // Pfad-Helfer der Anwendung.
        $this->mergeConfigFrom(__DIR__.'/../config/marketing.php', 'marketing');

        $this->allowTagLinkInContent();

        $langPath = __DIR__.'/../resources/lang';

        $this->app->resolving('translator', function ($translator) use ($langPath) {
            $translator->addNamespace('marketing', $langPath);
            // The Vue layer calls `__('Send now')` with the English sentence as
            // the key, which is the ordinary Statamic idiom but resolves
            // through the JSON loader rather than the namespace above. Without
            // this path those strings had no translation at all: nav and
            // flashes came out German from the PHP files and every screen
            // behind them stayed English, which reads worse than shipping no
            // German. See resources/lang/de.json.
            $translator->addJsonPath($langPath);
        });

        if ($this->app->resolved('translator')) {
            $this->app['translator']->addNamespace('marketing', $langPath);
            $this->app['translator']->addJsonPath($langPath);
        }

        $this->bindRepositories();

        // The frequency cap, bound under its own contract's class name.
        //
        // Not under the addon slug, and not under any short string key. A
        // sibling in this family registered a singleton as `marketing`-style
        // shorthand and overwrote Laravel's own event dispatcher with it; a
        // fully-qualified interface name cannot collide with the framework's
        // aliases and is what an application overrides to swap in its own
        // implementation.
        //
        // Bound, not singleton: it reads config on every call, so a host that
        // changes the limit at runtime (or a test that does) is answered by the
        // current value rather than by whatever was true at first resolution.
        $this->app->bind(FrequencyCapContract::class, DatabaseFrequencyCap::class);

        // Who a marketing mail goes out as. Bound (not singleton) for the same
        // reason as the cap: it reads brand rows and config on every call, and
        // an identity resolved once at boot would outlive the brand it
        // described. A host that keeps sender identities somewhere other than
        // `brands.settings.mail` rebinds this contract in its own provider.
        $this->app->bind(SenderIdentityResolver::class, BrandSenderIdentity::class);

        // Die Anbieterkennzeichnung wird aufgeloest, nicht gelesen: ein fester
        // Config-Wert waere fuer eine Marke richtig und fuer sechs in einem
        // Prozess falsch. Die mitgelieferte Fassung liest die Config, ein
        // Mehrmarken-Host bindet seine eigene.
        $this->app->bind(PostalLineResolver::class, ConfiguredPostalLine::class);

        // Singletons so the bridges' boot guards hold across resolutions.
        $this->app->singleton(WebhookManagerBridge::class);
        $this->app->singleton(AutomationsBridge::class);

        // Singleton so the per-request campaign memo inside it is actually a
        // memo: a send fires one event per recipient, and a repository lookup
        // per mail would be a query per mail.
        $this->app->singleton(TimelineRecorder::class);
    }

    public function boot(): void
    {
        parent::boot();

        // Deferred sibling-addon bridges. Must be queued from boot(), not
        // bootAddon() — see LeadHub's ServiceProvider for the full rationale:
        // bootAddon() runs inside an app->booted() callback, where a nested
        // booted() would fire before sibling addons have booted.
        $this->registerSiblingBridges();
        $this->registerInsightsMetrics();

        // Die eigenen Einstellungen beim gemeinsamen Bildschirm der Suite
        // anmelden.
        //
        // In boot(), nicht in bootAddon(), und das ist keine Stilfrage:
        // brand-context wendet die gespeicherten Ueberschreibungen aus einem
        // `app->booted()`-Rueckruf an, damit vorher jedes boot() an der Reihe
        // war. bootAddon() laeuft selbst schon aus einem `app->booted()`, und
        // welcher von beiden zuerst feuert, haengt an der Paket-Ladereihenfolge
        // — die Anmeldung dort wuerde auf manchen Installationen ankommen und
        // auf anderen nicht, ohne dass etwas auf dem Bildschirm sagt, auf
        // welchen.
        app(SettingsRegistry::class)->register(Settings::class);

        // Der Newsletter als Karte der Funnel-Landkarte. brand-context ist
        // Pflicht in composer.json, die Registry also immer da.
        app(MapObjectRegistry::class)->register(NewsletterMapObjects::class);
    }

    /**
     * The metric handles this addon contributes, and the classes behind them.
     *
     * Handle and class both, so the registry can store the class name without
     * constructing anything to find out what it is called. Naming the handle
     * twice is the price of that laziness, and it is the cheaper half of the
     * trade: an install with twenty addons would otherwise build every metric
     * object of every one of them on a request that renders none.
     *
     * The handles are frozen from the moment they are registered — they end up
     * in saved dashboards and in URLs. Renaming one is a breaking change.
     *
     * @var array<class-string, string>
     */
    protected const INSIGHTS_METRICS = [
        Subscribed::class => 'marketing.subscribed',
        Unsubscribed::class => 'marketing.unsubscribed',
        SubscribersActive::class => 'marketing.subscribers_active',
        MailsSent::class => 'marketing.mails_sent',
        OpenRate::class => 'marketing.open_rate',
        ClickRate::class => 'marketing.click_rate',
    ];

    /**
     * Offer the newsletter figures to the analytics addon, if it is there.
     *
     * From an `app->booted()` callback rather than from `bootAddon()`: the
     * sibling's container bindings only exist once its own provider has booted,
     * and this one may boot first. Registering earlier registers into nothing,
     * silently — an empty screen with no error anywhere, which is the worst
     * shape this failure could take.
     *
     * **Nothing here throws, ever.** A missing, half-installed or mid-upgrade
     * analytics addon must cost a few tiles on a screen nobody has open, never
     * a send. The guards are three, and each one answers a real variation of
     * "installed but not quite": the class may be absent, the container may
     * refuse to build the manager, and an older release of the sibling may have
     * the facade without this method on it.
     *
     * The metric classes name the sibling's base class in their `extends` and
     * its value objects in their type hints, which is safe precisely because of
     * the first guard: PHP loads a class when something touches it, and nothing
     * touches these unless the facade exists. Hence `suggest` in composer.json
     * rather than `require` — installing this addon alone must not drag an
     * analytics package in.
     *
     * Registering twice is harmless. The sibling keys its registry by handle,
     * and this addon deliberately queues a second `booted()` pass elsewhere for
     * the bridges that need one.
     */
    protected function registerInsightsMetrics(): void
    {
        $this->app->booted(function (): void {
            $facade = '\Goldnead\StatamicInsights\Facades\Insights';

            if (! class_exists($facade)) {
                return;
            }

            try {
                $manager = $facade::getFacadeRoot();

                // Asked of the object, never of the facade: a facade forwards
                // through `__callStatic` and declares none of what it forwards,
                // so the probe on the facade itself is always false.
                if (! is_object($manager) || ! method_exists($manager, 'registerMetric')) {
                    return;
                }

                foreach (self::INSIGHTS_METRICS as $class => $handle) {
                    $manager->registerMetric($class, $handle);
                }
            } catch (Throwable $e) {
                Log::warning('marketing: the insights metrics could not be registered.', [
                    'exception' => $e->getMessage(),
                ]);
            }
        });
    }

    public function bootAddon(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'marketing');

        $this
            ->registerNavigation()
            ->registerPermissions()
            ->registerSchedule()
            ->registerSeriesListeners()
            ->bootCommands()
            ->registerPublishables();
    }

    /**
     * The term events onto the series sync, when the term addon is there.
     *
     * Registered directly in `bootAddon()` and NOT through the double
     * `booted()` queue of {@see registerSiblingBridges()}: that pattern exists
     * because a sibling's container bindings only exist after its own boot.
     * The term addon needs no binding from us — we reach for the Occurrence
     * models and the dispatcher, both framework-owned — and an event listener
     * registered twice would run the sync twice per term. `bootAddon()` runs
     * once (see {@see registerSchedule()} for the one place it does not).
     *
     * The class guard is the whole availability story for the listener half:
     * without the sibling there is nothing to listen to, and the sync's own
     * {@see SeriesSync::available()} covers the installed-but-not-migrated
     * case at runtime.
     */
    protected function registerSeriesListeners(): self
    {
        // The class name as the class constant spells it, not a string with a
        // leading backslash: the dispatcher keys listeners by the event name
        // verbatim, and `OccurrenceScheduled::class` answers without the
        // backslash — a listener registered as '\Goldnead\…' never fires.
        if (! class_exists(OccurrenceScheduled::class)) {
            return $this;
        }

        // One closure for all of them, and it syncs everything rather than
        // this one term: a child's "Weitere Konzerte" lists the later terms
        // near it, so a term added, moved, cancelled or given a presale date
        // changes the mails of its neighbours too, not only its own.
        //
        // Not run here: queued as one bundled job per brand, after the commit
        // (see SyncSeriesJob) — a CP save or an import must not wait for a
        // full sync, let alone thirty of them.
        $listener = function (object $event): void {
            // Dispatched inside the events addon's own create/cancel action;
            // whatever goes wrong (a queue that is down, or — on the sync
            // driver — the sync itself) must never break that action. The
            // night run catches up.
            try {
                $occurrence = property_exists($event, 'occurrence') ? $event->occurrence : null;
                $brandId = $occurrence?->getAttribute('brand_id')
                    ?? (app()->bound('brand-context') ? app('brand-context')->currentId() : null);
                $brandId = $brandId === null ? null : (int) $brandId;

                // The whole dispatch waits for the caller's commit, not only
                // the push. `afterCommit()` on the pending dispatch defers the
                // push but not the unique lock, which is taken right away —
                // inside the caller's transaction, on the same connection when
                // the cache store is `database`. A lock that is already held
                // (the second term inside the bundle's ten seconds) makes that
                // INSERT fail, and on Postgres the framework's follow-up
                // UPDATE then runs in an aborted transaction (25P02), which
                // takes the caller's next statement down with it. Without an
                // open transaction (console, import, sync queue) this runs at
                // once, so one job per brand per bundle stays as it was.
                DB::afterCommit(function () use ($brandId): void {
                    try {
                        SyncSeriesJob::dispatch($brandId);
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            } catch (Throwable $e) {
                report($e);
            }
        };

        Event::listen(OccurrenceScheduled::class, $listener);
        Event::listen(OccurrenceRescheduled::class, $listener);
        Event::listen(OccurrenceCancelled::class, $listener);

        // statamic-events 2.7+: the presale date of a term moved.
        if (class_exists(OccurrencePresaleChanged::class)) {
            Event::listen(OccurrencePresaleChanged::class, $listener);
        }

        return $this;
    }

    /**
     * Definition entities (lists, campaigns, templates) resolve to the flat
     * or eloquent driver lazily per resolution, so runtime config changes
     * (tests, `please` playgrounds) take effect. Runtime entities
     * (subscriptions, messages, events) are plain Eloquent models.
     */
    protected function bindRepositories(): void
    {
        $this->app->singleton(YamlStore::class, function ($app) {
            return new YamlStore((string) config('marketing.storage.flat.path', base_path('content/marketing')));
        });

        $bind = function (string $contract, string $eloquent, string $flat): void {
            $this->app->bind($contract, function ($app) use ($eloquent, $flat) {
                return config('marketing.storage.driver', 'flat') === 'eloquent'
                    ? $app->make($eloquent)
                    : $app->make($flat);
            });
        };

        $bind(MailingListRepository::class, EloquentMailingListRepository::class, FlatFileMailingListRepository::class);
        $bind(CampaignRepository::class, EloquentCampaignRepository::class, FlatFileCampaignRepository::class);
        $bind(EmailTemplateRepository::class, EloquentEmailTemplateRepository::class, FlatFileEmailTemplateRepository::class);
    }

    /**
     * Let `{{ marketing_tag_link:key }}` run in a mail's content.
     *
     * Statamic evaluates Antlers that comes from content (a Bard field, an
     * email template an editor wrote) as user content, and there only an
     * allowlist of tags runs: the core ones and tags in the application's own
     * `Tags` namespace. An addon's tag is none of those, so in a campaign it
     * would print nothing and say nothing. The tag only ever signs a link for
     * the subscription the mail is being rendered for, which is why it is safe
     * to let an editor type it.
     *
     * `allowedContentTags` is unset by default, which means "the defaults";
     * setting it to the defaults plus this tag changes nothing else. A site
     * that configured the list itself keeps its list, with this one added.
     */
    protected function allowTagLinkInContent(): void
    {
        $pattern = 'marketing_tag_link:*';
        $configured = config('statamic.antlers.allowedContentTags');

        if ($configured === null) {
            config(['statamic.antlers.allowedContentTags' => ['@default', $pattern]]);

            return;
        }

        if (is_array($configured) && ! in_array($pattern, $configured, true)) {
            config(['statamic.antlers.allowedContentTags' => [...$configured, $pattern]]);
        }
    }

    /**
     * Boot the automations / webhook-manager bridges after ALL providers and
     * addons have booted (sibling boot order is not guaranteed). Double
     * booted() queueing mirrors LeadHub's battle-tested pattern; the bridges'
     * own guards make repeat invocations no-ops.
     */
    protected function registerSiblingBridges(): void
    {
        $boot = function (): void {
            $this->app->make(WebhookManagerBridge::class)
                ->boot($this->app->make('events'));

            $this->app->make(AutomationsBridge::class)
                ->boot($this->app->make('events'));

            $this->registerContactPanel();

            // The mail events onto the contact's timeline. Subscribed here with
            // the other sibling wiring, and for the same reason: LeadHub's
            // container bindings only exist once its provider has booted.
            $this->app->make(TimelineRecorder::class)->subscribe($this->app->make('events'));
        };

        $this->app->booted(function () use ($boot): void {
            $boot();

            $this->app->booted($boot);
        });
    }

    /**
     * Put this person's mailing lists on LeadHub's contact screen.
     *
     * `method_exists` and not a version constraint: the registry arrived in
     * LeadHub 2.2, this package requires `^2.1`, and an install running the
     * older one must keep working with one panel missing rather than fatal on
     * an undefined method. Registering under a fixed key means the double
     * `booted()` above cannot produce the panel twice.
     *
     * The resolver is a closure around the container, not the object: the panel
     * needs the mailing-list repository, and resolving that here would bind the
     * flat-file/Eloquent choice at boot instead of at read time.
     */
    protected function registerContactPanel(): void
    {
        $manager = LeadHub::getFacadeRoot();

        if (! is_object($manager) || ! method_exists($manager, 'registerContactPanel')) {
            return;
        }

        $manager->registerContactPanel(
            'marketing.subscriptions',
            fn ($contact) => $this->app->make(ContactSubscriptionsPanel::class)($contact),
        );
    }

    /**
     * Registers the scheduled send exactly once.
     *
     * Not `app->booted()`: in a Statamic application those callbacks fire
     * twice, which this package already knew — `registerSiblingBridges()` above
     * says so and leans on the bridges being idempotent. A schedule
     * registration is not. Measured on a real install: `registerSchedule()` is
     * called once and the booted callback runs twice, so `schedule:list`
     * carried this command twice.
     *
     * It caused no damage, and only by accident: `onOneServer()` with a fixed
     * name means the second copy loses the mutex and is skipped. That is luck,
     * not design — the next entry added without `onOneServer()` would simply
     * run twice, and for a digest that is two mails to the same person.
     *
     * `callAfterResolving()` binds to the Schedule singleton instead, so the
     * callback runs when it is resolved, once, no matter how often the
     * application announces that it has booted.
     */
    protected function registerSchedule(): self
    {
        $this->callAfterResolving(Schedule::class, function ($schedule) {
            // withoutOverlapping, and not only onOneServer: the latter stops a
            // second SERVER from starting the run, not a second run on the same
            // one. A minute is short, and a run that takes longer than a minute
            // used to have its successor start beside it — both would find the
            // same due campaign and queue it twice.
            // withoutOverlapping(5), with the expiry spelled out. Laravel's
            // default is 1440 — a full day — and the lock is only released on
            // SIGTERM/SIGINT, not on SIGKILL, an OOM kill or a hard reboot. A
            // `schedule:run` killed that way would silence this command for
            // twenty-four hours without printing a line. Five minutes is longer
            // than any run and short enough that a lost lock heals itself.
            $schedule->command('marketing:send-scheduled')
                ->everyMinute()
                ->withoutOverlapping(5)
                ->onOneServer()
                ->name('marketing-send-scheduled');

            // The winner of an A/B test, once its wait is over. Cheap when
            // nothing is waiting: one pass over the campaigns.
            $schedule->command('marketing:send-ab-winners')
                ->everyMinute()
                ->withoutOverlapping(5)
                ->onOneServer()
                ->name('marketing-send-ab-winners');

            // Rare by design: it only finds something when a worker died mid
            // send. Every five minutes is often enough that a stalled campaign
            // moves again quickly, and rare enough that it is not in the way.
            // Same reasoning, and it matters more here: this command IS the
            // net under a dead worker. A stuck lock on the net is the failure
            // nobody would look for.
            $schedule->command('marketing:release-stale-sends')
                ->everyFiveMinutes()
                ->withoutOverlapping(10)
                ->onOneServer()
                ->name('marketing-release-stale-sends');

            // The series sync, once a night in the small hours: it catches the
            // terms nobody fired an event for — deleted rows above all, which
            // fire nothing. Short and withoutOverlapping like the others; the
            // listeners already handle the common cases the moment they
            // happen, so this is the net, not the machine.
            $schedule->command('marketing:series-sync')
                ->dailyAt('03:07')
                ->withoutOverlapping(10)
                ->onOneServer()
                ->name('marketing-series-sync');
        });

        return $this;
    }

    /**
     * Keep the dashboard item from claiming every marketing screen.
     *
     * Its URL is the parent of all the others, so the pattern Statamic
     * derives from it (`marketing(/(.*)?|$)`) matched `marketing/campaigns/x`
     * too, and being the first child it won: a campaign's breadcrumb read
     * "Marketing / Übersicht" instead of "Marketing / Kampagnen". Statamic 6
     * has no public setter for the pattern (v3–v5 had `active()`), so the
     * protected `$active` is set from inside the class scope — the property
     * `url()` itself fills, and which isActive() reads.
     */
    protected function onlyItsOwnUrl(NavItem $item): NavItem
    {
        \Closure::bind(function (): void {
            $this->active = 'marketing$';
        }, $item, NavItem::class)();

        return $item;
    }

    protected function registerNavigation(): self
    {
        Nav::extend(function ($nav) {
            $nav->create('Marketing')
                ->section('Tools')
                ->icon('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="M3.5 6.5L12 12.5L20.5 6.5"/></svg>')
                ->route('marketing.dashboard')
                ->can('view marketing')
                ->children([
                    $this->onlyItsOwnUrl(
                        $nav->item(__('marketing::nav.dashboard'))
                            ->route('marketing.dashboard')
                    ),
                    $nav->item(__('marketing::nav.campaigns'))
                        ->route('marketing.campaigns.index'),
                    $nav->item(__('marketing::nav.sequences'))
                        ->route('marketing.sequences.index'),
                    $nav->item(__('marketing::nav.lists'))
                        ->route('marketing.lists.index'),
                    $nav->item(__('marketing::nav.templates'))
                        ->route('marketing.templates.index'),
                ]);
        });

        return $this;
    }

    protected function registerPermissions(): self
    {
        Permission::extend(function () {
            Permission::group('marketing', 'Marketing', function () {
                Permission::register('view marketing')
                    ->label(__('marketing::permissions.view_marketing'))
                    ->children([
                        Permission::make('manage marketing lists')
                            ->label(__('marketing::permissions.manage_lists')),
                        Permission::make('manage marketing subscribers')
                            ->label(__('marketing::permissions.manage_subscribers')),
                        Permission::make('manage marketing templates')
                            ->label(__('marketing::permissions.manage_templates')),
                        Permission::make('manage marketing campaigns')
                            ->label(__('marketing::permissions.manage_campaigns'))
                            ->children([
                                Permission::make('send marketing campaigns')
                                    ->label(__('marketing::permissions.send_campaigns')),
                            ]),
                        Permission::make('manage marketing sequences')
                            ->label(__('marketing::permissions.manage_sequences')),
                        // Neu, nicht umbenannt. Die fuenf Rechte darueber
                        // bleiben Wort fuer Wort, wie sie sind: ein
                        // umbenanntes Recht ist ein stiller Rechteentzug fuer
                        // jede Nutzergruppe, der es zugewiesen war.
                        Permission::make('manage marketing settings')
                            ->label(__('marketing::permissions.manage_settings')),
                    ]);
            });
        });

        return $this;
    }

    protected function registerPublishables(): self
    {
        $this->publishes([
            __DIR__.'/../config/marketing.php' => config_path('marketing.php'),
        ], 'marketing-config');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/marketing'),
        ], 'marketing-views');

        $this->publishes([
            __DIR__.'/../resources/lang' => $this->app->langPath('vendor/marketing'),
        ], 'marketing-translations');

        // Das Zusammenfuehren steht in `register()`, weil es dort frueh genug
        // ist fuer die Baseline von brand-context; hier bleibt nur das
        // Veroeffentlichen.

        return $this;
    }
}
