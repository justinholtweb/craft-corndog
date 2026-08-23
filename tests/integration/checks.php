<?php
/**
 * Corndog integration checks.
 *
 * Run inside the plugin-testing container, from the site root:
 *
 *     docker exec -w /var/www/html ddev-plugin-testing-web php /var/www/craft-corndog/tests/integration/checks.php
 *
 * Idempotent and self-cleaning: every message it sends is stamped with a subject prefix, and
 * everything carrying that prefix is deleted at the end whether the run passed or not. Plugin
 * settings and the mailer transport are put back the way they were found.
 */

$root = getcwd();
require $root . '/bootstrap.php';

/** @var craft\console\Application $app */
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\helpers\Json;
use craft\mail\Message as CraftMessage;
use justinholtweb\corndog\db\Table;
use justinholtweb\corndog\helpers\Addresses;
use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\models\Origin;
use justinholtweb\corndog\Plugin;
use justinholtweb\corndog\twig\CorndogVariable;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

$passed = 0;
$failed = 0;

/** Every log row this run created, so cleanup can find the ones Craft renamed. */
$created = [];

function remember(?int $id): void
{
    global $created;

    if ($id !== null) {
        $created[] = $id;
    }
}

function check(string $label, callable $test): void
{
    global $passed, $failed;

    try {
        $result = $test();

        if ($result === true) {
            $passed++;
            echo "  ✓ $label\n";
            return;
        }

        $failed++;
        echo "  ✗ $label\n    " . (is_string($result) ? $result : 'returned ' . var_export($result, true)) . "\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  ✗ $label\n    " . get_class($e) . ': ' . $e->getMessage() . "\n      " . $e->getFile() . ':' . $e->getLine() . "\n";
    }
}

function heading(string $text): void
{
    echo "\n$text\n";
}

// ---------------------------------------------------------------------- fixtures

const PREFIX = 'corndog-check-';

$plugin = Plugin::getInstance();

if ($plugin === null) {
    echo "Corndog is not installed in this site.\n";
    exit(1);
}

$settings = $plugin->getSettings();
$originalSettings = $settings->toArray();
$log = $plugin->getLog();
$tracking = $plugin->getTracking();
$db = Craft::$app->getDb();

/** Read the mailer's transport back out, past our own wrapper. */
$currentTransport = static function(): ?TransportInterface {
    $property = new ReflectionProperty(yii\symfonymailer\Mailer::class, '_transport');
    $transport = $property->getValue(Craft::$app->getMailer());

    return $transport instanceof justinholtweb\corndog\mail\LoggingTransport ? $transport->getInner() : $transport;
};

$originalTransport = $currentTransport();

/** Send a message with a stamped subject, and hand back the row it produced. */
$send = static function(string $name, callable $build = null) use ($log): ?LoggedMessage {
    $message = new CraftMessage();
    $message->setTo('nobody@example.com');
    $message->setSubject(PREFIX . $name);
    $message->setTextBody('Body of ' . $name);
    $message->setHtmlBody('<html><body><p>Body of ' . $name . '</p><a href="https://example.com/thing?a=1&amp;b=2">A link</a></body></html>');

    if ($build !== null) {
        $build($message);
    }

    Craft::$app->getMailer()->send($message);

    $id = $log->getLastCapturedId();
    remember($id);

    return $id ? $log->getMessageById($id) : null;
};

$cleanup = static function() use ($db, $settings, $originalSettings, $originalTransport) {
    global $created;

    // Subject prefix *and* remembered ids: Craft renders a system message's own subject over
    // whatever was set, so those rows cannot be found by the prefix they were sent with.
    $ids = (new craft\db\Query())
        ->select(['id'])
        ->from(Table::MESSAGES)
        ->where(['like', 'subject', PREFIX])
        ->orWhere(['id' => $created])
        ->column();

    if ($ids) {
        $db->createCommand()->delete(Table::EVENTS, ['messageId' => $ids])->execute();
        $db->createCommand()->delete(Table::MESSAGES, ['id' => $ids])->execute();
    }

    Craft::configure($settings, $originalSettings);

    if ($originalTransport !== null) {
        Craft::$app->getMailer()->setTransport($originalTransport);
    }

    Craft::$app->getCache()->delete('corndog.lastFailureAlert');
};

