<?php

namespace justinholtweb\corndog\controllers;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\web\Controller;
use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The log screen, one message, and everything you can do to a message.
 */
class MessagesController extends Controller
{
    private const PER_PAGE = 50;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePermission(Plugin::PERMISSION_VIEW);

        return true;
    }

    public function actionIndex(): Response
    {
        $log = Plugin::getInstance()->getLog();
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $options = $this->filterOptions();
        $options['limit'] = self::PER_PAGE;
        $options['offset'] = ($page - 1) * self::PER_PAGE;

        $total = $log->getTotal($options);

        return $this->renderTemplate('corndog/_index', [
            'messages' => $log->getMessages($options),
            'summary' => $log->getSummary(30),
            'daily' => $log->getDaily(30),
            'sources' => $log->getSources(),
            'total' => $total,
            'page' => $page,
            'pageCount' => (int)ceil($total / self::PER_PAGE),
            'options' => $options,
            'settings' => Plugin::getInstance()->getSettings(),
            'canManage' => $this->userCan(Plugin::PERMISSION_MANAGE),
            'canSend' => $this->userCan(Plugin::PERMISSION_SEND),
        ]);
    }

    public function actionDetail(int $messageId): Response
    {
        $message = $this->messageById($messageId);
        $canReadBodies = $this->userCan(Plugin::PERMISSION_VIEW_BODIES);

        return $this->renderTemplate('corndog/_detail', [
            'message' => $message,
            'events' => Plugin::getInstance()->getTracking()->getEventsForMessage($messageId),
            'resentFrom' => $message->resentFromId ? Plugin::getInstance()->getLog()->getMessageById($message->resentFromId) : null,
            'canReadBodies' => $canReadBodies,
            'canManage' => $this->userCan(Plugin::PERMISSION_MANAGE),
            'canSend' => $this->userCan(Plugin::PERMISSION_SEND),
        ]);
    }

    /**
     * The body, on its own, in an iframe.
     *
     * An HTML email is a whole document with its own styles, and dropping one into the control
     * panel’s DOM lets it restyle the control panel. An iframe with a sandbox attribute is the
     * only honest way to show somebody what an email looked like.
     */
    public function actionBody(int $messageId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW_BODIES);

        $message = $this->messageById($messageId);
        $html = $message->htmlBody;

        if ($html === null || $html === '') {
            $html = '<pre style="font:14px/1.5 ui-monospace,SFMono-Regular,Menlo,monospace;white-space:pre-wrap;padding:16px">'
                . Craft::$app->getFormatter()->asText((string)$message->textBody)
                . '</pre>';
        }

        $this->response->format = Response::FORMAT_RAW;
        $this->response->getHeaders()
            ->set('Content-Type', 'text/html; charset=utf-8')
            // A stored email body is untrusted markup from whoever composed it.
            ->set('Content-Security-Policy', "default-src 'none'; img-src * data:; style-src 'unsafe-inline'; font-src *")
            ->set('X-Frame-Options', 'SAMEORIGIN');
        $this->response->content = $html;

        return $this->response;
    }

    /**
     * The form on GET, the send on POST.
     *
     * `$messageId` is nullable because Yii only binds action arguments from *query* parameters —
     * the CP route supplies it on the way in, and the posted form has to be read from the body or
     * the action answers “missing required parameters”.
     */
    public function actionResend(?int $messageId = null): Response
    {
        $this->requirePermission(Plugin::PERMISSION_SEND);

        $messageId ??= (int)$this->request->getRequiredBodyParam('messageId');
        $message = $this->messageById($messageId);

        if (!$this->request->getIsPost()) {
            return $this->renderTemplate('corndog/_resend', [
                'message' => $message,
                'canReadBodies' => $this->userCan(Plugin::PERMISSION_VIEW_BODIES),
            ]);
        }

        $this->requirePostRequest();

        $overrides = array_filter([
            'to' => $this->request->getBodyParam('to'),
            'cc' => $this->request->getBodyParam('cc'),
            'bcc' => $this->request->getBodyParam('bcc'),
            'subject' => $this->request->getBodyParam('subject'),
            'htmlBody' => $this->request->getBodyParam('htmlBody'),
            'textBody' => $this->request->getBodyParam('textBody'),
        ], static fn($value) => $value !== null);

        $result = Plugin::getInstance()->getSender()->resend($message, $overrides);

        if (!$result['success']) {
            $this->setFailFlash(Craft::t('corndog', 'Couldn’t send: {error}', ['error' => $result['error']]));

            return $this->renderTemplate('corndog/_resend', [
                'message' => $message,
                'canReadBodies' => $this->userCan(Plugin::PERMISSION_VIEW_BODIES),
            ]);
        }

        $this->setSuccessFlash(Craft::t('corndog', 'Sent again.'));

        return $this->redirect($result['messageId'] ? "corndog/message/{$result['messageId']}" : 'corndog');
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        $ids = $this->request->getBodyParam('ids');
        $ids = is_array($ids) ? array_map('intval', $ids) : [(int)$this->request->getRequiredBodyParam('id')];

        $deleted = Plugin::getInstance()->getLog()->deleteById($ids);

        if ($this->request->getAcceptsJson()) {
            return $this->asSuccess(Craft::t('corndog', '{count} deleted.', ['count' => $deleted]));
        }

        $this->setSuccessFlash(Craft::t('corndog', '{count} deleted.', ['count' => $deleted]));

        return $this->redirectToPostedUrl();
    }

    /**
     * Delete everything the current filters match — not the whole table.
     *
     * “Clear the log” on a screen that is showing failures should clear the failures. Anything
     * else is a button that does something other than what the screen said it would.
     */
    public function actionClear(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_MANAGE);

        $deleted = Plugin::getInstance()->getLog()->clear($this->filterOptions());

        $this->setSuccessFlash(Craft::t('corndog', '{count} entries deleted.', ['count' => $deleted]));

        return $this->redirectToPostedUrl();
    }

    public function actionExport(): Response
    {
        $options = $this->filterOptions();
        $options['limit'] = 10000;
        $options['offset'] = 0;

        $messages = Plugin::getInstance()->getLog()->getMessages($options);
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, [
            'Date', 'Status', 'Error', 'Subject', 'From', 'To', 'Cc', 'Bcc', 'Source', 'Origin',
            'Transport', 'Message ID', 'Opens', 'Clicks', 'Size',
        ]);

        foreach ($messages as $message) {
            fputcsv($handle, [
                $message->dateCreated?->format('Y-m-d H:i:s'),
                $message->status,
                $message->error,
                $message->subject,
                $message->getFromLine(),
                $message->getToLine(),
                implode(', ', array_column($message->ccAddresses, 'email')),
                implode(', ', array_column($message->bccAddresses, 'email')),
                $message->sourceLabel,
                trim(($message->originClass ?? '') . ($message->originMethod ? '::' . $message->originMethod : '')),
                $message->transport,
                $message->messageId,
                $message->opens,
                $message->clicks,
                $message->size,
            ]);
        }

        rewind($handle);
        $csv = (string)stream_get_contents($handle);
        fclose($handle);

        return $this->response->sendContentAsFile($csv, 'corndog-email-log-' . date('Y-m-d') . '.csv', [
            'mimeType' => 'text/csv',
        ]);
    }

    private function messageById(int $id): LoggedMessage
    {
        $message = Plugin::getInstance()->getLog()->getMessageById($id);

        if ($message === null) {
            throw new NotFoundHttpException('Message not found');
        }

        return $message;
    }

    private function filterOptions(): array
    {
        $from = $this->request->getQueryParam('dateFrom');
        $to = $this->request->getQueryParam('dateTo');

        return [
            'search' => trim((string)$this->request->getQueryParam('search', '')),
            'status' => $this->request->getQueryParam('status'),
            'source' => $this->request->getQueryParam('source'),
            'siteId' => $this->request->getQueryParam('siteId'),
            'opened' => (bool)$this->request->getQueryParam('opened'),
            'dateFrom' => $from ? DateTimeHelper::toDateTime($from) ?: null : null,
            'dateTo' => $to ? DateTimeHelper::toDateTime($to)?->modify('+1 day') ?: null : null,
            'sort' => $this->request->getQueryParam('sort', 'dateCreated'),
            'direction' => $this->request->getQueryParam('direction', 'desc'),
        ];
    }

    private function userCan(string $permission): bool
    {
        $user = Craft::$app->getUser();

        return $user->getIsAdmin() || $user->checkPermission($permission);
    }
}
