<?php

namespace justinholtweb\corndog\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\corndog\db\Table;
use justinholtweb\corndog\models\TrackingEvent;
use justinholtweb\corndog\Plugin;
use Throwable;
use yii\mail\MessageInterface;

/**
 * Open and click tracking.
 *
 * Both are off until somebody switches them on. Tracking whether a named person opened an email is
 * personal data in most of the world, and a plugin that starts doing it the moment it is installed
 * has made a legal decision on the site owner’s behalf.
 *
 * The tracking key is a random 32-character string stored on the log row, not a signed message ID.
 * That way a leaked pixel URL says nothing about the site, and deleting the log row takes the
 * tracking with it.
 */
class Tracking extends Component
{
    /** A transparent 1×1 GIF, which is smaller than the equivalent PNG and older than both of us. */
    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /**
     * Rewrite the HTML body for tracking, and return the key it was rewritten for.
     *
     * Called before the message is captured, so what the log stores is what the recipient got —
     * pixel, rewritten links and all.
     */
    public function prepare(MessageInterface $message, ?int $siteId): ?string
    {
        $settings = Plugin::getInstance()->getSettings();

        if (!$settings->trackOpens && !$settings->trackClicks) {
            return null;
        }

        $html = $this->htmlBody($message);

        if ($html === null || trim($html) === '') {
            // Nothing to hang a pixel on. A plain-text email is untrackable, and pretending
            // otherwise by adding an HTML part would change the email to measure it.
            return null;
        }

        $key = StringHelper::randomString(32);

        if ($settings->trackClicks) {
            $html = $this->rewriteLinks($html, $key, $siteId, $settings->ignoredLinkPatterns);
        }

        if ($settings->trackOpens) {
            $html = $this->addPixel($html, $key, $siteId);
        }

        $message->setHtmlBody($html);

        return $key;
    }

    public function recordOpen(string $key): bool
    {
        return $this->record($key, TrackingEvent::TYPE_OPEN, null);
    }

    public function recordClick(string $key, string $url): bool
    {
        return $this->record($key, TrackingEvent::TYPE_CLICK, $url);
    }

    /**
     * @return TrackingEvent[]
     */
    public function getEventsForMessage(int $messageId, int $limit = 100): array
    {
        $rows = (new Query())
            ->select(['id', 'messageId', 'type', 'url', 'ipAddress', 'userAgent', 'dateCreated'])
            ->from(Table::EVENTS)
            ->where(['messageId' => $messageId])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map(static fn(array $row) => new TrackingEvent($row), $rows);
    }

    public function getPixel(): string
    {
        return base64_decode(self::PIXEL);
    }

    public function pixelUrl(string $key, ?int $siteId = null): string
    {
        return $this->siteUrl("corndog/o/$key", $siteId);
    }

    public function clickUrl(string $key, string $url, ?int $siteId = null): string
    {
        return $this->siteUrl("corndog/c/$key", $siteId, [
            'u' => Craft::$app->getSecurity()->hashData($url),
        ]);
    }

    /**
     * The signature is the whole security model for click tracking.
     *
     * Without it the redirect endpoint forwards anywhere it is told to, which is an open redirect
     * on the site’s own domain — exactly the thing a phishing campaign wants to borrow.
     */
    public function validateClickTarget(string $signed): ?string
    {
        $url = Craft::$app->getSecurity()->validateData($signed);

        return $url === false ? null : $url;
    }

    private function record(string $key, string $type, ?string $url): bool
    {
        $message = (new Query())
            ->select(['id', 'opens', 'clicks', 'dateFirstOpened', 'dateFirstClicked'])
            ->from(Table::MESSAGES)
            ->where(['trackingKey' => $key])
            ->one();

        if (!$message) {
            return false;
        }

        $db = Craft::$app->getDb();
        $now = Db::prepareDateForDb(new DateTime());
        $request = Craft::$app->getRequest();
        $isWeb = !$request->getIsConsoleRequest();

        $db->createCommand()->insert(Table::EVENTS, [
            'messageId' => $message['id'],
            'type' => $type,
            'url' => $url !== null ? mb_substr($url, 0, 1000) : null,
            'ipAddress' => $isWeb ? Plugin::getInstance()->getLog()->prepareIp($request->getUserIP()) : null,
            'userAgent' => $isWeb ? mb_substr((string)$request->getUserAgent(), 0, 500) : null,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ])->execute();

        // Counters are kept on the message row as well as in the events table: the log lists
        // thousands of rows at a time, and a per-row subquery for “has this been opened” is the
        // sort of thing that makes a screen unusable at exactly the size it starts to matter.
        if ($type === TrackingEvent::TYPE_OPEN) {
            $values = [
                'opens' => (int)$message['opens'] + 1,
                'dateLastOpened' => $now,
                'dateUpdated' => $now,
            ];

            if (empty($message['dateFirstOpened'])) {
                $values['dateFirstOpened'] = $now;
            }
        } else {
            $values = [
                'clicks' => (int)$message['clicks'] + 1,
                'dateLastClicked' => $now,
                'dateUpdated' => $now,
            ];

            if (empty($message['dateFirstClicked'])) {
                $values['dateFirstClicked'] = $now;
            }
        }

        $db->createCommand()->update(Table::MESSAGES, $values, ['id' => $message['id']])->execute();

        return true;
    }

