<?php

namespace justinholtweb\corndog\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\corndog\helpers\Addresses;
use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\Plugin;
use yii\console\ExitCode;

/**
 * `craft corndog/email/…` — the log from a terminal, and a send that does not need a browser.
 */
class EmailController extends Controller
{
    /** Days to report on. */
    public int $days = 7;

    /** Say what would be deleted without deleting it. */
    public bool $dryRun = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);

        return match ($actionID) {
            'stats' => array_merge($options, ['days']),
            'prune' => array_merge($options, ['dryRun']),
            default => $options,
        };
    }

    /**
     * Trim the log to the retention settings.
     */
    public function actionPrune(): int
    {
        $log = Plugin::getInstance()->getLog();

        if ($this->dryRun) {
            $settings = Plugin::getInstance()->getSettings();
            $this->stdout("Retention: {$settings->retentionDays} days, cap {$settings->maxRows} rows.\n");
            $this->stdout('Rows now: ' . $log->getTotal() . "\n");

            return ExitCode::OK;
        }

        $deleted = $log->prune();
        $this->stdout("Pruned $deleted entries.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Delete every entry in the log.
     */
    public function actionClear(): int
    {
        if ($this->interactive && !$this->confirm('Delete the entire email log?')) {
            return ExitCode::OK;
        }

        $deleted = Plugin::getInstance()->getLog()->clear();
        $this->stdout("Deleted $deleted entries.\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * Send a test message and report what happened.
     *
     * @param string $to Where to send it.
     */
    public function actionTest(string $to): int
    {
        $result = Plugin::getInstance()->getSender()->sendTest(Addresses::emails(Addresses::parseList($to)));

        if ($result['success']) {
            $this->stdout("Sent to $to.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        $this->stderr('Failed: ' . ($result['error'] ?? 'no reason given') . "\n", Console::FG_RED);

        return ExitCode::UNSPECIFIED_ERROR;
    }

    /**
     * What has been going out, and what has not.
     */
    public function actionStats(): int
    {
        $log = Plugin::getInstance()->getLog();
        $summary = $log->getSummary($this->days);

        $this->stdout("Last {$this->days} days\n", Console::BOLD);
        $this->stdout("  Total     {$summary['total']}\n");
        $this->stdout("  Sent      {$summary['sent']}\n", Console::FG_GREEN);
        $this->stdout("  Failed    {$summary['failed']}\n", $summary['failed'] > 0 ? Console::FG_RED : Console::FG_GREY);
        $this->stdout("  Not sent  {$summary['blocked']}\n");
        $this->stdout("  Opens     {$summary['opens']} across {$summary['opened']} messages\n");
        $this->stdout("  Clicks    {$summary['clicks']} across {$summary['clicked']} messages\n\n");

        $this->stdout("By sender\n", Console::BOLD);

        foreach ($log->getSources() as $source) {
            $this->stdout(sprintf("  %-40s %d\n", $source['label'], $source['total']));
        }

        $failures = $log->getMessages(['status' => LoggedMessage::STATUS_FAILED, 'limit' => 5]);

        if ($failures) {
            $this->stdout("\nMost recent failures\n", Console::BOLD);

            foreach ($failures as $failure) {
                $this->stdout(sprintf(
                    "  %s  %s\n    %s\n",
                    $failure->dateCreated?->format('Y-m-d H:i'),
                    $failure->subject ?: '(no subject)',
                    $failure->error ?: 'no error recorded'
                ));
            }
        }

        return ExitCode::OK;
    }
}
