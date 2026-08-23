<?php

namespace justinholtweb\corndog\models;

use craft\base\Model;

/**
 * What asked for this email to be sent.
 *
 * The plugin this one is modelled on charges for this and calls it “triggered data”. It is the
 * single most useful column in an email log: “a customer got two order confirmations” is a
 * mystery until the log says one came from Commerce and the other from a Formie notification.
 */
class Origin extends Model
{
    public const TYPE_SYSTEM = 'system';
    public const TYPE_PLUGIN = 'plugin';
    public const TYPE_TEMPLATE = 'template';
    public const TYPE_CRAFT = 'craft';
    public const TYPE_MODULE = 'module';
    public const TYPE_UNKNOWN = 'unknown';

    public const CONTEXT_WEB = 'web';
    public const CONTEXT_CONSOLE = 'console';
    public const CONTEXT_QUEUE = 'queue';

    public string $type = self::TYPE_UNKNOWN;

    /** Plugin handle, `craft`, or null. */
    public ?string $handle = null;

    /** What the log shows: “Craft Commerce”, “System message: forgot_password”, a template path. */
    public ?string $label = null;

    public ?string $class = null;
    public ?string $method = null;
    public ?string $file = null;
    public ?int $line = null;
    public ?string $template = null;
    public ?string $jobClass = null;
    public string $context = self::CONTEXT_WEB;
}
