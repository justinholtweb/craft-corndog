<?php

namespace justinholtweb\corndog\db;

/**
 * Corndog’s database tables.
 */
abstract class Table
{
    /** One row per send attempt. */
    public const MESSAGES = '{{%corndog_messages}}';

    /** Opens and clicks, one row per event. */
    public const EVENTS = '{{%corndog_events}}';
}
