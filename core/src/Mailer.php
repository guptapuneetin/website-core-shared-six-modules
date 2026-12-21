<?php

declare(strict_types=1);

namespace Platform\Core;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;

/**
 * Outgoing mail, queued to the database and sent on a later pass.
 *
 * Queued rather than sent inline for two reasons. A visitor should not wait on an SMTP
 * handshake to see a confirmation page; and a queue is a record, so a message that never
 * arrived can be told apart from one that was never generated.
 *
 * Two safeguards are built in rather than bolted on:
 *
 * - `suppress` stops delivery entirely. Every non-production copy of the platform must set
 *   it. A staging site sharing a copy of the live database will otherwise mail real
 *   customers the moment anything triggers a notification.
 * - The sender address must be a mailbox that actually exists. Mail from an address with
 *   no mailbox has every reply and every bounce rejected, which is worse than not sending:
 *   the sender believes they are contactable and they are not.
 */
final class Mailer
{
    public function __construct(
        private readonly Connection $db,
        private readonly string $fromAddress,
        private readonly string $fromName = '',
        private readonly bool $suppress = false,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /** @param array<string,mixed> $config */
    public static function fromConfig(Connection $db, array $config, ?Clock $clock = null): self
    {
        return new self(
            $db,
            (string)($config['from_address'] ?? ''),
            (string)($config['from_name'] ?? ''),
            (bool)($config['suppress'] ?? false),
            $clock ?? new Clock()
        );
    }

    /**
     * Put a message in the queue. Returns its id.
     *
     * A suppressed message is still recorded, marked 'suppressed', so a non-production
     * install shows what it would have sent without sending it.
     */
    public function queue(string $to, string $subject, string $body, string $replyTo = ''): int
    {
        return $this->db->insert('mail_queue', [
            'to_address'  => trim($to),
            'reply_to'    => trim($replyTo),
            'subject'     => self::singleLine($subject),
            'body'        => $body,
            'status'      => $this->suppress ? 'suppressed' : 'pending',
            'attempts'    => 0,
            'created_at'  => $this->clock->now(),
            'updated_at'  => $this->clock->now(),
        ]);
    }

    /**
     * Send what is waiting. Returns [sent, failed].
     *
     * Only 'pending' rows are picked up, so suppressed messages never go, however often
     * this runs. Call it from a scheduled task, not from a page a visitor is waiting on.
     *
     * @return array{0:int,1:int}
     */
    public function flush(int $limit = 20): array
    {
        $sent = 0;
        $failed = 0;

        foreach ($this->db->all(
            'SELECT * FROM mail_queue WHERE status = ? ORDER BY id LIMIT ' . max(1, min(200, $limit)),
            ['pending']
        ) as $row) {
            $id = (int)$row['id'];
            $ok = $this->deliver(
                (string)$row['to_address'],
                (string)$row['subject'],
                (string)$row['body'],
                (string)$row['reply_to']
            );
            $attempts = (int)$row['attempts'] + 1;
            $this->db->update('mail_queue', [
                // Given up on after five tries: a message that has failed five times is
                // failing for a reason that another attempt will not fix, and a queue that
                // retries forever hides the problem.
                'status'     => $ok ? 'sent' : ($attempts >= 5 ? 'failed' : 'pending'),
                'attempts'   => $attempts,
                'sent_at'    => $ok ? $this->clock->now() : null,
                'updated_at' => $this->clock->now(),
            ], ['id' => $id]);
            $ok ? $sent++ : $failed++;
        }

        return [$sent, $failed];
    }

    private function deliver(string $to, string $subject, string $body, string $replyTo): bool
    {
        if ($this->suppress) {
            return false;
        }
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $headers = ['From' => $this->from(), 'MIME-Version' => '1.0',
                    'Content-Type' => 'text/plain; charset=UTF-8'];
        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers['Reply-To'] = $replyTo;
        }

        $lines = [];
        foreach ($headers as $k => $v) {
            // A newline in a header value lets a caller append headers of their own, which
            // is how an injected Bcc gets added. Stripped rather than escaped.
            $lines[] = $k . ': ' . self::singleLine($v);
        }

        return @mail($to, self::singleLine($subject), self::normaliseBody($body), implode("\r\n", $lines));
    }

    public function from(): string
    {
        $name = self::singleLine($this->fromName);

        return $name !== '' ? sprintf('%s <%s>', $name, $this->fromAddress) : $this->fromAddress;
    }

    public function isSuppressed(): bool
    {
        return $this->suppress;
    }

    /** Remove sent messages older than the given age. Call from a scheduled task. */
    public function prune(int $days = 60): int
    {
        return $this->db->run(
            'DELETE FROM mail_queue WHERE status = ? AND created_at < ?',
            ['sent', $this->clock->now(-$days * 86400)]
        )->rowCount();
    }

    private static function singleLine(string $value): string
    {
        return trim((string)preg_replace('/[\r\n]+/', ' ', $value));
    }

    private static function normaliseBody(string $body): string
    {
        // RFC 5322 wants CRLF, and some MTAs mangle bare newlines.
        return (string)preg_replace('/\r\n|\r|\n/', "\r\n", $body);
    }
}
