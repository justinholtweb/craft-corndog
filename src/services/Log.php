<?php

namespace justinholtweb\corndog\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\mail\Message as CraftMessage;
use DateTime;
use DateTimeZone;
use justinholtweb\corndog\db\Table;
use justinholtweb\corndog\helpers\Addresses;
use justinholtweb\corndog\mail\LoggingTransport;
use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\models\Origin;
use justinholtweb\corndog\models\Settings;
use justinholtweb\corndog\Plugin;
use justinholtweb\corndog\records\MessageRecord;
use ReflectionProperty;
use Throwable;
use yii\mail\MailEvent;
use yii\mail\MessageInterface;
use yii\symfonymailer\Mailer as SymfonyMailer;

/**
 * The log itself: capture on the way out, and everything that reads it back.
 *
 * Capture hangs off two events on the mailer rather than off any one sender, which is the whole
 * reason this plugin covers “every email Craft sends” — system messages, Commerce, Formie,
 * Freeform, the contact form, a `craft.app.mailer` call in a template and a plugin nobody has
 * written yet all end up in the same `send()`.
 *
 * Nothing in here is allowed to throw. A logging plugin that can stop a password reset going out
 * is worse than no logging plugin.
 */
class Log extends Component
{
    /** Log row id per in-flight message, keyed by object id — sends can nest. */
    private array $pending = [];

    /** The row the transport is currently working on, for the decorator to report against. */
    private ?int $currentId = null;

    /** Start times, for how long the send took. */
    private array $started = [];

    /** Message ID and transport class the decorator saw, applied when the send finishes. */
    private array $transportMeta = [];

    private bool $sweepRegistered = false;

    /** The last row this service wrote, so a resend can point back at what it was a resend of. */
    private ?int $lastCapturedId = null;

    private ?string $configuredTransport = null;

    // ------------------------------------------------------------------ capture

