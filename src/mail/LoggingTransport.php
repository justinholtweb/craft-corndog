<?php

namespace justinholtweb\corndog\mail;

use justinholtweb\corndog\Plugin;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Wraps whichever transport the site is configured with, so a failed send has a reason attached.
 *
 * This exists because of where Yii and Craft catch things. `BaseMailer::send()` fires its
 * `afterSend` event *after* `sendMessage()` returns — so when the transport throws, which is what
 * a real delivery failure looks like, that event never fires and the log would only ever know the
 * send did not finish. Craft then catches the exception in `craft\mail\Mailer::send()` and returns
 * `false`, and the actual reason (“Connection refused”, “550 relay denied”, an expired API key)
 * goes to the Craft log where nobody reading the email log will find it.
 *
 * Standing between the mailer and the transport is the only place that reason is still in hand.
 */
class LoggingTransport implements TransportInterface
{
    public function __construct(private readonly TransportInterface $inner)
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $log = Plugin::getInstance()?->getLog();

        try {
            $sent = $this->inner->send($message, $envelope);
        } catch (Throwable $e) {
            $log?->noteTransportFailure($e, $this->name());

            throw $e;
        }

        $log?->noteTransportSuccess($sent?->getMessageId(), $this->name());

        return $sent;
    }

    public function __toString(): string
    {
        return (string)$this->inner;
    }

    /** The transport this one wraps, so nothing ever wraps a wrapper. */
    public function getInner(): TransportInterface
    {
        return $this->inner;
    }

    private function name(): string
    {
        return $this->inner::class;
    }
}