register_shutdown_function($cleanup);

echo "Corndog checks\n";

// ---------------------------------------------------------------------- addresses

heading('Addresses');

check('a bare string becomes one address', function() {
    $addresses = Addresses::normalise('a@b.com');

    return $addresses === [['email' => 'a@b.com', 'name' => null]] ?: Json::encode($addresses);
});

check('the email => name map is read as names, not as addresses', function() {
    $addresses = Addresses::normalise(['a@b.com' => 'Someone']);

    return $addresses === [['email' => 'a@b.com', 'name' => 'Someone']] ?: Json::encode($addresses);
});

check('a list of strings stays a list', function() {
    $addresses = Addresses::normalise(['a@b.com', 'c@d.com']);

    return count($addresses) === 2 && $addresses[1]['email'] === 'c@d.com';
});

check('a typed list is split on commas and semicolons', function() {
    $addresses = Addresses::parseList('Someone <a@b.com>, c@d.com; e@f.com');

    return count($addresses) === 3
        && $addresses[0]['name'] === 'Someone'
        && $addresses[0]['email'] === 'a@b.com'
        && $addresses[2]['email'] === 'e@f.com';
});

check('addresses round-trip back into a shape the mailer accepts', function() {
    $mailer = Addresses::forMailer(Addresses::parseList('Someone <a@b.com>, c@d.com'));

    return ($mailer['a@b.com'] ?? null) === 'Someone' && in_array('c@d.com', $mailer, true);
});

// ---------------------------------------------------------------------- settings

heading('Settings');

check('editable-table rows are flattened to plain strings', function() {
    $model = new justinholtweb\corndog\models\Settings();
    $model->ignoredLinkPatterns = [['pattern' => '*unsubscribe*'], ['pattern' => ' *opt-out* ']];
    $model->bccAll = [['address' => 'a@b.com']];
    $model->validate();

    return $model->ignoredLinkPatterns === ['*unsubscribe*', '*opt-out*'] && $model->bccAll === ['a@b.com'];
});

check('nothing in the settings model is required', function() {
    $model = new justinholtweb\corndog\models\Settings();

    foreach ($model->getActiveValidators() as $validator) {
        if ($validator instanceof yii\validators\RequiredValidator) {
            return 'required rule on ' . implode(', ', $validator->attributes);
        }
    }

    return true;
});

check('the body cap is read in kilobytes and applied in bytes', function() {
    $model = new justinholtweb\corndog\models\Settings();
    $model->maxBodySize = 4;

    return $model->getMaxBodyBytes() === 4096;
});

// ---------------------------------------------------------------------- capture

heading('Capture');

Craft::configure($settings, [
    'enabled' => true,
    'storeHtmlBody' => true,
    'storeTextBody' => true,
    'storeHeaders' => true,
    'trackOpens' => false,
    'trackClicks' => false,
    'stopSending' => false,
    'redirectAllTo' => '',
    'bccAll' => [],
    'alertOnFailure' => false,
]);

$basic = $send('basic');

check('a send is logged', fn() => $basic !== null ?: 'nothing was captured');

check('the log records it as sent', fn() => $basic->status === LoggedMessage::STATUS_SENT ?: "status was {$basic->status} ({$basic->error})");

check('subject, sender and recipient are all stored', function() use ($basic) {
    return $basic->subject === PREFIX . 'basic'
        && $basic->fromAddress !== null
        && $basic->toAddresses[0]['email'] === 'nobody@example.com';
});

check('both bodies are stored', fn() => str_contains((string)$basic->htmlBody, 'Body of basic') && str_contains((string)$basic->textBody, 'Body of basic'));

check('the recipient list is searchable as text', fn() => str_contains((string)$basic->recipients, 'nobody@example.com'));

check('the transport that carried it is recorded', fn() => $basic->transport !== null && $basic->transport !== 'unknown' ?: 'transport was ' . var_export($basic->transport, true));

