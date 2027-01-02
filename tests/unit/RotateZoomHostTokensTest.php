<?php

use CodeIgniter\CLI\CLI;
use CodeIgniter\CLI\Console;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Database;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RotateZoomHostTokensTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for the restore fixture.');
        }
        $config = new class extends Database {
            public array $tests = ['DBDriver' => 'SQLite3', 'database' => ':memory:', 'DBPrefix' => 'old_', 'DBDebug' => true];
        };
        Factories::injectMock('config', Database::class, $config);
        $this->db = Database::connect();
        $this->db->query('CREATE TABLE old_meeting (id INTEGER PRIMARY KEY, start_token TEXT UNIQUE)');
        $this->db->query("INSERT INTO old_meeting VALUES (0, 'former-owner'), (1, '   '), (2, NULL), (3, '')");
    }

    public function testOnlyExactBareApplyCanRotateRestoredTokens(): void
    {
        $this->assertSame(EXIT_SUCCESS, $this->spark());
        $this->assertStringContainsString('Simulasi: 2', $this->getStreamFilterBuffer());
        $this->assertSame('former-owner', $this->tokens()[0]);
        foreach ([['--apply', 'false'], ['--apply', '0'], ['--apply=false'], ['--apply', ''], ['-apply'],
            ['--apply', '--apply'], ['--apply', 'false', '--apply'], ['--apply', '--unknown'], ['extra', '--apply']] as $args) {
            $this->assertSame(EXIT_ERROR, $this->spark(...$args), implode(' ', $args));
            $this->assertSame('former-owner', $this->tokens()[0]);
        }
        $this->assertSame(EXIT_SUCCESS, $this->spark('--apply'));
        [$token, $spaces, $absent, $empty] = $this->tokens();
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $spaces);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token);
        $this->assertNull($absent);
        $this->assertSame('', $empty);
        $this->assertStringNotContainsString('former-owner', $this->getStreamFilterBuffer());
        $this->assertStringNotContainsString($token, $this->getStreamFilterBuffer());
    }

    public function testSkippedUpdateAfterFirstPageRollsBackEveryToken(): void
    {
        for ($id = 4; $id <= 110; $id++) {
            $this->db->table('meeting')->insert(['id' => $id, 'start_token' => "owner-{$id}"]);
        }
        $before = $this->tokens();
        $this->db->query('CREATE TRIGGER skip_last BEFORE UPDATE ON old_meeting WHEN OLD.id = 110 BEGIN SELECT RAISE(IGNORE); END');
        $this->assertSame(EXIT_ERROR, $this->spark('--apply'));
        $this->assertSame($before, $this->tokens());
        $this->db->query('DROP TRIGGER skip_last');
        $this->assertSame(EXIT_SUCCESS, $this->spark('--apply'));
        $after = array_filter($this->tokens());
        $this->assertCount(109, array_unique($after));
        $this->assertSame([], array_intersect($before, $after));
    }

    private function tokens(): array
    {
        return array_column($this->db->table('meeting')->orderBy('id')->get()->getResultArray(), 'start_token');
    }

    private function spark(string ...$args): int
    {
        $argv = $_SERVER['argv'] ?? [];
        try {
            $_SERVER['argv'] = ['spark', 'zoom:rotate-host-tokens', ...$args];
            CLI::init();
            return (new Console())->run();
        } finally {
            $_SERVER['argv'] = $argv;
            CLI::init();
        }
    }
}
