<?php

namespace justinholtweb\corndog\twig;

use justinholtweb\corndog\models\LoggedMessage;
use justinholtweb\corndog\Plugin;

/**
 * `craft.corndog` — the log, for anybody who would rather build their own screen.
 */
class CorndogVariable
{
    /**
     * @return LoggedMessage[]
     */
    public function recent(int $limit = 10, array $options = []): array
    {
        return Plugin::getInstance()->getLog()->getMessages($options + ['limit' => $limit]);
    }

    /**
     * @return LoggedMessage[]
     */
    public function messages(array $options = []): array
    {
        return Plugin::getInstance()->getLog()->getMessages($options);
    }

    public function message(int $id): ?LoggedMessage
    {
        return Plugin::getInstance()->getLog()->getMessageById($id);
    }

    public function total(array $options = []): int
    {
        return Plugin::getInstance()->getLog()->getTotal($options);
    }

    public function summary(?int $days = 30): array
    {
        return Plugin::getInstance()->getLog()->getSummary($days);
    }

    public function daily(int $days = 30): array
    {
        return Plugin::getInstance()->getLog()->getDaily($days);
    }

    /** Failures in the last few minutes — the number a status page wants. */
    public function failures(int $minutes = 60): int
    {
        return Plugin::getInstance()->getAlerts()->getRecentFailureCount($minutes);
    }
}
