<?php

declare(strict_types=1);

namespace HetznerDnsapiProxy\Tests\Unit;

use HetznerDnsapiProxy\RateLimiter;
use PHPUnit\Framework\TestCase;

class RateLimiterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/rate_limit_test_' . uniqid() . '.json';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->path)) {
            unlink($this->path);
        }
    }

    public function testNotBlockedInitially(): void
    {
        $rl = new RateLimiter($this->path);
        $this->assertFalse($rl->isBlocked('1.2.3.4'));
    }

    public function testNotBlockedAfterFewFailures(): void
    {
        $rl = new RateLimiter($this->path);
        for ($i = 0; $i < 9; $i++) {
            $this->assertFalse($rl->recordFailure('1.2.3.4'));
        }
        $this->assertFalse($rl->isBlocked('1.2.3.4'));
    }

    public function testBlockedAfterMaxAttempts(): void
    {
        $rl = new RateLimiter($this->path);
        for ($i = 0; $i < 9; $i++) {
            $this->assertFalse($rl->recordFailure('1.2.3.4'));
        }
        $this->assertTrue($rl->recordFailure('1.2.3.4'));
        $this->assertTrue($rl->isBlocked('1.2.3.4'));
    }

    public function testDifferentIpsAreIndependent(): void
    {
        $rl = new RateLimiter($this->path);
        for ($i = 0; $i < 10; $i++) {
            $rl->recordFailure('1.2.3.4');
        }
        $this->assertTrue($rl->isBlocked('1.2.3.4'));
        $this->assertFalse($rl->isBlocked('5.6.7.8'));
    }

    public function testIpv6AddressesInOneSlash64ShareTheLockout(): void
    {
        $rl = new RateLimiter($this->path);
        for ($i = 0; $i < 10; $i++) {
            $rl->recordFailure('2001:db8:1:2::' . dechex($i + 1));
        }
        $this->assertTrue($rl->isBlocked('2001:db8:1:2:ffff::1'));
        $this->assertFalse($rl->isBlocked('2001:db8:1:3::1'));
    }

    public function testFileTruncatedWhenEmpty(): void
    {
        $rl = new RateLimiter($this->path, windowSeconds: 1);
        $rl->recordFailure('1.2.3.4');
        $this->assertFileExists($this->path);

        // The file is kept and emptied, never unlinked: removing it would let a
        // concurrent process lock a fresh inode at the same path.
        sleep(1);
        $this->assertFalse($rl->isBlocked('1.2.3.4'), 'drops the stale entry');
        $this->assertFileExists($this->path);
        $this->assertSame('', (string) file_get_contents($this->path));
    }

    public function testCustomMaxAttempts(): void
    {
        $rl = new RateLimiter($this->path, maxAttempts: 3);
        $this->assertFalse($rl->recordFailure('1.2.3.4'));
        $this->assertFalse($rl->recordFailure('1.2.3.4'));
        $this->assertTrue($rl->recordFailure('1.2.3.4'));
        $this->assertTrue($rl->isBlocked('1.2.3.4'));
    }

    public function testWindowDecay(): void
    {
        // Use a 1-second window so we can test expiry
        $rl = new RateLimiter($this->path, maxAttempts: 3, windowSeconds: 1);
        $this->assertFalse($rl->recordFailure('1.2.3.4'));
        $this->assertFalse($rl->recordFailure('1.2.3.4'));

        sleep(2);

        // Old failures decayed, counter resets
        $this->assertFalse($rl->recordFailure('1.2.3.4'));
        $this->assertFalse($rl->isBlocked('1.2.3.4'));
    }

    public function testStalePartialEntriesCleanedUp(): void
    {
        $rl = new RateLimiter($this->path, maxAttempts: 3, windowSeconds: 1);
        $rl->recordFailure('1.2.3.4');

        sleep(2);

        // Recording a failure for another IP should clean up the stale entry
        $rl->recordFailure('5.6.7.8');

        $data = json_decode((string) file_get_contents($this->path), true);
        $this->assertIsArray($data);
        $this->assertArrayNotHasKey('1.2.3.4', $data);
        $this->assertArrayHasKey('5.6.7.8', $data);
    }

    public function testCorruptStateFileIsTolerated(): void
    {
        file_put_contents($this->path, '{ truncated');

        $rl = new RateLimiter($this->path, maxAttempts: 2);

        $this->assertFalse($rl->isBlocked('1.2.3.4'));
        $this->assertFalse($rl->recordFailure('1.2.3.4'));
        $this->assertTrue($rl->recordFailure('1.2.3.4'));
    }

    public function testMalformedEntryIsDiscarded(): void
    {
        file_put_contents($this->path, (string) json_encode([
            '1.2.3.4' => ['count' => 'lots'],
        ]));

        $rl = new RateLimiter($this->path, maxAttempts: 2);

        $this->assertFalse($rl->isBlocked('1.2.3.4'));
    }
}
