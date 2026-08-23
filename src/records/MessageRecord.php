<?php

namespace justinholtweb\corndog\records;

use craft\db\ActiveRecord;
use justinholtweb\corndog\db\Table;

/**
 * @property int $id
 * @property int|null $siteId
 * @property string $status
 * @property string|null $error
 * @property string|null $subject
 * @property string|null $trackingKey
 */
class MessageRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Table::MESSAGES;
    }
}
