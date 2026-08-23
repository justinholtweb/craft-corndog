<?php

namespace justinholtweb\corndog\models;

use Craft;
use craft\base\Model;
use craft\elements\User;
use craft\helpers\Json;
use craft\models\Site;
use DateTime;
use justinholtweb\corndog\helpers\Addresses;

/**
 * One send attempt, as it is read back out of the log.
 *
 * Deliberately not an element. An email log row is not content: it is never edited, never
 * searched by the site’s search index, never has a URI, and there can be a hundred thousand of
 * them. Element status, drafts, revisions and field layouts would all be dead weight, and the
 * element index would fight the one thing this screen has to do well — show a body.
 */
class LoggedMessage extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_BLOCKED = 'blocked';

    public ?int $id = null;
    public ?int $siteId = null;
    public string $status = self::STATUS_PENDING;
    public ?string $error = null;
    public ?string $transport = null;
    public ?string $messageId = null;
    public ?string $messageKey = null;
    public ?string $subject = null;
    public ?string $fromAddress = null;
    public ?string $fromName = null;

    /** @var array<int, array{email: string, name: string|null}> */
    public array $toAddresses = [];
    /** @var array<int, array{email: string, name: string|null}> */
    public array $ccAddresses = [];
    /** @var array<int, array{email: string, name: string|null}> */
    public array $bccAddresses = [];
    /** @var array<int, array{email: string, name: string|null}> */
    public array $replyToAddresses = [];

    public ?string $recipients = null;

    /** @var array<string, string> */
    public array $headers = [];

    public ?string $htmlBody = null;
    public ?string $textBody = null;

    /** @var array<int, array{name: string|null, type: string|null, size: int}> */
    public array $attachments = [];

    public int $attachmentCount = 0;
    public int $size = 0;

    public string $sourceType = Origin::TYPE_UNKNOWN;
    public ?string $sourceHandle = null;
    public ?string $sourceLabel = null;
    public ?string $originClass = null;
    public ?string $originMethod = null;
    public ?string $originFile = null;
    public ?int $originLine = null;
    public ?string $originTemplate = null;
    public ?string $jobClass = null;

    public string $context = Origin::CONTEXT_WEB;
    public ?int $userId = null;
    public ?string $ipAddress = null;
    public ?string $requestUrl = null;

    public ?string $trackingKey = null;
    public int $opens = 0;
    public ?DateTime $dateFirstOpened = null;
    public ?DateTime $dateLastOpened = null;
    public int $clicks = 0;
    public ?DateTime $dateFirstClicked = null;
    public ?DateTime $dateLastClicked = null;

    public ?int $duration = null;
    public ?DateTime $dateSent = null;
    public ?int $resentFromId = null;

    public ?DateTime $dateCreated = null;
    public ?string $uid = null;

    /**
     * The JSON columns arrive as strings from the query builder and as arrays from anything that
     * built the model by hand. Decoding here means no reader has to care which.
     */
    public function __construct(array $config = [])
    {
        foreach (['toAddresses', 'ccAddresses', 'bccAddresses', 'replyToAddresses', 'headers', 'attachments'] as $attribute) {
            if (isset($config[$attribute]) && is_string($config[$attribute])) {
                $config[$attribute] = Json::decodeIfJson($config[$attribute]) ?: [];
            }

            if (isset($config[$attribute]) && !is_array($config[$attribute])) {
                $config[$attribute] = [];
            }
        }

        parent::__construct($config);
    }

    public function datetimeAttributes(): array
    {
        return array_merge(parent::datetimeAttributes(), [
            'dateSent', 'dateFirstOpened', 'dateLastOpened', 'dateFirstClicked', 'dateLastClicked',
        ]);
    }

    public function getIsSent(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    public function getIsFailed(): bool
    {
        return $this->status === self::STATUS_FAILED;
    }

    /** Craft’s status pill classes, so the log looks like the rest of the control panel. */
    public function getStatusColour(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => 'green',
            self::STATUS_FAILED => 'red',
            self::STATUS_BLOCKED => 'orange',
            default => 'grey',
        };
    }

    public function getStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => Craft::t('corndog', 'Sent'),
            self::STATUS_FAILED => Craft::t('corndog', 'Failed'),
            self::STATUS_BLOCKED => Craft::t('corndog', 'Not sent'),
            default => Craft::t('corndog', 'Unfinished'),
        };
    }

    public function getToLine(): string
    {
        return Addresses::toString($this->toAddresses);
    }

    public function getFromLine(): string
    {
        if (!$this->fromAddress) {
            return '';
        }

        return $this->fromName ? sprintf('%s <%s>', $this->fromName, $this->fromAddress) : $this->fromAddress;
    }

    public function getSite(): ?Site
    {
        return $this->siteId ? Craft::$app->getSites()->getSiteById($this->siteId) : null;
    }

    public function getUser(): ?User
    {
        return $this->userId ? Craft::$app->getUsers()->getUserById($this->userId) : null;
    }

    /** True when there is a body worth opening the detail screen for. */
    public function getHasBody(): bool
    {
        return ($this->htmlBody !== null && $this->htmlBody !== '')
            || ($this->textBody !== null && $this->textBody !== '');
    }

    /** A couple of lines of the message, for the list. */
    public function getPreview(int $length = 140): string
    {
        $body = $this->textBody ?: strip_tags((string)$this->htmlBody);
        $body = trim(preg_replace('/\s+/u', ' ', $body) ?? '');

        return mb_strlen($body) > $length ? mb_substr($body, 0, $length) . '…' : $body;
    }

    public function getSizeLabel(): string
    {
        if ($this->size <= 0) {
            return '—';
        }

        if ($this->size < 1024) {
            return $this->size . ' B';
        }

        if ($this->size < 1024 * 1024) {
            return round($this->size / 1024, 1) . ' KB';
        }

        return round($this->size / (1024 * 1024), 1) . ' MB';
    }

    /** Where the tracking pixel would be, if this message carries one. */
    public function getIsTracked(): bool
    {
        return $this->trackingKey !== null;
    }
}