check('the Message-ID the transport reported is kept', fn() => $basic->messageId !== null ?: 'no message id');

check('headers are captured', fn() => isset($basic->headers['Subject']) || isset($basic->headers['To']) ?: Json::encode($basic->headers));

check('how long the send took is recorded', fn() => $basic->duration !== null && $basic->duration >= 0);

check('the console context is recognised', fn() => $basic->context === Origin::CONTEXT_CONSOLE ?: "context was {$basic->context}");

check('nothing is left unfinished', fn() => (int)(new craft\db\Query())->from(Table::MESSAGES)->where(['status' => LoggedMessage::STATUS_PENDING])->andWhere(['like', 'subject', PREFIX])->count() === 0);

// ---------------------------------------------------------------------- origins

heading('Where it came from');

check('a system message is attributed to its key', function() use ($log) {
    // The stock bodies read `user.friendlyName` and `link`, so both have to be real.
    $user = craft\elements\User::find()->admin()->one() ?? craft\elements\User::find()->one();
    $message = Craft::$app->getMailer()->composeFromKey('forgot_password', [
        'user' => $user,
        'link' => 'https://example.com/reset',
    ]);
    $message->setTo('nobody@example.com');
    $message->setSubject(PREFIX . 'system');
    Craft::$app->getMailer()->send($message);

    remember($log->getLastCapturedId());
    $row = $log->getMessageById($log->getLastCapturedId());

    // composeFromKey renders the system message's own subject, so the row is found by key.
    return $row !== null
        && $row->messageKey === 'forgot_password'
        && $row->sourceType === Origin::TYPE_SYSTEM
        ?: 'key ' . var_export($row?->messageKey, true) . ', type ' . var_export($row?->sourceType, true);
});

check('Corndog’s own sends say so', function() use ($log, $plugin) {
    $plugin->getSender()->sendTest(['nobody@example.com'], PREFIX . 'stamped');
    remember($log->getLastCapturedId());
    $row = $log->getMessageById($log->getLastCapturedId());

    return $row?->sourceHandle === 'corndog' ?: 'handle was ' . var_export($row?->sourceHandle, true);
});

check('a send from a template is attributed to the template', function() use ($log) {
    $view = Craft::$app->getView();
    $originalMode = $view->getTemplateMode();
    $view->setTemplateMode(craft\web\View::TEMPLATE_MODE_SITE);

    // A string template stands in for a file here — the frame skipping being checked is the same
    // either way: Twig's own accessor, and Craft's replacement for it, both have to be stepped
    // over before the compiled template's frame is reached.
    $view->renderString('{% do craft.app.mailer.send(craft.app.mailer.compose().setTo("nobody@example.com").setSubject(subject).setTextBody("x")) %}', [
        'subject' => PREFIX . 'template',
    ]);

    remember($log->getLastCapturedId());
    $row = $log->getMessageById($log->getLastCapturedId());
    $view->setTemplateMode($originalMode);

    return $row?->sourceType === Origin::TYPE_TEMPLATE && $row->originTemplate !== null
        ?: 'type ' . var_export($row?->sourceType, true) . ', template ' . var_export($row?->originTemplate, true);
});

check('a template origin does not point at the compiled cache file', function() use ($log) {
    $rows = $log->getMessages(['search' => PREFIX . 'template', 'limit' => 1]);

    return $rows[0]->originFile === null && $rows[0]->originLine === null;
});

check('a plugin’s namespace is matched to the plugin', function() use ($plugin) {
    $origins = $plugin->getOrigins();
    $method = new ReflectionMethod($origins, 'matchPlugin');
    $match = $method->invoke($origins, justinholtweb\corndog\services\Log::class);

    return ($match['handle'] ?? null) === 'corndog' ?: Json::encode($match);
});

check('an unrelated class is not claimed by a plugin', function() use ($plugin) {
    $origins = $plugin->getOrigins();
    $method = new ReflectionMethod($origins, 'matchPlugin');

    return $method->invoke($origins, 'SomeVendor\\SomePackage\\Thing') === null;
});

