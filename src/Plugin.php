<?php

namespace digitaldiff\diffbase;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\base\WidgetInterface;
use craft\controllers\DashboardController;
use craft\events\RegisterComponentTypesEvent;
use craft\services\Dashboard;
use craft\web\UrlManager;
use craft\events\RegisterUrlRulesEvent;
use craft\web\twig\variables\Cp;
use craft\events\RegisterCpNavItemsEvent;
use craft\events\RegisterTemplateRootsEvent;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\web\View;
use craft\widgets\MissingWidget;
use digitaldiff\diffbase\widgets\NewsWidget;
use digitaldiff\diffbase\widgets\SupportWidget;
use digitaldiff\diffbase\widgets\TechWidget;
use Throwable;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use yii\base\ActionEvent;
use yii\base\Controller;
use yii\base\Event;
use digitaldiff\diffbase\models\Settings;
use digitaldiff\diffbase\services\ApiService;
use yii\base\Exception;

use digitaldiff\diffbase\widgets\ContactWidget;
use digitaldiff\diffbase\widgets\MessageWidget;

/**
 * Main plugin class for the "diff. base plugin".
 *
 * This class handles the initialization of the plugin, including:
 * - Registering template paths
 * - Defining custom URL rules for the site and control panel
 * - Adding a custom navigation item to the control panel (admin-only)
 * - Providing a settings model and rendering the settings page
 */
class Plugin extends BasePlugin
{
    /**
     * @var string The schema version of the plugin.
     */
    public string $schemaVersion = '1.0.0';

    /**
     * @var bool Indicates whether the plugin has a control panel settings page.
     */
    public bool $hasCpSettings = true;

    /**
     * @var string[] The dashboard widget types provided by the plugin.
     */
    public const WIDGET_TYPES = [
        ContactWidget::class,
        MessageWidget::class,
        NewsWidget::class,
        SupportWidget::class,
        TechWidget::class,
    ];

    /**
     * @var string User preference holding the widgets a user added themselves, while the
     * plugin's widgets replace them on the dashboard.
     */
    private const WIDGET_BACKUP_PREFERENCE = 'diffbaseWidgets';

    /**
     * @var string User preference holding the layout version the plugin's widgets were set up with.
     */
    private const WIDGET_VERSION_PREFERENCE = 'diffbaseWidgetsVersion';

    /**
     * @var int Version of the widget layout (see `_widgetLayout()`). Raise it whenever the layout
     * changes, so every dashboard gets rebuilt on its next visit.
     */
    private const WIDGET_VERSION = 1;

    /**
     * Configures the plugin's components.
     *
     * @return array The configuration array for the plugin's components.
     */
    public static function config(): array
    {
        return [
            'components' => [
                'apiService' => ApiService::class, // Registers the ApiService for business logic
            ],
        ];
    }

