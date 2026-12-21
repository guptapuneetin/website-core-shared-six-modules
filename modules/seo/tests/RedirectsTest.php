<?php

declare(strict_types=1);

namespace Platform\Seo\Tests;

final class RedirectsTest extends TestCase
{
    public function testAddAndResolve(): void
    {
        self::assertSame([], $this->redirects->add('/old-product', '/products/antibody'));
        $resolved = $this->redirects->resolve('/old-product');

        self::assertSame('/products/antibody', $resolved['to']);
        self::assertSame(301, $resolved['status']);
    }

    public function testAPathWithNoRedirectResolvesToNull(): void
    {
        self::assertNull($this->redirects->resolve('/products/antibody'));
    }

    public function testAChainIsFollowedToItsEnd(): void
    {
        $this->redirects->add('/a', '/b');
        $this->redirects->add('/b', '/c');

        // Following the chain at request time costs the visitor one round trip instead of two.
        self::assertSame('/c', $this->redirects->resolve('/a')['to']);
    }

    public function testADirectLoopIsRefusedAtCreation(): void
    {
        $this->redirects->add('/a', '/b');
        $errors = $this->redirects->add('/b', '/a');

        // Following A→B→A in a browser is an infinite redirect: the visitor sees an error
        // page and the crawler drops both URLs.
        self::assertArrayHasKey('to_path', $errors);
        self::assertSame('/b', $this->redirects->resolve('/a')['to']);
    }

    public function testALongerLoopIsAlsoRefused(): void
    {
        $this->redirects->add('/a', '/b');
        $this->redirects->add('/b', '/c');
        self::assertArrayHasKey('to_path', $this->redirects->add('/c', '/a'));
    }

    public function testARedirectToItselfIsRefused(): void
    {
        self::assertArrayHasKey('to_path', $this->redirects->add('/a', '/a'));
    }

    public function testALoopCreatedByADirectDatabaseEditDoesNotHangResolution(): void
    {
        // Creation refuses loops, but an import or a hand edit can still produce one, and a
        // page request must not spin.
        foreach ([['/a', '/b'], ['/b', '/a']] as [$fromPath, $toPath]) {
            $this->db->insert('seo_redirects', [
                'from_path' => $fromPath, 'to_path' => $toPath,
                'status' => 301, 'created_at' => $this->clock->now(),
            ]);
        }

        self::assertNull($this->redirects->resolve('/a'));
    }

    public function testAnExternalDestinationIsAllowedAndValidated(): void
    {
        self::assertSame([], $this->redirects->add('/moved', 'https://example.org/new-home'));
        self::assertSame('https://example.org/new-home', $this->redirects->resolve('/moved')['to']);

    }

    public function testADestinationWithAnotherSchemeIsRefusedNotRewritten(): void
    {
        // "javascript:alert(1)" parses as a path and would otherwise be stored as
        // "/alert(1)" — a silent rewrite of what the caller asked for.
        foreach (['javascript:alert(1)', 'data:text/html,x', 'ftp://example.org/x', 'mailto:a@example.com'] as $bad) {
            self::assertArrayHasKey('to_path', $this->redirects->add('/bad', $bad), $bad);
        }
        self::assertNull($this->redirects->resolve('/bad'));
    }

    public function testOnlySensibleStatusCodesAreAccepted(): void
    {
        self::assertArrayHasKey('status', $this->redirects->add('/a', '/b', 418));
        self::assertSame([], $this->redirects->add('/a', '/b', 302));
        self::assertSame(302, $this->redirects->resolve('/a')['status']);
    }

    public function testTheHomePageCannotBeRedirectedFromHere(): void
    {
        // Almost always a mistake, and the one that takes the whole site down.
        self::assertArrayHasKey('from_path', $this->redirects->add('/', '/home'));
    }

    public function testAddingTheSameSourceTwiceUpdatesTheDestination(): void
    {
        $this->redirects->add('/old', '/first');
        $this->redirects->add('/old', '/second');

        self::assertSame('/second', $this->redirects->resolve('/old')['to']);
        self::assertCount(1, $this->redirects->all());
    }

    public function testHitsShowWhichRedirectsAreEarningTheirPlace(): void
    {
        $this->redirects->add('/used', '/products');
        $this->redirects->add('/never-used', '/products');
        $this->redirects->recordHit('/used');
        $this->redirects->recordHit('/used');

        // A redirect table only ever grows; this is how somebody decides what to retire.
        self::assertSame(2, (int)$this->redirects->all()[0]['hits']);
        self::assertSame(['/never-used'], array_column($this->redirects->unused(), 'from_path'));
    }

    public function testPathsAreNormalisedOnBothSides(): void
    {
        $this->redirects->add('old-product/', 'products/antibody/');
        self::assertSame('/products/antibody', $this->redirects->resolve('/old-product')['to']);
    }

    public function testRemove(): void
    {
        $this->redirects->add('/old', '/new');
        self::assertTrue($this->redirects->remove('/old'));
        self::assertNull($this->redirects->resolve('/old'));
        self::assertFalse($this->redirects->remove('/old'));
    }
}
