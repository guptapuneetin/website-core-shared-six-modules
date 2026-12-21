<?php

declare(strict_types=1);

namespace Platform\Core\Auth;

use Platform\Core\Database\Connection;
use Platform\Core\Support\Clock;
use SensitiveParameter;

/**
 * Users, passwords and sign-in.
 *
 * Decisions worth stating, because each is the sort of thing that is hard to change later:
 *
 * - Passwords go through password_hash() with the default algorithm, and rehash on sign-in
 *   when PHP's default moves on. Nothing here ever sees or stores a plaintext password
 *   beyond the moment it is verified.
 * - A failed sign-in and an unknown e-mail give the same answer and take roughly the same
 *   time, so the form cannot be used to discover which addresses have accounts.
 * - Sign-in attempts are counted per address and per IP. Both matter: per address alone
 *   lets one attacker spray many accounts; per IP alone lets a shared office network lock
 *   out a colleague.
 * - Tokens (confirm an address, reset a password) are stored hashed. A leaked database
 *   should not hand over working reset links.
 */
final class Auth
{
    public const TOKEN_CONFIRM = 'confirm';
    public const TOKEN_RESET   = 'reset';

    /** Attempts allowed in the window before an address or address-plus-IP is held off. */
    private const MAX_ATTEMPTS = 8;
    private const WINDOW_SECONDS = 900;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock = new Clock(),
    ) {
    }

    /**
     * Create a user. Returns the new id, or null when the address is already registered.
     *
     * Null rather than an exception, because "this address already has an account" is an
     * ordinary outcome of a public sign-up form, not an exceptional one. The caller shows
     * the same confirmation either way, so the form cannot be used to enumerate addresses.
     *
     * @param array<string,mixed> $extra additional columns to set on the row
     */
    public function register(
        string $email,
        #[SensitiveParameter] string $password,
        string $name = '',
        array $extra = [],
    ): ?int {
        $email = self::normaliseEmail($email);
        if (!self::isEmail($email)) {
            return null;
        }
        if ($this->findByEmail($email) !== null) {
            return null;
        }

        return $this->db->insert('users', [
            'email'      => $email,
            'name'       => trim($name),
            'password'   => password_hash($password, PASSWORD_DEFAULT),
            'role'       => 'user',
            'created_at' => $this->clock->now(),
            'updated_at' => $this->clock->now(),
        ] + $extra);
    }

    /**
     * Check an address and password.
     *
     * Returns the user row on success and null on every failure, with the reason reported
     * only through $reason — never to the browser. The caller shows one message for all of
     * them.
     *
     * @param-out string $reason
     * @return array<string,mixed>|null
     */
    public function attempt(
        string $email,
        #[SensitiveParameter] string $password,
        ?string $ip = null,
        ?string &$reason = null,
    ): ?array {
        $email = self::normaliseEmail($email);
        $reason = '';

        if ($this->isThrottled($email, $ip)) {
            $reason = 'throttled';

            return null;
        }

        $user = $this->findByEmail($email);

        if ($user === null) {
            // Hash anyway. Without this the response is measurably faster for an unknown
            // address than for a known one, which is itself an answer.
            password_verify($password, '$2y$12$usesomesillystringfoundaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
            $this->recordAttempt($email, $ip, false);
            $reason = 'unknown';

            return null;
        }

        if (!password_verify($password, (string)$user['password'])) {
            $this->recordAttempt($email, $ip, false);
            $reason = 'password';

            return null;
        }

        if (password_needs_rehash((string)$user['password'], PASSWORD_DEFAULT)) {
            $this->db->update('users', [
                'password'   => password_hash($password, PASSWORD_DEFAULT),
                'updated_at' => $this->clock->now(),
            ], ['id' => (int)$user['id']]);
        }

        $this->recordAttempt($email, $ip, true);
        $this->db->update('users', ['last_login_at' => $this->clock->now()], ['id' => (int)$user['id']]);

        unset($user['password']);

        return $user;
    }

    /** @return array<string,mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return $this->db->first('SELECT * FROM users WHERE email = ?', [self::normaliseEmail($email)]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $user = $this->db->first('SELECT * FROM users WHERE id = ?', [$id]);
        if ($user !== null) {
            unset($user['password']);
        }

        return $user;
    }

    public function setPassword(int $userId, #[SensitiveParameter] string $password): void
    {
        $this->db->update('users', [
            'password'   => password_hash($password, PASSWORD_DEFAULT),
            'updated_at' => $this->clock->now(),
        ], ['id' => $userId]);
    }

    /**
     * Why a password is not acceptable, or '' when it is.
     *
     * Length first, because it does more for strength than any character-class rule. No
     * composition requirements: they push people towards "Password1!" and towards reuse.
     * The address check exists because a password containing the local part of the e-mail
     * is guessable from the address alone.
     */
    public function passwordProblem(#[SensitiveParameter] string $password, string $email = ''): string
    {
        $len = mb_strlen($password);
        if ($len < 10) {
            return 'Use at least 10 characters. A short phrase is easier to remember and harder to guess than a short password.';
        }
        if ($len > 200) {
            return 'That password is longer than 200 characters.';
        }
        if (trim($password) === '') {
            return 'Please enter a password.';
        }
        $local = strtok(self::normaliseEmail($email), '@');
        if (is_string($local) && mb_strlen($local) > 2 && stripos($password, $local) !== false) {
            return 'Please choose a password that does not contain your e-mail address.';
        }
        foreach (['password', '12345678', 'qwerty', 'letmein', 'admin123'] as $common) {
            if (stripos($password, $common) !== false) {
                return 'That password contains a very common word. Please choose something less guessable.';
            }
        }

        return '';
    }

    /**
     * Issue a single-use token and return the plain value to put in a link.
     *
     * Only the hash is stored, so the plain token exists in exactly one place: the message
     * sent to the address being proved. Any previous unused token of the same kind for the
     * same user is dropped, so a resend invalidates the earlier link.
     */
    public function issueToken(int $userId, string $kind, int $ttlSeconds = 86400): string
    {
        $this->db->delete('auth_tokens', ['user_id' => $userId, 'kind' => $kind]);
        $plain = bin2hex(random_bytes(32));
        $this->db->insert('auth_tokens', [
            'user_id'    => $userId,
            'kind'       => $kind,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => $this->clock->now($ttlSeconds),
            'created_at' => $this->clock->now(),
        ]);

        return $plain;
    }

    /**
     * Spend a token: returns the user id, or null when it is unknown, of the wrong kind or
     * expired. A token works once — it is deleted as it is accepted — so a reset link in a
     * forwarded e-mail cannot be used again.
     */
    public function consumeToken(string $plain, string $kind): ?int
    {
        $row = $this->db->first(
            'SELECT * FROM auth_tokens WHERE token_hash = ? AND kind = ?',
            [hash('sha256', $plain), $kind]
        );
        if ($row === null) {
            return null;
        }
        $this->db->delete('auth_tokens', ['id' => (int)$row['id']]);
        if ((string)$row['expires_at'] < $this->clock->now()) {
            return null;
        }

        return (int)$row['user_id'];
    }

    public function markEmailConfirmed(int $userId): void
    {
        $this->db->update('users', [
            'email_confirmed_at' => $this->clock->now(),
            'updated_at'         => $this->clock->now(),
        ], ['id' => $userId]);
    }

    public function isThrottled(string $email, ?string $ip = null): bool
    {
        $since = $this->clock->now(-self::WINDOW_SECONDS);
        $email = self::normaliseEmail($email);

        $byEmail = (int)$this->db->value(
            'SELECT COUNT(*) FROM auth_attempts WHERE email = ? AND succeeded = 0 AND attempted_at > ?',
            [$email, $since]
        );
        if ($byEmail >= self::MAX_ATTEMPTS) {
            return true;
        }

        if ($ip !== null && $ip !== '') {
            $byIp = (int)$this->db->value(
                'SELECT COUNT(*) FROM auth_attempts WHERE ip = ? AND succeeded = 0 AND attempted_at > ?',
                [$ip, $since]
            );
            // Looser per IP than per address: a shared office or college network is one
            // address to us, and locking it out punishes everyone behind it.
            if ($byIp >= self::MAX_ATTEMPTS * 4) {
                return true;
            }
        }

        return false;
    }

    private function recordAttempt(string $email, ?string $ip, bool $succeeded): void
    {
        $this->db->insert('auth_attempts', [
            'email'        => $email,
            'ip'           => (string)($ip ?? ''),
            'succeeded'    => $succeeded ? 1 : 0,
            'attempted_at' => $this->clock->now(),
        ]);
        if ($succeeded) {
            // A correct password clears the count, so one person fumbling their own password
            // a few times is not held off once they get it right.
            $this->db->delete('auth_attempts', ['email' => $email, 'succeeded' => 0]);
        }
    }

    /** Drop attempt rows and expired tokens. Call from a scheduled task. */
    public function prune(): int
    {
        $gone = (int)$this->db->run(
            'DELETE FROM auth_attempts WHERE attempted_at < ?',
            [$this->clock->now(-self::WINDOW_SECONDS * 8)]
        )->rowCount();
        $gone += (int)$this->db->run(
            'DELETE FROM auth_tokens WHERE expires_at < ?',
            [$this->clock->now()]
        )->rowCount();

        return $gone;
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public static function isEmail(string $email): bool
    {
        return (bool)filter_var($email, FILTER_VALIDATE_EMAIL);
    }
}
