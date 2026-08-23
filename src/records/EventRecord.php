<?php

namespace justinholtweb\corndog\records;

use craft\db\ActiveRecord;
use justinholtweb\corndog\db\Table;

/**
 * @property int $id
 * @property int $messageId
 * @property string $type
 * @property string|null $url
 */
class EventRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::EVENTS;
    }
}
