<?php

namespace justinholtweb\corndog\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\corndog\db\Table;
use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\Plugin;
use Throwable;

/**
 * “Your site has stopped being able to send email” is the one thing a mail log knows that nobody
 * is watching for.
 *
 * Alerting on the first failure would mean an alert every time somebody typos an address, so the
 * trigger is a threshold inside a window: several failures close together, which is what a broken
 * transport looks like and a bad address does not.
 */
class Alerts extends Component
{
    private const CACHE_KEY = 'corndog.lastFailureAlert';

    /** Guards the obvious loop: the alert email failing, which triggers an alert. */
    private bool $sending = false;

    public function messageFailed(int $id): void
    {
        $settings = Plugin::getInstance()->getSettings();

        if (!$settings->alertOnFailure || $this->sending) {
            return;
        }

        try {
            $this->maybeAlert($id, $settings->alertThreshold, $settings->alertWindow, $settings->alertCooldown, $settings->alertTo);
        } catch (Throwable $e) {
            Craft::warning('Could not send a failure alert: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
        }
    }

    public function getRecentFailureCount(int $minutes): int
    {
        return (int)(new Query())
            ->from(Table::MESSAGES)
            ->where(['status' => LoggedMessage::STATUS_FAILED])
            ->andWhere(['>=', 'dateCreated', Db::prepareDateForDb((new DateTime())->modify("-$minutes minutes"))])
            ->count();
    }

    private function maybeAlert(int $id, int $threshold, int $window, int $cooldown, string $to): void
    {
        $log = Plugin::getInstance()->getLog();
        $message = $log->getMessageById($id);

        // Never alert about our own alert, however it failed.
        if ($message !== null && $message->sourceHandle === 'corndog') {
            return;
        }

        if ($this->getRecentFailureCount($window) < $threshold) {
            return;
        }

        $cache = Craft::$app->getCache();

        if ($cache->get(self::CACHE_KEY)) {
            return;
        }

        $address = $to !== '' ? $to : App::parseEnv(App::mailSettings()->fromEmail);

        if (!$address) {
            return;
        }

        $count = $this->getRecentFailureCount($window);
        $site = Craft::$app->getSites()->getPrimarySite()->getName();

        $body = Craft::t('corndog', "{count} emails have failed to send from {site} in the last {window} minutes.\n\nThe most recent failure was:\n\n  Subject: {subject}\n  To: {to}\n  Error: {error}\n\nThe full log is at {url}", [
            'count' => $count,
            'site' => $site,
            'window' => $window,
            'subject' => $message?->subject ?: '—',
            'to' => $message?->getToLine() ?: '—',
            'error' => $message?->error ?: '—',
            'url' => UrlHelper::cpUrl('corndog', ['status' => LoggedMessage::STATUS_FAILED]),
        ]);

        $this->sending = true;

        try {
            Plugin::getInstance()->getSender()->sendTest(
                [$address],
                Craft::t('corndog', '[{site}] Email is failing to send', ['site' => $site]),
                $body,
                [],
                'alert'
            );
        } finally {
            $this->sending = false;
        }

        // The cooldown lives in the cache rather than in a settings row: it is a fact about this
        // moment, not a configuration, and project config is the wrong place for either.
        $cache->set(self::CACHE_KEY, time(), $cooldown * 60);
    }
}