// ---------------------------------------------------------------------- delivery overrides

heading('Delivery overrides');

check('“send everything to” replaces the recipients, and the log says so', function() use ($settings, $send) {
    $settings->redirectAllTo = 'catcher@example.com';
    $row = $send('redirect');
    $settings->redirectAllTo = '';

    return $row?->toAddresses[0]['email'] === 'catcher@example.com' ?: Json::encode($row?->toAddresses);
});

check('“blind copy everything” adds its addresses', function() use ($settings, $send) {
    $settings->bccAll = ['archive@example.com'];
    $row = $send('bcc');
    $settings->bccAll = [];

    return in_array('archive@example.com', array_column($row?->bccAddresses ?? [], 'email'), true) ?: Json::encode($row?->bccAddresses);
});

check('“stop sending” logs the message and holds it', function() use ($settings, $send) {
    $settings->stopSending = true;
    $row = $send('blocked');
    $settings->stopSending = false;

    return $row?->status === LoggedMessage::STATUS_BLOCKED ?: 'status was ' . var_export($row?->status, true);
});

check('a held message is not handed to the transport', function() use ($settings, $log) {
    $settings->stopSending = true;
    $sent = null;

    $message = new CraftMessage();
    $message->setTo('nobody@example.com');
    $message->setSubject(PREFIX . 'blocked-return');
    $message->setTextBody('x');
    $sent = Craft::$app->getMailer()->send($message);
    remember($log->getLastCapturedId());

    $settings->stopSending = false;

    return $sent === false ?: 'send() returned ' . var_export($sent, true);
});

// ---------------------------------------------------------------------- tracking

heading('Tracking');

check('nothing is rewritten while tracking is off', function() use ($send) {
    $row = $send('untracked');

    return $row?->trackingKey === null && !str_contains((string)$row?->htmlBody, 'corndog/o/');
});

check('open tracking adds a pixel inside the body', function() use ($settings, $send) {
    $settings->trackOpens = true;
    $row = $send('pixel');
    $settings->trackOpens = false;

    return $row?->trackingKey !== null
        && str_contains((string)$row->htmlBody, 'corndog/o/' . $row->trackingKey)
        && str_contains((string)$row->htmlBody, 'corndog/o/') && str_ends_with(trim((string)$row->htmlBody), '</body></html>')
        ?: 'body was ' . mb_substr((string)$row?->htmlBody, 0, 300);
});

check('click tracking rewrites links through the site', function() use ($settings, $send) {
    $settings->trackClicks = true;
    $row = $send('clicks');
    $settings->trackClicks = false;

    return str_contains((string)$row?->htmlBody, 'corndog/c/' . $row->trackingKey) ?: 'body was ' . mb_substr((string)$row?->htmlBody, 0, 300);
});

