<?php

/**
 * - Test tokenu relácie proti CSRF (Security\SessionToken): vznik, overenie, stav a čítanie z požiadavky.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Security;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Security\SessionToken;
use Prenota\Core\Tests\TestKernel;

final class SessionTokenTest extends TestCase
{
    private SessionToken $tokens;

    protected function setUp(): void
    {
        $this->tokens = (new TestKernel())->kernel->get(SessionToken::class);
    }

    public function testCreateIsBoundToSessionAndAccount(): void
    {
        $token = $this->tokens->create('sess1', 'anna');
        self::assertSame(substr(hash_hmac('sha256', 'rzv_rest|sess1|anna', 'test-secret'), 0, 32), $token);
        self::assertSame($token, $this->tokens->create('sess1', 'anna'), 'rovnaká relácia, rovnaký token');
        self::assertNotSame($token, $this->tokens->create('sess2', 'anna'));
        self::assertNotSame($token, $this->tokens->create('sess1', 'boris'));
        self::assertSame('', $this->tokens->create('', 'anna'), 'bez relácie');
        self::assertSame('', $this->tokens->create('sess1', ''), 'bez účtu');
    }

    public function testVerify(): void
    {
        $token = $this->tokens->create('sess1', 'anna');
        self::assertTrue($this->tokens->verify($token, 'sess1', 'anna'));
        self::assertFalse($this->tokens->verify($token, 'sess2', 'anna'));
        self::assertFalse($this->tokens->verify($token, 'sess1', 'boris'));
        self::assertFalse($this->tokens->verify(strtoupper($token), 'sess1', 'anna'));
        self::assertFalse($this->tokens->verify('', 'sess1', 'anna'));
        self::assertFalse($this->tokens->verify('', '', ''), 'prázdny token bez relácie neplatí');
    }

    public function testState(): void
    {
        $token = $this->tokens->create('sess1', 'anna');
        self::assertSame(Dispatcher::TOKEN_VALID, $this->tokens->state($token, 'sess1', 'anna'));
        self::assertSame(Dispatcher::TOKEN_MISSING, $this->tokens->state('', 'sess1', 'anna'));
        self::assertSame(Dispatcher::TOKEN_INVALID, $this->tokens->state('abc', 'sess1', 'anna'));
        self::assertSame(Dispatcher::TOKEN_INVALID, $this->tokens->state($token, '', 'anna'));
    }

    public function testSentFromHeaderOrParam(): void
    {
        self::assertSame('h', SessionToken::sent(['X-WP-Nonce' => 'h'], ['_wpnonce' => 'q'], []));
        self::assertSame('h', SessionToken::sent(['x_wp_nonce' => 'h'], [], []));
        self::assertSame('q', SessionToken::sent(['x-wp-nonce' => ''], ['_wpnonce' => 'q'], ['_wpnonce' => 'p']));
        self::assertSame('p', SessionToken::sent([], [], ['_wpnonce' => 'p']));
        self::assertSame('', SessionToken::sent([], ['_wpnonce' => ['x']], []));
        self::assertSame('', SessionToken::sent(['Content-Type' => 'x'], [], []));
    }
}
