<?php

declare(strict_types=1);

namespace Tests\Functional;

use Tests\DatabaseTestCase;

/** Mon mot de passe : chaque rôle change le sien, l'actuel est exigé. */
final class PasswordTest extends DatabaseTestCase
{
    public function testUserChangesOwnPassword(): void
    {
        $id = $this->createUser('clerk');
        $session = $this->sessionFor($id);

        self::assertSame(200, $this->http($session, 'GET', '/account/password')->status);

        $cases = [
            ['faux', 'NouveauMdp2026!', 'NouveauMdp2026!', 'password.error_current'],
            [self::PASSWORD, 'court', 'court', 'password.error_length'],
            [self::PASSWORD, 'NouveauMdp2026!', 'Autre2026!!!', 'password.error_confirm'],
            [self::PASSWORD, self::PASSWORD, self::PASSWORD, 'password.error_same'],
        ];
        foreach ($cases as [$current, $new, $confirm, $key]) {
            $res = $this->http($session, 'POST', '/account/password', ['current_password' => $current, 'password' => $new, 'password_confirmation' => $confirm]);
            self::assertSame(422, $res->status, $key);
            self::assertStringContainsString(e(t($key, ['n' => '10'])), $res->body);
        }

        $ok = $this->http($session, 'POST', '/account/password', ['current_password' => self::PASSWORD, 'password' => 'NouveauMdp2026!', 'password_confirmation' => 'NouveauMdp2026!']);
        self::assertSame(302, $ok->status);
        $hash = (string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = :id', ['id' => $id]);
        self::assertTrue(password_verify('NouveauMdp2026!', $hash));
    }

    public function testGuestIsRedirected(): void
    {
        $res = $this->http($this->sessionFor(null), 'GET', '/account/password');
        self::assertSame(302, $res->status);
    }
}
