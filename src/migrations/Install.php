<?php

namespace justinholtweb\corndog\migrations;

use craft\db\Migration;
use craft\db\Table as CraftTable;
use justinholtweb\corndog\db\Table;

class Install extends Migration
{
    public function safeUp(): bool
    {
        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Table::EVENTS);
        $this->dropTableIfExists(Table::MESSAGES);

        return true;
    }

    private function createTables(): void
    {
        $this->createTable(Table::MESSAGES, [
            'id' => $this->primaryKey(),

            // Null when the site the message belonged to has been deleted, and for messages sent
            // outside any site context (console, queue).
            'siteId' => $this->integer(),

            'status' => $this->string(12)->notNull()->defaultValue('pending'),
            'error' => $this->text(),

            // Symfony’s transport class, so a log row still says how it left after the mail
            // settings have been changed.
            'transport' => $this->string(255),

            // The RFC 5322 Message-ID the transport reported. This is the string to hand a host
            // when asking them what happened to an email.
            'messageId' => $this->string(255),

            // craft\mail\Message::$key — set for every system message.
            'messageKey' => $this->string(255),

            'subject' => $this->string(500),
            'fromAddress' => $this->string(255),
            'fromName' => $this->string(255),

            // Full address lists as JSON, plus a flattened copy of everyone who was written to,
            // because “find the email we sent to this customer” is the first thing anybody asks.
            'toAddresses' => $this->text(),
            'ccAddresses' => $this->text(),
            'bccAddresses' => $this->text(),
            'replyToAddresses' => $this->text(),
            'recipients' => $this->text(),

            'headers' => $this->text(),
            'htmlBody' => $this->mediumText(),
            'textBody' => $this->mediumText(),
            'attachments' => $this->text(),
            'attachmentCount' => $this->integer()->notNull()->defaultValue(0),
            'size' => $this->integer()->notNull()->defaultValue(0),

            // Where the send came from — the paid feature in the plugin this one answers.
            'sourceType' => $this->string(32)->notNull()->defaultValue('unknown'),
            'sourceHandle' => $this->string(255),
            'sourceLabel' => $this->string(255),
            'originClass' => $this->string(255),
            'originMethod' => $this->string(255),
            'originFile' => $this->string(500),
            'originLine' => $this->integer(),
            'originTemplate' => $this->string(255),
            'jobClass' => $this->string(255),

            'context' => $this->string(16)->notNull()->defaultValue('web'),
            'userId' => $this->integer(),
            'ipAddress' => $this->string(45),
            'requestUrl' => $this->string(500),

            'trackingKey' => $this->char(32),
            'opens' => $this->integer()->notNull()->defaultValue(0),
            'dateFirstOpened' => $this->dateTime(),
            'dateLastOpened' => $this->dateTime(),
            'clicks' => $this->integer()->notNull()->defaultValue(0),
            'dateFirstClicked' => $this->dateTime(),
            'dateLastClicked' => $this->dateTime(),

            'duration' => $this->integer(),
            'dateSent' => $this->dateTime(),
            'resentFromId' => $this->integer(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createTable(Table::EVENTS, [
            'id' => $this->primaryKey(),
            'messageId' => $this->integer()->notNull(),
            'type' => $this->string(12)->notNull(),
            'url' => $this->string(1000),
            'ipAddress' => $this->string(45),
            'userAgent' => $this->string(500),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    private function createIndexes(): void
    {
        $this->createIndex(null, Table::MESSAGES, ['dateCreated']);
        $this->createIndex(null, Table::MESSAGES, ['status', 'dateCreated']);
        $this->createIndex(null, Table::MESSAGES, ['siteId']);
        $this->createIndex(null, Table::MESSAGES, ['sourceHandle']);
        $this->createIndex(null, Table::MESSAGES, ['messageKey']);
        $this->createIndex(null, Table::MESSAGES, ['trackingKey'], true);

        $this->createIndex(null, Table::EVENTS, ['messageId', 'type']);
        $this->createIndex(null, Table::EVENTS, ['dateCreated']);
    }

    private function addForeignKeys(): void
    {
        // SET NULL, not CASCADE: deleting a site should not silently take its mail log with it.
        $this->addForeignKey(null, Table::MESSAGES, ['siteId'], CraftTable::SITES, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::MESSAGES, ['userId'], CraftTable::USERS, ['id'], 'SET NULL', null);
        $this->addForeignKey(null, Table::MESSAGES, ['resentFromId'], Table::MESSAGES, ['id'], 'SET NULL', null);

        $this->addForeignKey(null, Table::EVENTS, ['messageId'], Table::MESSAGES, ['id'], 'CASCADE', null);
    }
}
