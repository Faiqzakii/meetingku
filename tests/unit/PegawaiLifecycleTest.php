<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Support\Libraries\PegawaiTestDatabase;

/** @internal */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PegawaiLifecycleTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private string $passwordHash;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('sqlite3')) {
            $this->markTestSkipped('SQLite3 is required for employee lifecycle tests.');
        }

        $this->mockSession();
        $this->db = PegawaiTestDatabase::create();
        $this->passwordHash = password_hash('sandi-awal', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->query('INSERT INTO pegawai (id, nama, nip, username, password, is_admin) VALUES '
            . "(1, 'Admin Uji', '198501012010011001', 'admin-uji', ?, 1), "
            . "(2, 'Pegawai Uji', '198501012010011002', 'pegawai-uji', ?, 0)", [$this->passwordHash, $this->passwordHash]);
    }

    public function testLoginRotatesSessionAndPasswordResetRevokesItOnAPublicRoute(): void
    {
        $this->submit('auth/login', ['username' => 'admin-uji', 'password' => 'sandi-awal'])->assertRedirect();
        $this->assertTrue(session()->didRegenerate);
        $authenticated = session()->get();
        $this->withSession($authenticated)->get('auth/login')->assertRedirectTo(base_url('meeting/calendar'));

        $resetHash = password_hash('sandi-baru', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->db->table('pegawai')->where('id', 1)->update(['password' => $resetHash]);

        $this->withSession($authenticated)->get('auth/login')->assertStatus(200);
        $this->assertNull(session()->get('logged_in'));
        $this->submit('auth/login', ['username' => 'admin-uji', 'password' => 'sandi-baru'])->assertRedirect();
        $this->withSession(session()->get())->get('auth/login')->assertRedirectTo(base_url('meeting/calendar'));
    }

    public function testUnboundSessionMustLogInAgain(): void
    {
        $legacy = $this->adminSession();
        unset($legacy['password_fingerprint']);

        $this->withSession($legacy)->get('pegawai/edit/2')->assertRedirectTo(base_url('auth/login'));
    }

    public function testDemotionTakesEffectBeforeAdminFilterOnTheNextRequest(): void
    {
        $this->db->table('pegawai')->where('id', 1)->update(['is_admin' => 0]);
        $denied = $this->withSession($this->adminSession())
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('pegawai/edit/2');

        $denied->assertStatus(403);
        $this->assertFalse(session()->get('is_admin'));
        $this->assertTrue(session()->get('logged_in'));
    }

    public function testEditRejectsOlderSnapshotWithoutOverwritingTheCurrentEmployee(): void
    {
        $identity = $this->adminSession();
        $form = $this->withSession($identity)->get('pegawai/edit/2');
        $form->assertStatus(200);
        $this->assertSame(1, preg_match('/name="revision" value="([a-f0-9]{64})"/', $form->response()->getBody(), $token));

        $this->submit('pegawai/update/2', [
            '_method' => 'PUT',
            'revision' => $token[1],
            'username' => 'PEGAWAI-UJI',
        ], $identity)->assertRedirectTo(site_url('pegawai'));
        $this->assertSame('PEGAWAI-UJI', $this->db->table('pegawai')->where('id', 2)->get()->getRowArray()['username']);

        $this->submit('pegawai/update/2', [
            '_method' => 'PUT',
            'revision' => $token[1],
            'nama' => 'Nama Dari Form Lama',
            'username' => 'pegawai-uji',
        ], $identity)->assertRedirectTo(site_url('pegawai/edit/2'));
        $this->assertArrayHasKey('revision', session()->getFlashdata('errors'));
        $current = $this->db->table('pegawai')->where('id', 2)->get()->getRowArray();
        $this->assertSame('PEGAWAI-UJI', $current['username']);
        $this->assertSame('Pegawai Uji', $current['nama']);
    }

    public function testDeletionPreservesActiveOwnershipAndKeepsCancelledBookingHistory(): void
    {
        $this->db->query('CREATE TABLE meeting (id INTEGER PRIMARY KEY, pegawai_id INTEGER, status TEXT, waktu_selesai TEXT, '
            . 'FOREIGN KEY (pegawai_id) REFERENCES pegawai(id) ON DELETE SET NULL)');
        $this->db->query("INSERT INTO meeting VALUES (1, 2, 'pending', ?)", [date('Y-m-d H:i:s', time() + 3600)]);
        $identity = $this->adminSession();

        $this->submit('pegawai/delete/2', [], $identity)->assertRedirectTo(site_url('pegawai'));
        $this->assertStringContainsString('masih memiliki pemesanan aktif', session()->getFlashdata('error'));
        $this->assertSame(2, $this->db->table('meeting')->where('id', 1)->get()->getRowArray()['pegawai_id']);

        $this->db->table('meeting')->where('id', 1)->update(['status' => 'cancelled']);
        $this->submit('pegawai/delete/2', [], $identity)->assertRedirectTo(site_url('pegawai'));
        $this->assertNull($this->db->table('pegawai')->where('id', 2)->get()->getRowArray());
        $booking = $this->db->table('meeting')->where('id', 1)->get()->getRowArray();
        $this->assertSame('cancelled', $booking['status']);
        $this->assertNull($booking['pegawai_id']);

        $this->withSession(array_replace($identity, ['pegawai_id' => 2, 'is_admin' => false]))
            ->get('auth/login')->assertStatus(200);
        $this->assertNull(session()->get('pegawai_id'));
    }

    private function adminSession(): array
    {
        return [
            'pegawai_id' => 1,
            'logged_in' => true,
            'is_admin' => true,
            'password_fingerprint' => hash('sha256', $this->passwordHash),
        ];
    }

    private function submit(string $path, array $data = [], array $identity = []): TestResponse
    {
        $data[csrf_token()] = csrf_hash();

        return $this->withSession($identity)->post($path, $data);
    }
}
