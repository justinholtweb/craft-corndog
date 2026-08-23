<?php

namespace justinholtweb\corndog\models;

use craft\base\Model;
use DateTime;

/**
 * One open or one click.
 */
class TrackingEvent extends Model
{
    public const TYPE_OPEN = 'open';
    public const TYPE_CLICK = 'click';

    public ?int $id = null;
    public ?int $messageId = null;
    public string $type = self::TYPE_OPEN;
    public ?string $url = null;
    public ?string $ipAddress = null;
    public ?string $userAgent = null;
    public ?DateTime $dateCreated = null;
}