    private function addPixel(string $html, string $key, ?int $siteId): string
    {
        $tag = Html::tag('img', '', [
            'src' => $this->pixelUrl($key, $siteId),
            'alt' => '',
            'width' => 1,
            'height' => 1,
            'style' => 'display:none;width:1px;height:1px;border:0',
        ]);

        $position = stripos($html, '</body>');

        if ($position !== false) {
            return substr($html, 0, $position) . $tag . substr($html, $position);
        }

        return $html . $tag;
    }

    /**
     * @param string[] $ignoredPatterns
     */
    private function rewriteLinks(string $html, string $key, ?int $siteId, array $ignoredPatterns): string
    {
        // Match whole anchor tags rather than bare `href=` attributes, so the opt-out attribute is
        // visible while deciding, and so an `href` inside some other element is left alone.
        return preg_replace_callback('/<a\b[^>]*>/i', function(array $matches) use ($key, $siteId, $ignoredPatterns): string {
            $tag = $matches[0];

            if (stripos($tag, 'data-corndog-ignore') !== false) {
                return $tag;
            }

            return preg_replace_callback('/\bhref\s*=\s*(["\'])(.*?)\1/i', function(array $href) use ($key, $siteId, $ignoredPatterns): string {
                $url = html_entity_decode($href[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');

                if (!$this->isTrackable($url, $ignoredPatterns)) {
                    return $href[0];
                }

                try {
                    $tracked = $this->clickUrl($key, $url, $siteId);
                } catch (Throwable) {
                    return $href[0];
                }

                return 'href="' . Html::encode($tracked) . '"';
            }, $tag, 1) ?? $tag;
        }, $html) ?? $html;
    }

    /**
     * @param string[] $ignoredPatterns
     */
    private function isTrackable(string $url, array $ignoredPatterns): bool
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '#')) {
            return false;
        }

        // Only http(s). `mailto:`, `tel:` and friends are not clicks a redirect can carry, and
        // `javascript:` is not something to be handing back out of a signed URL.
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }

        // A Twig placeholder that never got rendered would be signed as literal text and break the
        // link for good. Leave anything unrendered alone.
        if (str_contains($url, '{{') || str_contains($url, '{%')) {
            return false;
        }

        foreach ($ignoredPatterns as $pattern) {
            if ($this->matchesGlob($url, $pattern)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `fnmatch()` is not available on every build of PHP, and the patterns here only ever need
     * `*` and `?`.
     */
    private function matchesGlob(string $subject, string $pattern): bool
    {
        $regex = '#^' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($pattern, '#')) . '$#i';

        return (bool)preg_match($regex, $subject);
    }

    private function siteUrl(string $path, ?int $siteId, array $params = []): string
    {
        try {
            return UrlHelper::siteUrl($path, $params, null, $siteId);
        } catch (Throwable) {
            // A message with a stale site ID still deserves to be sent.
            return UrlHelper::siteUrl($path, $params);
        }
    }

    /**
     * The HTML body, out of whichever shape Symfony is holding it in.
     */
    private function htmlBody(MessageInterface $message): ?string
    {
        if (!method_exists($message, 'getSymfonyEmail')) {
            return null;
        }

        $body = $message->getSymfonyEmail()->getHtmlBody();

        if (is_resource($body)) {
            $contents = stream_get_contents($body);
            rewind($body);

            return $contents === false ? null : $contents;
        }

        return is_string($body) ? $body : null;
    }
}
