<?php

declare(strict_types=1);

namespace Platform\Core\Tests;

use Platform\Core\Auth\Auth;

final class AuthTest extends TestCase
{
    private Auth $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = $this->app->auth();
    }

    public function testRegisterAndSignIn(): void
    {
        $id = $this->auth->register('Person@Example.com ', 'correct horse battery', 'A Person');
        self::assertNotNull($id);

        // The address is normalised on the way in, so sign-in is not case-sensitive.
        $user = $this->auth->attempt('person@example.com', 'correct horse battery');
        self::assertNotNull($user);
        self::assertSame('person@example.com', $user['email']);
    }

    public function testPasswordIsNeverStoredInPlainTextAndNeverReturned(): void
    {
        $this->auth->register('hash@example.com', 'correct horse battery');
        $stored = (string)$this->db->value('SELECT password FROM users WHERE email = ?', ['hash@example.com']);
        self::assertNotSame('correct horse battery', $stored);
        self::assertTrue(password_verify('correct horse battery', $stored));

        // The hash must not travel back with the user row either.
        $user = $this->auth->attempt('hash@example.com', 'correct horse battery');
        self::assertArrayNotHasKey('password', (array)$user);
        self::assertArrayNotHasKey('password', (array)$this->auth->find((int)$user['id']));
    }

    public function testWrongPasswordAndUnknownAddressAreIndistinguishableToTheCaller(): void
    {
        $this->auth->register('known@example.com', 'correct horse battery');

        // Both return null; only the out-parameter, which never reaches the browser,
        // distinguishes them. Otherwise the form enumerates registered addresses.
        self::assertNull($this->auth->attempt('known@example.com', 'wrong', null, $r1));
        self::assertNull($this->auth->attempt('nobody@example.com', 'wrong', null, $r2));
        self::assertSame('password', $r1);
        self::assertSame('unknown', $r2);
    }

    public function testDuplicateRegistrationReturnsNullRatherThanThrowing(): void
    {
        self::assertNotNull($this->auth->register('dup@example.com', 'correct horse battery'));
        self::assertNull($this->auth->register('dup@example.com', 'another good password'));
        self::assertSame(1, (int)$this->db->value('SELECT COUNT(*) FROM users'));
    }

    public function testThrottleHoldsOffAfterRepeatedFailures(): void
    {
        $this->auth->register('throttle@example.com', 'correct horse battery');
        for ($i = 0; $i < 8; $i++) {
            $this->auth->attempt('throttle@example.com', 'wrong', '203.0.113.9');
        }
        self::assertTrue($this->auth->isThrottled('throttle@example.com', '203.0.113.9'));

        // Held off even with the right password — otherwise the throttle is no protection.
        self::assertNull($this->auth->attempt('throttle@example.com', 'correct horse battery', '203.0.113.9', $reason));
        self::assertSame('throttled', $reason);
    }

    public function testASuccessfulSignInClearsTheFailureCount(): void
    {
        $this->auth->register('fumble@example.com', 'correct horse battery');
        for ($i = 0; $i < 3; $i++) {
            $this->auth->attempt('fumble@example.com', 'wrong', '203.0.113.9');
        }
        self::assertNotNull($this->auth->attempt('fumble@example.com', 'correct horse battery', '203.0.113.9'));
        // Someone mistyping their own password three times is not an attacker.
        self::assertSame(0, (int)$this->db->value(
            'SELECT COUNT(*) FROM auth_attempts WHERE email = ? AND succeeded = 0',
            ['fumble@example.com']
        ));
    }

    public function testTheIpThrottleIsLooserThanThePerAddressOne(): void
    {
        // A shared office network is one address to us; locking it out punishes everyone
        // behind it. 8 failures across different accounts must not block the whole office.
        for ($i = 0; $i < 8; $i++) {
            $this->auth->attempt("user{$i}@example.com", 'wrong', '203.0.113.50');
        }
        self::assertFalse($this->auth->isThrottled('someone-else@example.com', '203.0.113.50'));
    }

    public function testTokenIsStoredHashedAndWorksOnlyOnce(): void
    {
        $id = (int)$this->auth->register('token@example.com', 'correct horse battery');
        $plain = $this->auth->issueToken($id, Auth::TOKEN_RESET);

        // A leaked database must not hand over working reset links.
        self::assertNull($this->db->first('SELECT * FROM auth_tokens WHERE token_hash = ?', [$plain]));
        self::assertNotNull($this->db->first('SELECT * FROM auth_tokens WHERE token_hash = ?', [hash('sha256', $plain)]));

        self::assertSame($id, $this->auth->consumeToken($plain, Auth::TOKEN_RESET));
        // Spent: a reset link in a forwarded e-mail cannot be reused.
        self::assertNull($this->auth->consumeToken($plain, Auth::TOKEN_RESET));
    }

    public function testTokenOfTheWrongKindIsRefused(): void
    {
        $id = (int)$this->auth->register('kind@example.com', 'correct horse battery');
        $plain = $this->auth->issueToken($id, Auth::TOKEN_CONFIRM);
        // A confirm link must not double as a password reset.
        self::assertNull($this->auth->consumeToken($plain, Auth::TOKEN_RESET));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $id = (int)$this->auth->register('expired@example.com', 'correct horse battery');
        $plain = $this->auth->issueToken($id, Auth::TOKEN_RESET, -60);
        self::assertNull($this->auth->consumeToken($plain, Auth::TOKEN_RESET));
    }

    public function testReissuingATokenInvalidatesTheEarlierLink(): void
    {
        $id = (int)$this->auth->register('resend@example.com', 'correct horse battery');
        $first = $this->auth->issueToken($id, Auth::TOKEN_CONFIRM);
        $second = $this->auth->issueToken($id, Auth::TOKEN_CONFIRM);

        self::assertNull($this->auth->consumeToken($first, Auth::TOKEN_CONFIRM));
        self::assertSame($id, $this->auth->consumeToken($second, Auth::TOKEN_CONFIRM));
    }

    public function testPasswordProblemChecks(): void
    {
        self::assertNotSame('', $this->auth->passwordProblem('short'));
        self::assertNotSame('', $this->auth->passwordProblem('mypassword123'));
        // A password containing the address's local part is guessable from the address.
        self::assertNotSame('', $this->auth->passwordProblem('anita-is-here', 'anita@example.com'));
        self::assertSame('', $this->auth->passwordProblem('correct horse battery', 'anita@example.com'));
    }

    public function testRehashHappensWhenTheStoredHashIsWeakerThanTheCurrentDefault(): void
    {
        $this->auth->register('rehash@example.com', 'correct horse battery');
        // Force a deliberately low cost, as an older install would have.
        $this->db->update('users', [
            'password' => password_hash('correct horse battery', PASSWORD_BCRYPT, ['cost' => 4]),
        ], ['email' => 'rehash@example.com']);

        $this->auth->attempt('rehash@example.com', 'correct horse battery');
        $after = (string)$this->db->value('SELECT password FROM users WHERE email = ?', ['rehash@example.com']);
        self::assertFalse(password_needs_rehash($after, PASSWORD_DEFAULT));
    }

    public function testPruneRemovesExpiredTokensAndOldAttempts(): void
    {
        $id = (int)$this->auth->register('prune@example.com', 'correct horse battery');
        $this->auth->issueToken($id, Auth::TOKEN_RESET, -60);
        $this->db->insert('auth_attempts', [
            'email' => 'old@example.com', 'ip' => '', 'succeeded' => 0,
            'attempted_at' => $this->clock->now(-86400 * 30),
        ]);

        self::assertGreaterThanOrEqual(2, $this->auth->prune());
        self::assertSame(0, (int)$this->db->value('SELECT COUNT(*) FROM auth_tokens'));
    }

    public function testMarkEmailConfirmed(): void
    {
        $id = (int)$this->auth->register('confirm@example.com', 'correct horse battery');
        self::assertNull($this->auth->find($id)['email_confirmed_at']);
        $this->auth->markEmailConfirmed($id);
        self::assertNotNull($this->auth->find($id)['email_confirmed_at']);
    }

    public function testInvalidEmailIsRefusedAtRegistration(): void
    {
        self::assertNull($this->auth->register('not-an-address', 'correct horse battery'));
    }
}
