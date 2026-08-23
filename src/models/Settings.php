<?php

namespace justinholtweb\corndog\models;

use craft\base\Model;

/**
 * Plugin-wide settings.
 *
 * Nothing here is `required`. A fresh install has to be able to save its settings before it has
 * been configured, and a `required` rule fails `savePluginSettings()` wholesale — taking every
 * unrelated setting with it.
 */
class Settings extends Model
{
    // ------------------------------------------------------------------ logging

    /** Master switch. Off means Corndog watches nothing and stores nothing. */
    public bool $enabled = true;

    /**
     * Store the HTML body.
     *
     * On by default, because “what did that email actually say” is the question the log exists to
     * answer. Off is for sites whose emails carry things that should not sit in a database twice.
     */
    public bool $storeHtmlBody = true;

    /** Store the plain-text body. */
    public bool $storeTextBody = true;

    /** Store the message headers. */
    public bool $storeHeaders = true;

    /** Record attachment names, types and sizes. Never the attachment itself. */
    public bool $storeAttachmentDetails = true;

    /** Longest body Corndog will store, in kilobytes. Anything longer is truncated with a note. */
    public int $maxBodySize = 512;

    /** Record the IP address of whoever triggered the send. */
    public bool $storeIpAddresses = true;

    /**
     * Drop the last octet of a stored IPv4 address (and the last 80 bits of an IPv6 one).
     *
     * On by default. An email log is not an analytics product, and the useful question is “which
     * office was this triggered from”, not “which desk”.
     */
    public bool $anonymiseIpAddresses = true;

    // ------------------------------------------------------------------ retention

    /** Days of log to keep. 0 keeps everything. */
    public int $retentionDays = 60;

    /** Hard cap on log rows; the oldest go first. 0 means no cap. */
    public int $maxRows = 5000;

    // ------------------------------------------------------------------ tracking

    /**
     * Add a tracking pixel to HTML emails.
     *
     * Off by default, deliberately. Open tracking is personal data in most of the world, and a
     * plugin that switches it on for you the moment it is installed is a plugin that made a legal
     * decision on your behalf.
     */
    public bool $trackOpens = false;

    /** Rewrite links in HTML emails so clicks are counted. Same reasoning; same default. */
    public bool $trackClicks = false;

    /**
     * Link patterns that are never rewritten, as globs.
     *
     * Unsubscribe links are the important case: an unsubscribe that goes through a redirect looks
     * like tracking the one click a recipient made specifically to stop being tracked.
     */
    public array $ignoredLinkPatterns = [
        '*unsubscribe*',
        '*/actions/*',
    ];

    // ------------------------------------------------------------------ delivery overrides

    /**
     * Log everything, send nothing.
     *
     * A staging database restored from production with real addresses in it is the classic way to
     * mail a thousand customers by accident. This is the switch that makes that impossible while
     * still letting you read every email the site tried to send.
     */
    public bool $stopSending = false;

    /** Send every message to this address instead of its real recipients. Blank leaves them alone. */
    public string $redirectAllTo = '';

    /** Blind-copy every outgoing message to these addresses. */
    public array $bccAll = [];

    // ------------------------------------------------------------------ failure alerts

    /** Email somebody when sends start failing. */
    public bool $alertOnFailure = false;

    /** Where the alert goes. Blank uses the system email address. */
    public string $alertTo = '';

    /** Failures inside the window that trip an alert. */
    public int $alertThreshold = 3;

    /** How far back the threshold counts, in minutes. */
    public int $alertWindow = 60;

    /** Minimum minutes between two alerts, so a broken transport cannot mail you every send. */
    public int $alertCooldown = 60;

    protected function defineRules(): array
    {
        return [
            [
                [
                    'enabled', 'storeHtmlBody', 'storeTextBody', 'storeHeaders',
                    'storeAttachmentDetails', 'storeIpAddresses', 'anonymiseIpAddresses',
                    'trackOpens', 'trackClicks', 'stopSending', 'alertOnFailure',
                ],
                'boolean',
            ],
            [['retentionDays', 'maxRows'], 'integer', 'min' => 0],
            [['maxBodySize'], 'integer', 'min' => 1, 'max' => 16384],
            [['alertThreshold'], 'integer', 'min' => 1, 'max' => 1000],
            [['alertWindow', 'alertCooldown'], 'integer', 'min' => 1, 'max' => 10080],
            [['redirectAllTo', 'alertTo'], 'email', 'skipOnEmpty' => true],
            [['ignoredLinkPatterns', 'bccAll'], 'safe'],
        ];
    }

    /**
     * Craft’s editable table posts rows (`[['pattern' => '*unsubscribe*'], …]`), not strings, and
     * the settings screen uses one for each of these. Flattening in the validator rather than in a
     * setter keeps the properties plain arrays for every reader.
     */
    public function beforeValidate(): bool
    {
        $this->ignoredLinkPatterns = self::flatten($this->ignoredLinkPatterns, 'pattern');
        $this->bccAll = self::flatten($this->bccAll, 'address');

        return parent::beforeValidate();
    }

    /** Kilobytes on the screen, bytes everywhere else. */
    public function getMaxBodyBytes(): int
    {
        return max(1, $this->maxBodySize) * 1024;
    }

    /**
     * @return string[]
     */
    private static function flatten(mixed $value, string $key): array
    {
        if (!is_array($value)) {
            return [];
        }

        $flattened = [];

        foreach ($value as $row) {
            $item = is_array($row) ? ($row[$key] ?? reset($row)) : $row;

            if (is_string($item) && trim($item) !== '') {
                $flattened[] = trim($item);
            }
        }

        return array_values(array_unique($flattened));
    }
}
