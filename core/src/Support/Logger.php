<?php

declare(strict_types=1);

namespace Platform\Core\Support;

use Platform\Core\Database\Connection;

/**
 * An activity log: who did what, when.
 *
 * In the database rather than a file, because the question people actually ask is "who
 * changed this record and when", which is a query, not a grep. Errors still go to PHP's own
 * log; this is for business actions.
 *
 * The log is append-only by convention and there is deliberately no update or delete method.
 * A record that can be quietly rewritten answers nothing.
 */
final class Logger
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Record an action.
     *
     * $detail is for what changed, not for the values themselves: a log is read by more
     * people than the record is, so passwords, tokens and personal data do not belong in it.
     */
    public function log(
        string $action,
        string $detail = '',
        ?int $userId = null,
        string $entity = '',
        ?int $entityId = null,
        string $ip = '',
    ): void {
        $this->db->insert('activity_log', [
            'action'     => mb_substr($action, 0, 64),
            'detail'     => mb_substr($detail, 0, 1000),
            'user_id'    => $userId,
            'entity'     => mb_substr($entity, 0, 64),
            'entity_id'  => $entityId,
            'ip'         => mb_substr($ip, 0, 45),
            'created_at' => $this->clock->now(),
        ]);
    }

    /**
     * The most recent entries, newest first, optionally for one entity.
     *
     * @return list<array<string,mixed>>
     */
    public function recent(int $limit = 50, string $entity = '', ?int $entityId = null): array
    {
        $limit = max(1, min(500, $limit));
        if ($entity !== '' && $entityId !== null) {
            return $this->db->all(
                'SELECT * FROM activity_log WHERE entity = ? AND entity_id = ?
                 ORDER BY id DESC LIMIT ' . $limit,
                [$entity, $entityId]
            );
        }

        return $this->db->all('SELECT * FROM activity_log ORDER BY id DESC LIMIT ' . $limit);
    }

    /** Drop entries older than the given age. Call from a scheduled task. */
    public function prune(int $days = 365): int
    {
        return $this->db->run(
            'DELETE FROM activity_log WHERE created_at < ?',
            [$this->clock->now(-$days * 86400)]
        )->rowCount();
    }
}
