<?php

namespace justinholtweb\corndog\widgets;

use Craft;
use craft\base\Widget;
use craft\web\View;
use justinholtweb\corndog\Plugin;

/**
 * A dashboard widget that answers the only question worth a dashboard slot: is mail still going
 * out, and has anything failed lately.
 */
class EmailWidget extends Widget
{
    /** Days the widget counts over. */
    public int $days = 7;

    public static function displayName(): string
    {
        return Craft::t('corndog', 'Email');
    }

    public static function icon(): ?string
    {
        return Craft::getAlias('@justinholtweb/corndog/icon-mask.svg');
    }

    public static function isSelectable(): bool
    {
        $user = Craft::$app->getUser();

        return $user->getIsAdmin() || $user->checkPermission(Plugin::PERMISSION_VIEW);
    }

    public function getTitle(): ?string
    {
        return Craft::t('corndog', 'Email');
    }

    public function getSettingsHtml(): ?string
    {
        // Rendered with the template mode named rather than inherited: a widget is control panel
        // markup wherever it is asked for, and something else may well have left the view in site
        // mode.
        return Craft::$app->getView()->renderTemplate('corndog/_widget-settings', [
            'widget' => $this,
        ], View::TEMPLATE_MODE_CP);
    }

    public function getBodyHtml(): ?string
    {
        $log = Plugin::getInstance()->getLog();

        return Craft::$app->getView()->renderTemplate('corndog/_widget', [
            'summary' => $log->getSummary($this->days),
            'days' => $this->days,
            'recent' => $log->getMessages(['limit' => 5]),
        ], View::TEMPLATE_MODE_CP);
    }

    protected function defineRules(): array
    {
        return array_merge(parent::defineRules(), [
            [['days'], 'integer', 'min' => 1, 'max' => 90],
        ]);
    }
}