check('a rewritten link carries a signature, and the signature validates', function() use ($settings, $send, $tracking) {
    $settings->trackClicks = true;
    $row = $send('signature');
    $settings->trackClicks = false;

    preg_match('/corndog\/c\/[A-Za-z0-9]{32}\?u=([^"&]+)/', (string)$row->htmlBody, $matches);
    $signed = urldecode(html_entity_decode($matches[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));

    return $tracking->validateClickTarget($signed) === 'https://example.com/thing?a=1&b=2'
        ?: 'validated to ' . var_export($tracking->validateClickTarget($signed), true);
});

check('a tampered target is refused', function() use ($tracking) {
    $signed = Craft::$app->getSecurity()->hashData('https://example.com/');

    return $tracking->validateClickTarget($signed . 'x') === null;
});

check('an ignored pattern is left alone', function() use ($settings, $send) {
    $settings->trackClicks = true;
    $settings->ignoredLinkPatterns = ['*unsubscribe*'];

    $row = $send('ignored', static function(CraftMessage $message) {
        $message->setHtmlBody('<html><body><a href="https://example.com/unsubscribe?x=1">Stop</a></body></html>');
    });

    $settings->trackClicks = false;
    $settings->ignoredLinkPatterns = [];

    return str_contains((string)$row->htmlBody, 'href="https://example.com/unsubscribe?x=1"') ?: 'body was ' . $row->htmlBody;
});

check('a link marked data-corndog-ignore is left alone', function() use ($settings, $send) {
    $settings->trackClicks = true;

    $row = $send('opt-out', static function(CraftMessage $message) {
        $message->setHtmlBody('<html><body><a data-corndog-ignore href="https://example.com/raw">Raw</a></body></html>');
    });

    $settings->trackClicks = false;

    return str_contains((string)$row->htmlBody, 'href="https://example.com/raw"');
});

check('mailto and anchor links are never rewritten', function() use ($settings, $send) {
    $settings->trackClicks = true;

    $row = $send('schemes', static function(CraftMessage $message) {
        $message->setHtmlBody('<html><body><a href="mailto:a@b.com">Mail</a><a href="#top">Top</a></body></html>');
    });

    $settings->trackClicks = false;

    return str_contains((string)$row->htmlBody, 'href="mailto:a@b.com"') && str_contains((string)$row->htmlBody, 'href="#top"');
});

check('a plain-text message is not given a tracking key', function() use ($settings, $log) {
    $settings->trackOpens = true;

    $message = new CraftMessage();
    $message->setTo('nobody@example.com');
    $message->setSubject(PREFIX . 'text-only');
    $message->setTextBody('No HTML here.');
    Craft::$app->getMailer()->send($message);

    $settings->trackOpens = false;
    remember($log->getLastCapturedId());
    $row = $log->getMessageById($log->getLastCapturedId());

    return $row?->trackingKey === null ?: 'key was ' . $row->trackingKey;
});

check('an open is counted against the message', function() use ($settings, $send, $tracking, $log) {
    $settings->trackOpens = true;
    $row = $send('open-count');
    $settings->trackOpens = false;

    $tracking->recordOpen($row->trackingKey);
    $tracking->recordOpen($row->trackingKey);
    $after = $log->getMessageById($row->id);

    return $after->opens === 2 && $after->dateFirstOpened !== null && $after->dateLastOpened !== null
        ?: 'opens were ' . $after->opens;
});

check('a click is counted, with the URL it went to', function() use ($settings, $send, $tracking, $log) {
    $settings->trackClicks = true;
    $row = $send('click-count');
    $settings->trackClicks = false;

    $tracking->recordClick($row->trackingKey, 'https://example.com/thing');
    $after = $log->getMessageById($row->id);
    $events = $tracking->getEventsForMessage($row->id);

    return $after->clicks === 1 && $events[0]->url === 'https://example.com/thing' ?: 'clicks ' . $after->clicks;
});

check('an unknown tracking key records nothing', fn() => $tracking->recordOpen(str_repeat('z', 32)) === false);

check('deleting a message takes its tracking events with it', function() use ($settings, $send, $tracking, $log, $db) {
    $settings->trackOpens = true;
    $row = $send('cascade');
    $settings->trackOpens = false;

    $tracking->recordOpen($row->trackingKey);
    $log->deleteById($row->id);

    return (int)(new craft\db\Query())->from(Table::EVENTS)->where(['messageId' => $row->id])->count() === 0;
});

// ---------------------------------------------------------------------- failures

heading('Failures');

check('a transport that throws is logged as failed, with the reason', function() use ($log, $currentTransport) {
    $original = $currentTransport();

    Craft::$app->getMailer()->setTransport(new class implements TransportInterface {
        public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
        {
            throw new TransportException('Connection could not be established with host');
        }

        public function __toString(): string
        {
            return 'broken://';
        }
    });

    $message = new CraftMessage();
    $message->setTo('nobody@example.com');
    $message->setSubject(PREFIX . 'failure');
    $message->setTextBody('x');
    $result = Craft::$app->getMailer()->send($message);

    remember($log->getLastCapturedId());
    $row = $log->getMessageById($log->getLastCapturedId());

    Craft::$app->getMailer()->setTransport($original);

    return $result === false
        && $row?->status === LoggedMessage::STATUS_FAILED
        && str_contains((string)$row->error, 'Connection could not be established')
        ?: 'status ' . var_export($row?->status, true) . ', error ' . var_export($row?->error, true);
});

check('recent failures are countable, which is what the alert threshold reads', function() use ($plugin) {
    return $plugin->getAlerts()->getRecentFailureCount(60) >= 1;
});

// ---------------------------------------------------------------------- reading

heading('Reading the log');

check('the list can be filtered by status', function() use ($log) {
    $rows = $log->getMessages(['status' => LoggedMessage::STATUS_FAILED, 'search' => PREFIX, 'limit' => 50]);

    foreach ($rows as $row) {
        if ($row->status !== LoggedMessage::STATUS_FAILED) {
            return 'got a ' . $row->status;
        }
    }

    return count($rows) >= 1;
});

check('search reaches the subject, the recipients and the error', function() use ($log) {
    return $log->getTotal(['search' => 'nobody@example.com']) >= 1
        && $log->getTotal(['search' => PREFIX . 'basic']) === 1;
});

check('the summary adds up', function() use ($log) {
    $summary = $log->getSummary(30);

    return $summary['total'] >= $summary['sent'] + $summary['failed'] && $summary['total'] > 0;
});

check('the daily series has one entry per day, most recent last', function() use ($log) {
    $daily = $log->getDaily(7);

    return count($daily) === 7 && $daily[6]['date'] === (new DateTime('today', new DateTimeZone(Craft::$app->getTimeZone())))->format('Y-m-d');
});

check('senders are listed with their counts', function() use ($log) {
    foreach ($log->getSources() as $source) {
        if ($source['handle'] === 'corndog' && $source['total'] > 0) {
            return true;
        }
    }

    return 'corndog not among the senders';
});

check('the list query does not carry the bodies', function() use ($log) {
    $rows = $log->getMessages(['search' => PREFIX . 'basic', 'limit' => 1]);

    return $rows[0]->htmlBody === null ?: 'the list query selected a body';
});

check('the detail query does', function() use ($log) {
    $rows = $log->getMessages(['search' => PREFIX . 'basic', 'limit' => 1]);

    return $log->getMessageById($rows[0]->id)->htmlBody !== null;
});

check('craft.corndog reads the same log', function() {
    $variable = new CorndogVariable();

    return count($variable->recent(3)) > 0 && $variable->total(['search' => PREFIX]) > 0;
});

// ---------------------------------------------------------------------- privacy

heading('Privacy');

check('an IPv4 address is blurred to its network', function() use ($settings, $log) {
    $settings->storeIpAddresses = true;
    $settings->anonymiseIpAddresses = true;

    return $log->prepareIp('203.0.113.42') === '203.0.113.0';
});

check('an IPv6 address is blurred to its prefix', fn() => $log->prepareIp('2001:0db8:85a3:0000:0000:8a2e:0370:7334') === '2001:0db8:85a3::');

check('turning blurring off stores the address as given', function() use ($settings, $log) {
    $settings->anonymiseIpAddresses = false;
    $result = $log->prepareIp('203.0.113.42');
    $settings->anonymiseIpAddresses = true;

    return $result === '203.0.113.42';
});

check('turning IP storage off stores nothing', function() use ($settings, $log) {
    $settings->storeIpAddresses = false;
    $result = $log->prepareIp('203.0.113.42');
    $settings->storeIpAddresses = true;

    return $result === null;
});

check('bodies are stored only when asked for', function() use ($settings, $send) {
    $settings->storeHtmlBody = false;
    $settings->storeTextBody = false;
    $row = $send('no-bodies');
    $settings->storeHtmlBody = true;
    $settings->storeTextBody = true;

    return $row->htmlBody === null && $row->textBody === null;
});

check('an oversized body is truncated rather than dropped', function() use ($settings, $send) {
    $settings->maxBodySize = 1;

    $row = $send('big', static function(CraftMessage $message) {
        $message->setTextBody(str_repeat('a', 4000));
    });

    $settings->maxBodySize = 512;

    return strlen((string)$row->textBody) < 4000 && str_contains((string)$row->textBody, 'truncated');
});

// ---------------------------------------------------------------------- resending

heading('Resending');

check('a stored message can be sent again', function() use ($log, $plugin) {
    $rows = $log->getMessages(['search' => PREFIX . 'basic', 'limit' => 1]);
    $original = $log->getMessageById($rows[0]->id);

    $result = $plugin->getSender()->resend($original, ['to' => 'someone-else@example.com']);
    remember($result['messageId']);
    $resent = $result['messageId'] ? $log->getMessageById($result['messageId']) : null;

    return $result['success']
        && $resent?->toAddresses[0]['email'] === 'someone-else@example.com'
        && $resent->resentFromId === $original->id
        ?: Json::encode($result);
});

check('a resend of a message with no stored body is refused rather than sent blank', function() use ($log, $plugin) {
    $rows = $log->getMessages(['search' => PREFIX . 'no-bodies', 'limit' => 1]);
    $result = $plugin->getSender()->resend($log->getMessageById($rows[0]->id));

    return $result['success'] === false && str_contains((string)$result['error'], 'no stored body');
});

// ---------------------------------------------------------------------- retention

heading('Retention');

check('pruning by age drops what is older than the window', function() use ($settings, $log, $db) {
    $rows = $log->getMessages(['search' => PREFIX, 'limit' => 1]);
    $id = $rows[0]->id;

    $db->createCommand()->update(Table::MESSAGES, ['dateCreated' => '2000-01-01 00:00:00'], ['id' => $id])->execute();

    // Ten years rather than thirty days: pruning is global, and this runs in a shared harness
    // whose log is nobody's fixture but everybody's.
    $settings->retentionDays = 3650;
    $settings->maxRows = 0;
    $log->prune();

    return $log->getMessageById($id) === null;
});

check('the row cap drops the oldest first', function() use ($settings, $log, $send) {
    $settings->retentionDays = 0;

    $send('cap-a');
    $send('cap-b');

    $before = $log->getTotal();
    $oldest = (new craft\db\Query())
        ->select(['id'])
        ->from(Table::MESSAGES)
        ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
        ->scalar();

    // One under the current total, so exactly one row goes — the alternative is a check that
    // empties a shared log to prove a cap works.
    $settings->maxRows = $before - 1;
    $log->prune();
    $after = $log->getTotal();

    $settings->maxRows = 5000;

    return $after === $before - 1 && $log->getMessageById((int)$oldest) === null
        ?: "went from $before to $after";
});

check('clearing with filters only clears what the filters matched', function() use ($log, $send, $settings) {
    $settings->retentionDays = 0;
    $settings->maxRows = 0;

    $send('keep-me');
    $send('delete-me');

    $deleted = $log->clear(['search' => PREFIX . 'delete-me']);

    return $deleted === 1
        && $log->getTotal(['search' => PREFIX . 'delete-me']) === 0
        && $log->getTotal(['search' => PREFIX . 'keep-me']) === 1;
});

// ---------------------------------------------------------------------- control panel pieces

heading('Control panel pieces');

check('the dashboard widget renders', function() {
    $widget = new justinholtweb\corndog\widgets\EmailWidget();

    return strlen((string)$widget->getBodyHtml()) > 0 && strlen((string)$widget->getSettingsHtml()) > 0;
});

check('the widget icon is a file that exists', function() {
    $icon = justinholtweb\corndog\widgets\EmailWidget::icon();

    return $icon !== null && is_file($icon) ?: 'icon path was ' . var_export($icon, true);
});

check('the tracking pixel really is a 1×1 GIF', function() use ($tracking) {
    $pixel = $tracking->getPixel();
    $info = getimagesizefromstring($pixel);

    return $info !== false && $info[0] === 1 && $info[1] === 1 && $info['mime'] === 'image/gif';
});

// ---------------------------------------------------------------------- summary

echo "\n";
echo "$passed passed, $failed failed\n";

exit($failed === 0 ? 0 : 1);