    public function handleBeforeSend(MailEvent $event): void
    {
        $settings = Plugin::getInstance()->getSettings();

        if (!$settings->enabled) {
            return;
        }

        try {
            $this->capture($event, $settings);
        } catch (Throwable $e) {
            Craft::error('Could not log an outgoing email: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
            Craft::$app->getErrorHandler()->logException($e);
        }
    }

    public function handleAfterSend(MailEvent $event): void
    {
        try {
            $key = spl_object_id($event->message);
            $id = $this->pending[$key] ?? null;

            if ($id === null) {
                return;
            }

            unset($this->pending[$key]);
            $this->currentId = null;

            $values = $this->transportMeta;
            $this->transportMeta = [];

            if (isset($this->started[$key])) {
                $values['duration'] = (int)round((microtime(true) - $this->started[$key]) * 1000);
                unset($this->started[$key]);
            }

            if ($event->isSuccessful) {
                $values['status'] = LoggedMessage::STATUS_SENT;
                $values['dateSent'] = Db::prepareDateForDb(new DateTime());
            } else {
                $values['status'] = LoggedMessage::STATUS_FAILED;
                $values['error'] ??= Craft::t('corndog', 'The mailer reported the send as unsuccessful, without an error.');
            }

            $this->update($id, $values);

            if ($values['status'] === LoggedMessage::STATUS_FAILED) {
                Plugin::getInstance()->getAlerts()->messageFailed($id);
            }
        } catch (Throwable $e) {
            Craft::error('Could not finish logging an outgoing email: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
        }
    }

    /**
     * Called by {@see LoggingTransport} when the transport throws, which is what a real delivery
     * failure looks like. `afterSend` never fires in that case.
     */
    public function noteTransportFailure(Throwable $e, ?string $transport = null): void
    {
        try {
            if ($this->currentId === null) {
                return;
            }

            $id = $this->currentId;

            $this->update($id, [
                'status' => LoggedMessage::STATUS_FAILED,
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'transport' => $transport,
            ]);

            // Forget it, so the shutdown sweep does not overwrite the good error with its own.
            foreach ($this->pending as $key => $pendingId) {
                if ($pendingId === $id) {
                    unset($this->pending[$key], $this->started[$key]);
                }
            }

            $this->currentId = null;
            $this->transportMeta = [];

            Plugin::getInstance()->getAlerts()->messageFailed($id);
        } catch (Throwable $inner) {
            Craft::error('Could not record a transport failure: ' . $inner->getMessage(), Plugin::LOG_CATEGORY);
        }
    }

    public function noteTransportSuccess(?string $messageId, ?string $transport = null): void
    {
        $this->transportMeta = array_filter([
            'messageId' => $messageId !== null ? mb_substr($messageId, 0, 255) : null,
            'transport' => $transport,
        ], static fn($value) => $value !== null);
    }

    private function capture(MailEvent $event, Settings $settings): void
    {
        $message = $event->message;
        $siteId = $this->siteIdFor($message);

        $this->applyOverrides($message, $settings);

        $trackingKey = Plugin::getInstance()->getTracking()->prepare($message, $siteId);
        $origin = Plugin::getInstance()->getOrigins()->detect($message);

        $record = new MessageRecord();
        $record->setAttributes($this->snapshot($message, $settings, $origin, $siteId, $trackingKey), false);
        $record->save(false);

        $key = spl_object_id($message);
        $this->pending[$key] = $record->id;
        $this->started[$key] = microtime(true);
        $this->currentId = $record->id;
        $this->lastCapturedId = $record->id;
        $this->transportMeta = [];

        $this->registerSweep();
        $this->wrapTransport($event->sender);

        if ($settings->stopSending) {
            unset($this->pending[$key], $this->started[$key]);
            $this->currentId = null;

            $this->update($record->id, [
                'status' => LoggedMessage::STATUS_BLOCKED,
                'error' => Craft::t('corndog', 'Held by Corndog — “stop sending” is switched on.'),
            ]);

            // Yii checks this after the event and returns false without touching the transport.
            $event->isValid = false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(MessageInterface $message, Settings $settings, Origin $origin, ?int $siteId, ?string $trackingKey): array
    {
        $from = Addresses::normalise($message->getFrom());
        $to = Addresses::normalise($message->getTo());
        $cc = Addresses::normalise($message->getCc());
        $bcc = Addresses::normalise($message->getBcc());
        $replyTo = Addresses::normalise($message->getReplyTo());

        $html = $settings->storeHtmlBody ? $this->body($message, 'html') : null;
        $text = $settings->storeTextBody ? $this->body($message, 'text') : null;
        $attachments = $settings->storeAttachmentDetails ? $this->attachments($message) : [];

        $size = strlen((string)$this->body($message, 'html')) + strlen((string)$this->body($message, 'text'));

        foreach ($attachments as $attachment) {
            $size += $attachment['size'];
        }

        $request = Craft::$app->getRequest();
        $isWeb = !$request->getIsConsoleRequest();

        return [
            'siteId' => $siteId,
            'status' => LoggedMessage::STATUS_PENDING,
            'transport' => $this->configuredTransport(),
            'messageKey' => $message instanceof CraftMessage ? $message->key : null,
            'subject' => mb_substr((string)$message->getSubject(), 0, 500),
            'fromAddress' => $from[0]['email'] ?? null,
            'fromName' => $from[0]['name'] ?? null,
            'toAddresses' => Json::encode($to),
            'ccAddresses' => Json::encode($cc),
            'bccAddresses' => Json::encode($bcc),
            'replyToAddresses' => Json::encode($replyTo),
            'recipients' => mb_substr(implode(', ', array_merge(
                Addresses::emails($to),
                Addresses::emails($cc),
                Addresses::emails($bcc)
            )), 0, 2000),
            'headers' => $settings->storeHeaders ? Json::encode($this->headers($message)) : null,
            'htmlBody' => $this->truncate($html, $settings->getMaxBodyBytes()),
            'textBody' => $this->truncate($text, $settings->getMaxBodyBytes()),
            'attachments' => Json::encode($attachments),
            'attachmentCount' => count($attachments),
            'size' => $size,
            'sourceType' => $origin->type,
            'sourceHandle' => $origin->handle,
            'sourceLabel' => $origin->label !== null ? mb_substr($origin->label, 0, 255) : null,
            'originClass' => $origin->class,
            'originMethod' => $origin->method,
            'originFile' => $origin->file !== null ? mb_substr($origin->file, 0, 500) : null,
            'originLine' => $origin->line,
            'originTemplate' => $origin->template !== null ? mb_substr($origin->template, 0, 255) : null,
            'jobClass' => $origin->jobClass,
            'context' => $origin->context,
            'userId' => $isWeb ? Craft::$app->getUser()->getIdentity()?->id : null,
            'ipAddress' => $isWeb ? $this->prepareIp($request->getUserIP()) : null,
            'requestUrl' => $isWeb
                ? mb_substr($request->getAbsoluteUrl(), 0, 500)
                : mb_substr('console: ' . implode(' ', array_slice($_SERVER['argv'] ?? [], 1)), 0, 500),
            'trackingKey' => $trackingKey,
        ];
    }

    /**
     * The two delivery overrides, applied to the message itself.
     *
     * Both belong here rather than in a transport wrapper: a rewritten recipient has to be what
     * the log records, or the log is lying about where the email went.
     */
    private function applyOverrides(MessageInterface $message, Settings $settings): void
    {
        if ($settings->redirectAllTo !== '') {
            $message->setTo($settings->redirectAllTo);
            $message->setCc([]);
            $message->setBcc([]);
        }

        if ($settings->bccAll !== []) {
            $existing = Addresses::normalise($message->getBcc());
            $extra = [];

            foreach ($settings->bccAll as $address) {
                $extra = array_merge($extra, Addresses::parseList($address));
            }

            $message->setBcc(Addresses::forMailer(array_merge($existing, $extra)));
        }
    }

    /**
     * Put {@see LoggingTransport} between the mailer and its transport, once per mailer.
     *
     * `yii\symfonymailer\Mailer::getTransport()` is private, so the current transport can only be
     * read reflectively. Everything here is guarded: if the property ever moves, the log loses its
     * exact error messages and nothing else changes.
     */
    private function wrapTransport(mixed $mailer): void
    {
        if (!$mailer instanceof SymfonyMailer) {
            return;
        }

        try {
            $property = new ReflectionProperty(SymfonyMailer::class, '_transport');
            $transport = $property->getValue($mailer);

            if ($transport === null || $transport instanceof LoggingTransport) {
                return;
            }

            $mailer->setTransport(new LoggingTransport($transport));
        } catch (Throwable $e) {
            Craft::info('Corndog could not wrap the mail transport: ' . $e->getMessage(), Plugin::LOG_CATEGORY);
        }
    }

    /**
     * A row still marked pending when the process ends is a send that died mid-flight — a fatal
     * error, a timeout, a killed worker. Marked as failed rather than left as a permanent
     * “unfinished”, because that is what it was.
     */
    private function registerSweep(): void
    {
        if ($this->sweepRegistered) {
            return;
        }

        $this->sweepRegistered = true;

        register_shutdown_function(function() {
            foreach ($this->pending as $id) {
                try {
                    $this->update($id, [
                        'status' => LoggedMessage::STATUS_FAILED,
                        'error' => Craft::t('corndog', 'The send never finished — the request ended part way through it.'),
                    ]);
                } catch (Throwable) {
                    // The database may well be gone by now. Nothing useful left to do.
                }
            }

            $this->pending = [];
        });
    }

    public function getLastCapturedId(): ?int
    {
        return $this->lastCapturedId;
    }

    /** Used by resends and by the checks, both of which write a column capture does not set. */
    public function setColumns(int $id, array $values): void
    {
        $this->update($id, $values);
    }

    // ------------------------------------------------------------------ reading

    /**
     * @return LoggedMessage[]
     */
    public function getMessages(array $options = []): array
    {
        $query = $this->query($options['withBodies'] ?? false);
        $this->applyFilters($query, $options);

        $sort = $options['sort'] ?? 'dateCreated';
        $direction = ($options['direction'] ?? 'desc') === 'asc' ? SORT_ASC : SORT_DESC;

        $query->orderBy([
            in_array($sort, ['dateCreated', 'subject', 'status', 'opens', 'clicks', 'size'], true) ? $sort : 'dateCreated' => $direction,
            'id' => SORT_DESC,
        ]);

        $query->limit($options['limit'] ?? 50);
        $query->offset($options['offset'] ?? 0);

        return array_map(static fn(array $row) => new LoggedMessage($row), $query->all());
    }

    public function getTotal(array $options = []): int
    {
        $query = (new Query())->from(Table::MESSAGES);
        $this->applyFilters($query, $options);

        return (int)$query->count();
    }

    public function getMessageById(int $id): ?LoggedMessage
    {
        $row = $this->query(true)->andWhere(['id' => $id])->one();

        return $row ? new LoggedMessage($row) : null;
    }

    /**
     * Everything the dashboard strip shows.
     *
     * @return array{total: int, sent: int, failed: int, blocked: int, pending: int, opens: int, clicks: int, opened: int, clicked: int}
     */
    public function getSummary(?int $days = null): array
    {
        $summary = ['total' => 0, 'sent' => 0, 'failed' => 0, 'blocked' => 0, 'pending' => 0, 'opens' => 0, 'clicks' => 0, 'opened' => 0, 'clicked' => 0];

        $query = (new Query())
            ->select(['status', 'COUNT(*) as total', 'SUM([[opens]]) as opens', 'SUM([[clicks]]) as clicks'])
            ->from(Table::MESSAGES)
            ->groupBy(['status']);

        if ($days !== null) {
            $query->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($this->since($days))]);
        }

        foreach ($query->all() as $row) {
            // COUNT() and SUM() come back as strings from PDO, and a string reaching an int
            // property is a TypeError rather than a cast.
            $count = (int)$row['total'];
            $summary['total'] += $count;
            $summary['opens'] += (int)$row['opens'];
            $summary['clicks'] += (int)$row['clicks'];

            if (isset($summary[$row['status']])) {
                $summary[$row['status']] += $count;
            }
        }

        $opened = (new Query())->from(Table::MESSAGES)->where(['>', 'opens', 0]);
        $clicked = (new Query())->from(Table::MESSAGES)->where(['>', 'clicks', 0]);

        if ($days !== null) {
            $since = Db::prepareDateForDb($this->since($days));
            $opened->andWhere(['>=', 'dateCreated', $since]);
            $clicked->andWhere(['>=', 'dateCreated', $since]);
        }

        $summary['opened'] = (int)$opened->count();
        $summary['clicked'] = (int)$clicked->count();

        return $summary;
    }

    /**
     * Counts per day for the chart.
     *
     * One query per day rather than a `GROUP BY DATE(dateCreated)`: dates are stored in UTC and
     * read by people who live somewhere, so the day boundaries have to be the site’s, and pushing
     * a time zone into a date function is where the two databases stop agreeing with each other.
     *
     * @return array<int, array{date: string, label: string, sent: int, failed: int, blocked: int, total: int}>
     */
    public function getDaily(int $days = 30): array
    {
        $days = max(1, min($days, 90));
        $timezone = new DateTimeZone(Craft::$app->getTimeZone());
        $today = new DateTime('today', $timezone);
        $out = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $start = (clone $today)->modify("-$i days");
            $end = (clone $start)->modify('+1 day');

            $rows = (new Query())
                ->select(['status', 'COUNT(*) as total'])
                ->from(Table::MESSAGES)
                ->where(['>=', 'dateCreated', Db::prepareDateForDb($start)])
                ->andWhere(['<', 'dateCreated', Db::prepareDateForDb($end)])
                ->groupBy(['status'])
                ->all();

            $day = [
                'date' => $start->format('Y-m-d'),
                'label' => $start->format('j M'),
                'sent' => 0,
                'failed' => 0,
                'blocked' => 0,
                'total' => 0,
            ];

            foreach ($rows as $row) {
                $count = (int)$row['total'];
                $day['total'] += $count;

                if (isset($day[$row['status']])) {
                    $day[$row['status']] += $count;
                }
            }

            $out[] = $day;
        }

        return $out;
    }

    /**
     * The distinct senders in the log, for the filter menu.
     *
     * @return array<int, array{handle: string, label: string, total: int}>
     */
    public function getSources(): array
    {
        $rows = (new Query())
            ->select(['sourceHandle', 'sourceLabel', 'COUNT(*) as total'])
            ->from(Table::MESSAGES)
            ->groupBy(['sourceHandle', 'sourceLabel'])
            ->orderBy(['total' => SORT_DESC])
            ->limit(50)
            ->all();

        $sources = [];

        foreach ($rows as $row) {
            $handle = $row['sourceHandle'] ?? '';

            if (isset($sources[$handle])) {
                $sources[$handle]['total'] += (int)$row['total'];
                continue;
            }

            $sources[$handle] = [
                'handle' => $handle,
                'label' => $row['sourceLabel'] ?: Craft::t('corndog', 'Unknown'),
                'total' => (int)$row['total'],
            ];
        }

        return array_values($sources);
    }

    // ------------------------------------------------------------------ writing

    public function deleteById(int|array $id): int
    {
        return Craft::$app->getDb()->createCommand()->delete(Table::MESSAGES, ['id' => $id])->execute();
    }

    public function clear(array $options = []): int
    {
        $query = (new Query())->from(Table::MESSAGES);
        $this->applyFilters($query, $options);

        // Delete by id rather than by the filter itself: the same conditions have to mean the same
        // rows here as they did on the screen that listed them, LIKE escaping and all.
        $ids = $query->select(['id'])->column();

        return $ids ? $this->deleteById(array_map('intval', $ids)) : 0;
    }

    /**
     * Trim by age, then by row count.
     *
     * Both, in that order: retention says how long an email stays interesting, the cap says how
     * much of the database this plugin is allowed to be. A site that sends in bursts hits the cap
     * long before anything ages out.
     */
    public function prune(): int
    {
        $settings = Plugin::getInstance()->getSettings();
        $db = Craft::$app->getDb();
        $deleted = 0;

        if ($settings->retentionDays > 0) {
            $deleted += $db->createCommand()
                ->delete(Table::MESSAGES, ['<', 'dateCreated', Db::prepareDateForDb($this->since($settings->retentionDays))])
                ->execute();
        }

        if ($settings->maxRows > 0) {
            $total = (int)(new Query())->from(Table::MESSAGES)->count();
            $excess = $total - $settings->maxRows;

            if ($excess > 0) {
                $ids = (new Query())
                    ->select(['id'])
                    ->from(Table::MESSAGES)
                    ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
                    ->limit($excess)
                    ->column();

                if ($ids) {
                    $deleted += $this->deleteById(array_map('intval', $ids));
                }
            }
        }

        return $deleted;
    }

    /**
     * IP addresses, stored the way the settings say to store them.
     *
     * Public because tracking events need exactly the same treatment as sends.
     */
    public function prepareIp(?string $ip): ?string
    {
        $settings = Plugin::getInstance()->getSettings();

        if (!$settings->storeIpAddresses || $ip === null || $ip === '') {
            return null;
        }

        if (!$settings->anonymiseIpAddresses) {
            return mb_substr($ip, 0, 45);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return preg_replace('/\.\d+$/', '.0', $ip);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $groups = explode(':', $ip);

            return implode(':', array_slice($groups, 0, 3)) . '::';
        }

        return null;
    }

    // ------------------------------------------------------------------ internals

    private function update(int $id, array $values): void
    {
        $values['dateUpdated'] = Db::prepareDateForDb(new DateTime());

        Craft::$app->getDb()->createCommand()->update(Table::MESSAGES, $values, ['id' => $id])->execute();
    }

    private function query(bool $withBodies): Query
    {
        $columns = [
            'id', 'siteId', 'status', 'error', 'transport', 'messageId', 'messageKey', 'subject',
            'fromAddress', 'fromName', 'toAddresses', 'ccAddresses', 'bccAddresses',
            'replyToAddresses', 'recipients', 'attachments', 'attachmentCount', 'size',
            'sourceType', 'sourceHandle', 'sourceLabel', 'originClass', 'originMethod',
            'originFile', 'originLine', 'originTemplate', 'jobClass', 'context', 'userId',
            'ipAddress', 'requestUrl', 'trackingKey', 'opens', 'dateFirstOpened', 'dateLastOpened',
            'clicks', 'dateFirstClicked', 'dateLastClicked', 'duration', 'dateSent',
            'resentFromId', 'dateCreated', 'uid',
        ];

        // Bodies are the biggest thing in the table by an order of magnitude, and the list screen
        // never shows one. Selecting them for fifty rows to render fifty subjects is the
        // difference between a fast screen and a slow one.
        if ($withBodies) {
            $columns[] = 'htmlBody';
            $columns[] = 'textBody';
            $columns[] = 'headers';
        }

        return (new Query())->select($columns)->from(Table::MESSAGES);
    }

    private function applyFilters(Query $query, array $options): void
    {
        if (!empty($options['status'])) {
            $query->andWhere(['status' => $options['status']]);
        }

        if (!empty($options['siteId'])) {
            $query->andWhere(['siteId' => (int)$options['siteId']]);
        }

        if (isset($options['source']) && $options['source'] !== '' && $options['source'] !== null) {
            $query->andWhere(['sourceHandle' => $options['source']]);
        }

        if (!empty($options['search'])) {
            $search = str_replace(['%', '_'], ['\%', '\_'], (string)$options['search']);
            $query->andWhere(['or',
                ['like', 'subject', $search],
                ['like', 'recipients', $search],
                ['like', 'fromAddress', $search],
                ['like', 'error', $search],
            ]);
        }

        if (!empty($options['dateFrom'])) {
            $query->andWhere(['>=', 'dateCreated', Db::prepareDateForDb($options['dateFrom'])]);
        }

        if (!empty($options['dateTo'])) {
            $query->andWhere(['<', 'dateCreated', Db::prepareDateForDb($options['dateTo'])]);
        }

        if (!empty($options['tracked'])) {
            $query->andWhere(['not', ['trackingKey' => null]]);
        }

        if (!empty($options['opened'])) {
            $query->andWhere(['>', 'opens', 0]);
        }
    }

    private function since(int $days): DateTime
    {
        return (new DateTime())->modify("-$days days");
    }

    private function siteIdFor(MessageInterface $message): ?int
    {
        if ($message instanceof CraftMessage && $message->siteId !== null) {
            return $message->siteId;
        }

        try {
            return Craft::$app->getSites()->getCurrentSite()->id;
        } catch (Throwable) {
            return null;
        }
    }

    private function body(MessageInterface $message, string $type): ?string
    {
        if (!method_exists($message, 'getSymfonyEmail')) {
            return null;
        }

        try {
            $email = $message->getSymfonyEmail();
            $body = $type === 'html' ? $email->getHtmlBody() : $email->getTextBody();
        } catch (Throwable) {
            return null;
        }

        if (is_resource($body)) {
            $contents = stream_get_contents($body);
            rewind($body);

            return $contents === false ? null : $contents;
        }

        return is_string($body) && $body !== '' ? $body : null;
    }

    /**
     * @return array<int, array{name: string|null, type: string|null, size: int}>
     */
    private function attachments(MessageInterface $message): array
    {
        if (!method_exists($message, 'getSymfonyEmail')) {
            return [];
        }

        $attachments = [];

        try {
            foreach ($message->getSymfonyEmail()->getAttachments() as $part) {
                $name = method_exists($part, 'getFilename') ? $part->getFilename() : null;

                $attachments[] = [
                    'name' => $name ?: ($part->getName() ?? null),
                    'type' => $part->getMediaType() . '/' . $part->getMediaSubtype(),
                    'size' => strlen($part->getBody()),
                ];
            }
        } catch (Throwable) {
            return $attachments;
        }

        return $attachments;
    }

    /**
     * @return array<string, string>
     */
    private function headers(MessageInterface $message): array
    {
        if (!method_exists($message, 'getSymfonyEmail')) {
            return [];
        }

        $headers = [];

        try {
            foreach ($message->getSymfonyEmail()->getHeaders()->all() as $header) {
                $name = $header->getName();
                $value = mb_substr($header->getBodyAsString(), 0, 1000);

                $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
            }
        } catch (Throwable) {
            return $headers;
        }

        return $headers;
    }

    private function truncate(?string $body, int $limit): ?string
    {
        if ($body === null || strlen($body) <= $limit) {
            return $body;
        }

        return mb_strcut($body, 0, $limit) . "\n\n" . Craft::t('corndog', '[Corndog: truncated — the message was longer than the size this log stores.]');
    }

    /**
     * What the site is configured to send with, before the transport itself has said anything.
     *
     * A failed send that never reached a transport still needs to say how it was meant to go out.
     */
    private function configuredTransport(): ?string
    {
        if ($this->configuredTransport !== null) {
            return $this->configuredTransport;
        }

        try {
            $settings = App::mailSettings();
            $this->configuredTransport = $settings->transportType ?: 'unknown';
        } catch (Throwable) {
            $this->configuredTransport = 'unknown';
        }

        return $this->configuredTransport;
    }
}
