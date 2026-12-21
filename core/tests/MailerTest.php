<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use Platform\Core\Mailer;

final class MailerTest extends TestCase
{
    public function testSuppressedMailerQueuesButNeverSends(): void
    {
        $mailer = $this->app->mailer();
        self::assertTrue($mailer->isSuppressed());

        $id = $mailer->queue('someone@example.com', 'Subject', 'Body');
        $row = $this->db->first('SELECT * FROM mail_queue WHERE id = ?', [$id]);

        // Recorded, so a non-production copy shows what it would have sent, but marked in a
        // state flush() never picks up.
        self::assertSame('suppressed', $row['status']);
        self::assertSame([0, 0], $mailer->flush());
        self::assertSame('suppressed', $this->db->value('SELECT status FROM mail_queue WHERE id = ?', [$id]));
    }

    public function testHeaderInjectionViaSubjectIsStripped(): void
    {
        $mailer = $this->app->mailer();
        $id = $mailer->queue('someone@example.com', "Hello\r\nBcc: attacker@example.com", 'Body');
        $subject = (string)$this->db->value('SELECT subject FROM mail_queue WHERE id = ?', [$id]);

        // A newline in a header value is how an injected Bcc gets added.
        self::assertStringNotContainsString("\n", $subject);
        self::assertStringNotContainsString("\r", $subject);
        self::assertStringContainsString('Bcc: attacker@example.com', $subject, 'folded into the subject text, not a header');
    }

    public function testFromHeaderUsesTheConfiguredMailbox(): void
    {
        self::assertSame('Test <no-reply@test.local>', $this->app->mailer()->from());
    }

    public function testFromHeaderWithoutANameIsJustTheAddress(): void
    {
        $mailer = new Mailer($this->db, 'no-reply@test.local', '', true, $this->clock);
        self::assertSame('no-reply@test.local', $mailer->from());
    }

    public function testPruneRemovesOldSentMailOnly(): void
    {
        $this->db->insert('mail_queue', [
            'to_address' => 'a@example.com', 'subject' => 'old', 'body' => '', 'status' => 'sent',
            'attempts' => 1, 'created_at' => $this->clock->now(-86400 * 90), 'updated_at' => $this->clock->now(),
        ]);
        $this->db->insert('mail_queue', [
            'to_address' => 'b@example.com', 'subject' => 'failed', 'body' => '', 'status' => 'failed',
            'attempts' => 5, 'created_at' => $this->clock->now(-86400 * 90), 'updated_at' => $this->clock->now(),
        ]);

        self::assertSame(1, $this->app->mailer()->prune(60));
        // A failure is the record of a problem; pruning it would hide it.
        self::assertSame('failed', $this->db->value('SELECT status FROM mail_queue'));
    }
}