    /**
     * Initializes the plugin.
     *
     * This method is called automatically when the plugin is loaded. It sets up
     * aliases, registers template paths, defines URL rules, and adds a control panel
     * navigation item (visible only to admins).
     * @throws Throwable
     */
    public function init(): void
    {
        parent::init();

        // Set an alias for the plugin's base path
        Craft::setAlias('@digitaldiff/diffbase', $this->getBasePath());

        // Register the template path for the plugin (site and CP)
        $templateRoot = function(RegisterTemplateRootsEvent $event) {
            $event->roots['diffbase'] = __DIR__ . '/templates';
        };
        Event::on(View::class, View::EVENT_REGISTER_SITE_TEMPLATE_ROOTS, $templateRoot);
        Event::on(View::class, View::EVENT_REGISTER_CP_TEMPLATE_ROOTS, $templateRoot);

        // Register site URL rules for the plugin's API
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules['api/info'] = 'diffbase/api/info'; // API Endpoint for general info
                // $event->rules['diffbase/support/send-email'] = 'diffbase/support/send-email'; // Support E-Mail
                $event->rules['actions/diffbase/update/composer-update'] = 'diffbase/update/composer-update'; // Composer Update Action
                $event->rules['actions/diffbase/update/craft-update'] = 'diffbase/update/craft-update'; // Craft Update Action
                $event->rules['actions/diffbase/update/queue-run'] = 'diffbase/update/queue-run'; // Queue Run Action
            }
        );

        // Register control panel URL rules for the plugin
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function (RegisterUrlRulesEvent $event) {
                $event->rules['diffbase'] = 'diffbase/cp/index'; // Maps 'diffbase' to CpController::actionIndex
                $event->rules['diffbase/<action:\w+>'] = 'diffbase/cp/<action>'; // Maps dynamic actions
            }
        );

        // Add a custom navigation item to the control panel (admin-only)
        Event::on(
            Cp::class,
            Cp::EVENT_REGISTER_CP_NAV_ITEMS,
            function(RegisterCpNavItemsEvent $event) {
                // Check if the current user is an admin
                if (Craft::$app->getUser()->getIsAdmin()) {
                    $event->navItems[] = [
                        'label' => 'diff. base plugin', // Label for the navigation item
                        'url' => 'diffbase', // URL for the navigation item
                        'icon' => '@digitaldiff/diffbase/icon-mask.svg', // Icon for the navigation item
                        'order' => 9999, // Position at the bottom of the navigation menu
                    ];
                }
            }
        );

        Event::on(
            Dashboard::class,
            Dashboard::EVENT_REGISTER_WIDGET_TYPES,
            function (RegisterComponentTypesEvent $event) {
                $event->types = array_merge($event->types, self::WIDGET_TYPES);
            }
        );

        // Dashboard widgets: only synced when the dashboard page itself is opened. Not in init(),
        // where Craft isn't fully initialized yet, and not on every CP request (AJAX polling etc.)
        Event::on(
            DashboardController::class,
            Controller::EVENT_BEFORE_ACTION,
            function (ActionEvent $event) {
                if ($event->action->id === 'index') {
                    $this->_syncDashboard();
                }
            }
        );

        // Feedback button (Marker.io) for non-admins, independent of the widgets, unless disabled in the plugin view
        if (Craft::$app->getRequest()->getIsCpRequest() && !$this->getSettings()->disableFeedback) {
            $this->_registerMarkerIo();
        }
    }

    /**
     * Brings the current user's dashboard in line with the "disableWidgets" setting: sets up the
     * plugin's widgets if they're missing or outdated, or removes them and restores the user's own.
     *
     * Runs before DashboardController::actionIndex() only, so other CP pages and AJAX requests
     * don't touch the widgets.
     *
     * @throws Throwable
     */
    private function _syncDashboard(): void
    {
        // The event fires before Craft enforces the login
        if (Craft::$app->getUser()->getIsGuest()) {
            return;
        }

        if ($this->getSettings()->disableWidgets) {
            $this->_removeWidgetsFromDashboard();
            return;
        }

        if (!$this->_dashboardIsUpToDate()) {
            $this->_addWidgetsToDashboard();
        }

        // Users can't add or rearrange widgets while the plugin manages the dashboard
        Craft::$app->getView()->registerCss(<<<CSS
        #newwidgetmenubtn,
        #widgetManagerBtn {
            display: none;
        }
        CSS);
    }

    /**
     * Returns the widgets the plugin puts on the dashboard, in order. Used both to set them up and
     * to check whether a dashboard is up to date.
     *
     * @return array<array{type: class-string<WidgetInterface>, colspan: int|null, config: array}>
     */
    private function _widgetLayout(): array
    {
        $layout = [
            ['type' => MessageWidget::class, 'colspan' => 2, 'config' => []],
            ['type' => ContactWidget::class, 'colspan' => null, 'config' => []],
        ];

        for ($i = 0; $i < 8; $i++) {
            $layout[] = ['type' => TechWidget::class, 'colspan' => 1, 'config' => ['offset' => $i]];
        }

        return $layout;
    }

    /**
     * Returns whether the current user's dashboard holds exactly the plugin's widgets, set up by
     * the current layout version. Anything else (missing or foreign widgets, older layout) means
     * it has to be rebuilt.
     */
    private function _dashboardIsUpToDate(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        // First visit: Craft would add its default widgets, so there's nothing to keep
        if (!$user->hasDashboard || $user->getPreference(self::WIDGET_VERSION_PREFERENCE) !== self::WIDGET_VERSION) {
            return false;
        }

        $widgets = Craft::$app->getDashboard()->getAllWidgets();
        $layout = $this->_widgetLayout();

        if (count($widgets) !== count($layout)) {
            return false;
        }

        foreach (array_values($widgets) as $i => $widget) {
            if (get_class($widget) !== $layout[$i]['type'] || !$this->_isPluginWidget($widget)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Registers the feedback button on every control panel page. Marker.io (bug reporting tool)
     * is only loaded once the user clicks the button.
     *
     * Hooked into full page renders only, so AJAX responses (slideouts, modals) don't add the
     * button a second time.
     */
    private function _registerMarkerIo(): void
    {
        Event::on(
            View::class,
            View::EVENT_BEFORE_RENDER_PAGE_TEMPLATE,
            function () {
                // Checked here rather than in init(), where Craft isn't fully initialized yet.
                // Not shown on the login page, nor to admins.
                $webUser = Craft::$app->getUser();
                if ($webUser->getIsGuest() || $webUser->getIsAdmin()) {
                    return;
                }

                $view = Craft::$app->getView();
                $user = $webUser->getIdentity();

                // Prefills the reporter in the Marker.io form with the current Craft user. Without a
                // full name the system name is used, as Marker.io offers no way to enter it.
                $reporter = Json::encode([
                    'email' => $user->email,
                    'fullName' => $user->fullName ?? Craft::$app->getSystemName(),
                ]);

                // Feedback tab floating on the right edge, vertically centered
                $view->registerHtml(Html::button(Craft::t('diffbase', 'Feedback geben'), [
                    'class' => 'btn submit diffbase-feedback js-marker-feedback',
                ]));
                $view->registerCss(<<<CSS
                    .btn.diffbase-feedback {
                        position: fixed;
                        top: 50%;
                        right: 0;
                        z-index: 99;
                        transform: translateY(-50%) rotate(180deg);
                        writing-mode: vertical-rl;
                        height: auto;
                        padding: 14px 8px;
                        border-radius: 0 var(--large-border-radius) var(--large-border-radius) 0;
                    }
                CSS);

                // Load the Marker.io script on click, then hand over to Marker.io's own button
                $view->registerJs(<<<JS
                    $(document).on('click', '.js-marker-feedback', function (e) {
                        e.preventDefault();

                        // Still loading from an earlier click
                        if (window.Marker) {
                            return;
                        }

                        window.markerConfig = {
                            project: '69e9e09e6db37199a4367b01',
                            source: 'snippet'
                        };
                        !function(e,r,a){if(!e.__Marker){e.__Marker={};var t=[],n={__cs:t};["show","hide","isVisible","capture","cancelCapture","unload","reload","isExtensionInstalled","setReporter","clearReporter","setCustomData","on","off"].forEach(function(e){n[e]=function(){var r=Array.prototype.slice.call(arguments);r.unshift(e),t.push(r)}}),e.Marker=n;var s=r.createElement("script");s.async=1,s.src="https://edge.marker.io/latest/shim.js";var i=r.getElementsByTagName("script")[0];i.parentNode.insertBefore(s,i)}}(window,document);

                        // Marker.io replays queued calls before it has loaded the project, so queued
                        // setReporter()/capture() calls run too early. Wait for its "load" event instead.
                        Marker.on('load', function () {
                            Marker.setReporter({$reporter});

                            // Marker.io's floating button replaces ours from here on
                            Marker.show();
                            $('.js-marker-feedback').remove();

                            Marker.capture();
                        });
                    });
                JS);
            }
        );

        Craft::info('Marker.io Bug-Reporting-Tool wurde im Control Panel registriert', __METHOD__);
    }

    /**
     * @throws Throwable
     */
    private function _addWidgetsToDashboard(): void
    {

        $user = Craft::$app->getUser()->getIdentity();

        $dashboardService = Craft::$app->getDashboard();

        // On a user's first dashboard visit, getAllWidgets() adds Craft's default widgets —
        // those weren't added by the user and don't need to be remembered
        $isFirstDashboard = !$user->hasDashboard;

        // Remove all existing widgets, remembering the ones the user added themselves so they
        // can be restored when the plugin's widgets get disabled
        $userWidgets = [];
        foreach ($dashboardService->getAllWidgets() as $widget) {
            if (!$isFirstDashboard && !$this->_isPluginWidget($widget)) {
                $userWidgets[] = [
                    'type' => get_class($widget),
                    'settings' => $widget->getSettings(),
                    'colspan' => $widget->colspan,
                ];
            }
            $dashboardService->deleteWidgetById($widget->id);
        }

        if ($userWidgets) {
            $backup = $user->getPreference(self::WIDGET_BACKUP_PREFERENCE) ?? [];
            Craft::$app->getUsers()->saveUserPreferences($user, [
                self::WIDGET_BACKUP_PREFERENCE => array_merge($backup, $userWidgets),
            ]);
        }

        // Add the widgets, marked with `addedByPlugin` so they can be told apart from
        // widgets a user adds (see AddedByPluginTrait)
        foreach ($this->_widgetLayout() as $item) {
            $widget = new $item['type'](['addedByPlugin' => true] + $item['config']);
            if (!$dashboardService->saveWidget($widget)) {
                Craft::error('Could not save the ' . $item['type'] . ' widget: ' . Json::encode($widget->getErrors()), __METHOD__);
                continue;
            }
            if ($item['colspan']) {
                $dashboardService->changeWidgetColspan($widget->id, $item['colspan']);
            }
        }

        Craft::$app->getUsers()->saveUserPreferences($user, [
            self::WIDGET_VERSION_PREFERENCE => self::WIDGET_VERSION,
        ]);
    }

    /**
     * Removes the plugin's widgets from the current user's dashboard and restores the
     * widgets the user had added themselves before `_addWidgetsToDashboard()` replaced them.
     *
     * @throws Throwable
     */
    private function _removeWidgetsFromDashboard(): void
    {
        $user = Craft::$app->getUser()->getIdentity();
        $dashboardService = Craft::$app->getDashboard();

        // Clear the layout version, so the widgets get set up again once they're enabled
        if ($user->getPreference(self::WIDGET_VERSION_PREFERENCE) !== null) {
            Craft::$app->getUsers()->saveUserPreferences($user, [self::WIDGET_VERSION_PREFERENCE => null]);
        }

        foreach ($dashboardService->getAllWidgets() as $widget) {
            if ($this->_isPluginWidget($widget)) {
                $dashboardService->deleteWidgetById($widget->id);
            }
        }

        $backup = $user->getPreference(self::WIDGET_BACKUP_PREFERENCE);
        if (!$backup) {
            return;
        }

        foreach ($backup as $config) {
            $widget = $dashboardService->createWidget([
                'type' => $config['type'],
                'settings' => $config['settings'],
            ]);

            // Skip widgets whose type is no longer installed, or that don't validate anymore
            if ($widget instanceof MissingWidget || !$dashboardService->saveWidget($widget)) {
                continue;
            }

            if ($config['colspan']) {
                $dashboardService->changeWidgetColspan($widget->id, $config['colspan']);
            }
        }

        Craft::$app->getUsers()->saveUserPreferences($user, [self::WIDGET_BACKUP_PREFERENCE => null]);
    }

    /**
     * Returns whether a widget was added by the plugin (`addedByPlugin` true) or saved by a
     * plugin version before that flag existed (null). Widgets a user added themselves (false) —
     * including diff. widgets — and widgets of other types are not.
     */
    private function _isPluginWidget(WidgetInterface $widget): bool
    {
        return in_array(get_class($widget), self::WIDGET_TYPES, true) && $widget->addedByPlugin !== false;
    }

    /**
     * Creates the settings model for the plugin.
     *
     * @return Settings The settings model instance.
     */
    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }

    /**
     * Renders the settings page for the plugin.
     *
     * @return string|null The rendered HTML for the settings page.
     *
     * @throws SyntaxError If there is a syntax error in the Twig template.
     * @throws Exception If an error occurs during rendering.
     * @throws RuntimeError If a runtime error occurs in the Twig template.
     * @throws LoaderError If the Twig template cannot be loaded.
     */
    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('diffbase/settings', [
            'plugin' => $this, // Passes the plugin instance to the template
            'settings' => $this->getSettings(), // Passes the settings model to the template
        ]);
    }
}
