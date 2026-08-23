<?php

namespace justinholtweb\corndog\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use craft\mail\Message as CraftMessage;
use justinholtweb\corndog\helpers\Addresses;
use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\Plugin;
use Throwable;

/**
 * Sending: resends, forwards and the test message.
 *
 * Everything here goes back through `Craft::$app->getMailer()`, so every one of them is logged
 * like any other email — including the failures, which is the point of testing from inside the
 * plugin rather than from a terminal.
 */
class Sender extends Component
{
    /**
     * Send a logged message again, with anything the operator changed on the way.
     *
     * @param array{to?: string, cc?: string, bcc?: string, subject?: string, htmlBody?: string, textBody?: string} $overrides
     * @return array{success: bool, error: string|null, messageId: int|null}
     */
    public function resend(LoggedMessage $message, array $overrides = []): array
    {
        $email = $this->compose($message->siteId, 'resend');

        $to = isset($overrides['to']) && trim($overrides['to']) !== ''
            ? Addresses::parseList($overrides['to'])
            : $message->toAddresses;

        if ($to === []) {
            return ['success' => false, 'error' => Craft::t('corndog', 'There is nobody to send this to.'), 'messageId' => null];
        }

        $email->setTo(Addresses::forMailer($to));

        $cc = isset($overrides['cc']) ? Addresses::parseList($overrides['cc']) : $message->ccAddresses;
        $bcc = isset($overrides['bcc']) ? Addresses::parseList($overrides['bcc']) : $message->bccAddresses;

        if ($cc !== []) {
            $email->setCc(Addresses::forMailer($cc));
        }

        if ($bcc !== []) {
            $email->setBcc(Addresses::forMailer($bcc));
        }

        if ($message->replyToAddresses !== []) {
            $email->setReplyTo(Addresses::forMailer($message->replyToAddresses));
        }

        if ($message->fromAddress) {
            $email->setFrom($message->fromName ? [$message->fromAddress => $message->fromName] : $message->fromAddress);
        }

        $email->setSubject($overrides['subject'] ?? (string)$message->subject);

        $html = $overrides['htmlBody'] ?? $message->htmlBody;
        $text = $overrides['textBody'] ?? $message->textBody;

        if ($html !== null && $html !== '') {
            $email->setHtmlBody($html);
        }

        if ($text !== null && $text !== '') {
            $email->setTextBody($text);
        }

        if (($html === null || $html === '') && ($text === null || $text === '')) {
            // Storing bodies can be switched off, and a resend of a message whose body was never
            // kept would go out blank. Better to refuse than to send an empty email to a customer.
            return [
                'success' => false,
                'error' => Craft::t('corndog', 'This message has no stored body to resend. Turn on body logging in the settings if you want resends to work.'),
                'messageId' => null,
            ];
        }

        return $this->send($email, $message->id);
    }

    /**
     * @param string[] $to
     * @param array<string, string> $headers
     * @return array{success: bool, error: string|null, messageId: int|null}
     */
    public function sendTest(array $to, ?string $subject = null, ?string $body = null, array $headers = [], string $reason = 'test'): array
    {
        if ($to === []) {
            return ['success' => false, 'error' => Craft::t('corndog', 'Give it an address to send to.'), 'messageId' => null];
        }

        $email = $this->compose(null, $reason);
        $email->setTo($to);
        $email->setSubject($subject ?: Craft::t('corndog', 'Test message from {site}', ['site' => Craft::$app->getSites()->getPrimarySite()->getName()]));

        $body ??= Craft::t('corndog', "This is a test message sent from Corndog.\n\nIf you are reading it, this site can send email through its configured transport.");

        $email->setTextBody($body);
        $email->setHtmlBody(nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')));

        foreach ($headers as $name => $value) {
            if (trim((string)$name) !== '' && trim((string)$value) !== '') {
                $email->setHeader(trim((string)$name), trim((string)$value));
            }
        }

        return $this->send($email, null);
    }

    /**
     * @return array{success: bool, error: string|null, messageId: int|null}
     */
    private function send(CraftMessage $email, ?int $resentFromId): array
    {
        $log = Plugin::getInstance()->getLog();
        $before = $log->getLastCapturedId();
        $error = null;
        $success = false;

        try {
            $success = Craft::$app->getMailer()->send($email);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $id = $log->getLastCapturedId();

        if ($id === $before) {
            // Nothing was captured, so logging is off or the message never reached the mailer.
            $id = null;
        }

        if ($id !== null && $resentFromId !== null) {
            $log->setColumns($id, ['resentFromId' => $resentFromId]);
        }

        if (!$success && $error === null) {
            $logged = $id !== null ? $log->getMessageById($id) : null;

            // Craft swallows transport exceptions and returns false. The reason is on the log row,
            // which is exactly why the row exists.
            $error = $logged?->error ?: Craft::t('corndog', 'The mailer refused the message. Check the Craft logs for the transport error.');
        }

        return ['success' => $success, 'error' => $success ? null : $error, 'messageId' => $id];
    }

    /**
     * Every message Corndog sends itself is stamped, so the log can say so and the failure alert
     * can be sure it is not alerting about itself.
     */
    private function compose(?int $siteId, string $reason): CraftMessage
    {
        $message = new CraftMessage();
        $message->setHeader(Plugin::HEADER, $reason);

        if ($siteId !== null) {
            $message->siteId = $siteId;
        }

        $settings = App::mailSettings();
        $from = App::parseEnv($settings->fromEmail);

        if ($from) {
            $message->setFrom([$from => App::parseEnv($settings->fromName) ?: $from]);
        }

        return $message;
    }
}
