<?php

namespace justinholtweb\corndog\controllers;

use Craft;
use craft\helpers\App;
use craft\web\Controller;
use justinholtweb\corndog\helpers\Addresses;
use justinholtweb\corndog\Plugin;
use yii\web\Response;

/**
 * The test message, and the housekeeping buttons.
 *
 * Craft has its own “test email” button in Settings → Email, and it answers one question: did the
 * transport accept a message addressed to you. This one answers the question after it — what
 * exactly went out, with which headers, from which transport, and what the server said back — by
 * being an ordinary send that lands in the log like everything else.
 */
class ToolsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_SEND);

        return true;
    }

    public function actionTest(): Response
    {
        $settings = App::mailSettings();
        $result = null;
        $values = [
            'to' => (string)$this->request->getBodyParam('to', ''),
            'subject' => (string)$this->request->getBodyParam('subject', ''),
            'body' => (string)$this->request->getBodyParam('body', ''),
            'headers' => $this->request->getBodyParam('headers', []),
        ];

        if ($this->request->getIsPost()) {
            $this->requirePostRequest();

            $headers = [];

            foreach (is_array($values['headers']) ? $values['headers'] : [] as $row) {
                if (is_array($row) && !empty($row['name'])) {
                    $headers[(string)$row['name']] = (string)($row['value'] ?? '');
                }
            }

            $result = Plugin::getInstance()->getSender()->sendTest(
                Addresses::emails(Addresses::parseList($values['to'])),
                $values['subject'] ?: null,
                $values['body'] ?: null,
                $headers
            );
        }

        return $this->renderTemplate('corndog/tools/_test', [
            'result' => $result,
            'values' => $values,
            'fromEmail' => App::parseEnv($settings->fromEmail),
            'fromName' => App::parseEnv($settings->fromName),
            'transport' => $settings->transportType,
            'stopSending' => Plugin::getInstance()->getSettings()->stopSending,
        ]);
    }

    public function actionPrune(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        $deleted = Plugin::getInstance()->getLog()->prune();

        $this->setSuccessFlash(Craft::t('corndog', '{count} entries pruned.', ['count' => $deleted]));

        return $this->redirectToPostedUrl();
    }
}
