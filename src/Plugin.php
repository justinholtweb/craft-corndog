<?php

namespace justinholtweb\corndog;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Dashboard;
use craft\services\Gc;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use justinholtweb\corndog\models\Settings;
use justinholtweb\corndog\services\Alerts;
use justinholtweb\corndog\services\Log;
use justinholtweb\corndog\services\Origins;
use justinholtweb\corndog\services\Sender;
use justinholtweb\corndog\services\Tracking;
use justinholtweb\corndog\twig\CorndogVariable;
use justinholtweb\corndog\widgets\EmailWidget;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

/**
 * Corndog — every email Craft sends, on a stick.
 *
 * @property-read Log $log
 * @property-read Tracking $tracking
 * @property-read Origins $origins
 * @property-read Sender $sender
 * @property-read Alerts $alerts
 * @property-read Settings $settings
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const PERMISSION_VIEW = 'corndog:viewLog';
    public const PERMISSION_VIEW_BODIES = 'corndog:viewBodies';
    public const PERMISSION_SEND = 'corndog:send';
    public const PERMISSION_MANAGE = 'corndog:manage';

    /** Log category used by everything in the plugin. */
    public const LOG_CATEGORY = 'corndog';

    /** Stamped on the messages Corndog sends itself, so it can recognise its own work. */
    public const HEADER = 'X-Corndog';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function config(): array
    {
        return [
            'components' => [
                'log' => Log::class,
                'tracking' => Tracking::class,
                'origins' => Origins::class,
                'sender' => Sender::class,
                'alerts' => Alerts::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerMailEvents();
        $this->registerCpRoutes();
        $this->registerSiteRoutes();
        $this->registerPermissions();
        $this->registerTwig();
        $this->registerWidgets();
        $this->registerGarbageCollection();
    }

    public function getLog(): Log
    {
        return $this->get('log');
    }

    public function getTracking(): Tracking
    {
        return $this->get('tracking');
    }

    public function getOrigins(): Origins
    {
        return $this->get('origins');
    }

    public function getSender(): Sender
    {
        return $this->get('sender');
    }

    public function getAlerts(): Alerts
    {
        return $this->get('alerts');
    }

    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser();

        // Craft does not permission-gate this for you: without the check the nav shows a link that
        // answers 403.
        if (!$user->checkPermission(self::PERMISSION_VIEW) && !$user->getIsAdmin()) {
            return null;
        }

        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('corndog', 'Corndog');

        $item['subnav'] = [
            'log' => [
                'label' => Craft::t('corndog', 'Email log'),
                'url' => 'corndog',
            ],
        ];

        if ($user->checkPermission(self::PERMISSION_SEND) || $user->getIsAdmin()) {
            $item['subnav']['test'] = [
                'label' => Craft::t('corndog', 'Send a test'),
                'url' => 'corndog/test',
            ];
        }

        if ($user->getIsAdmin()) {
            $item['subnav']['settings'] = [
                'label' => Craft::t('corndog', 'Settings'),
                'url' => 'settings/plugins/corndog',
            ];
        }

        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('corndog/settings', [
            'settings' => $this->getSettings(),
            'plugin' => $this,
        ]);
    }

    // ------------------------------------------------------------------ registration

    /**
     * The whole plugin hangs off these two events.
     *
     * They are attached to `yii\mail\BaseMailer` rather than to `craft\mail\Mailer`, and that is
     * deliberate: Yii matches class-level handlers up the inheritance chain, so this covers
     * Craft’s mailer, every plugin that builds its own mailer with `MailerHelper::createMailer()`
     * — Commerce and Formie both do, to send with per-message settings — and anything else that
     * extends a Yii mailer. One handler, every email.
     */
    private function registerMailEvents(): void
    {
        Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, function(MailEvent $event) {
            $this->getLog()->handleBeforeSend($event);
        });

        Event::on(BaseMailer::class, BaseMailer::EVENT_AFTER_SEND, function(MailEvent $event) {
            $this->getLog()->handleAfterSend($event);
        });
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules += [
                'corndog' => 'corndog/messages/index',
                'corndog/messages' => 'corndog/messages/index',
                'corndog/message/<messageId:\d+>' => 'corndog/messages/detail',
                'corndog/message/<messageId:\d+>/body' => 'corndog/messages/body',
                'corndog/message/<messageId:\d+>/resend' => 'corndog/messages/resend',
                'corndog/test' => 'corndog/tools/test',
            ];
        });
    }

    /**
     * Tracking endpoints live on the site, not the control panel: a pixel in an email is loaded by
     * a stranger’s mail client, which has no control panel session and never will.
     */
    private function registerSiteRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules += [
                'corndog/o/<key:[A-Za-z0-9]{32}>' => 'corndog/track/open',
                'corndog/c/<key:[A-Za-z0-9]{32}>' => 'corndog/track/click',
            ];
        });
    }

    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('corndog', 'Corndog'),
                'permissions' => [
                    self::PERMISSION_VIEW => [
                        'label' => Craft::t('corndog', 'View the email log'),
                        'nested' => [
                            self::PERMISSION_VIEW_BODIES => [
                                'label' => Craft::t('corndog', 'Read message bodies'),
                            ],
                            self::PERMISSION_SEND => [
                                'label' => Craft::t('corndog', 'Resend messages and send tests'),
                            ],
                            self::PERMISSION_MANAGE => [
                                'label' => Craft::t('corndog', 'Delete log entries'),
                            ],
                        ],
                    ],
                ],
            ];
        });
    }

    private function registerTwig(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('corndog', CorndogVariable::class);
        });
    }

    private function registerWidgets(): void
    {
        Event::on(Dashboard::class, Dashboard::EVENT_REGISTER_WIDGET_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = EmailWidget::class;
        });
    }

    /**
     * The log is capped by age and by row count, and garbage collection is where that happens.
     *
     * Pruning on write would put the cost on whoever happened to trigger the five-thousandth
     * email, which is both unfair and unpredictable — and that person is usually a customer
     * waiting on a password reset.
     */
    private function registerGarbageCollection(): void
    {
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $this->getLog()->prune();
        });
    }
}
