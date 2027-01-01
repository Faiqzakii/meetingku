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

    public function testSignedInTabsShareOneChannelOnlyUntilIdentityIsCleared(): void
    {
        $this->withSession($this->adminSession())->get('pegawai/edit/2')->assertStatus(200);
        $channel = session('csrf_channel');
        $this->assertNotEmpty($channel);
        $this->withSession()->get('pegawai/edit/1')->assertStatus(200);
        $this->assertSame($channel, session('csrf_channel'));

        $this->db->table('pegawai')->where('id', 1)->update(['password' => password_hash('sandi-baru', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->withSession()->get('login')->assertStatus(200);
        $this->assertNull(session('csrf_channel'));
        $this->submit('auth/login', ['username' => 'admin-uji', 'password' => 'sandi-baru'])->assertRedirect();
        $this->withSession()->get('pegawai/edit/2')->assertStatus(200);
        $this->assertNotEmpty(session('csrf_channel'));
        $this->assertNotSame($channel, session('csrf_channel'));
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

    public function testDuplicateIdentityCannotOverwriteAnotherAccountOrPromoteTheApplicant(): void
    {
        $employee = $this->db->table('pegawai')->where('id', 2)->get()->getRowArray();
        foreach (['nip' => '198501012010011001', 'username' => 'ADMIN-UJI'] as $field => $duplicate) {
            $this->submit('pegawai/update/2', [
                'revision' => App\Models\PegawaiModel::revision($employee), $field => $duplicate, 'is_admin' => '1',
            ], $this->adminSession())->assertSessionHas('errors');
            $this->assertArrayHasKey($field, session()->getFlashdata('errors'));
            $this->assertSame($employee, $this->db->table('pegawai')->where('id', 2)->get()->getRowArray());
        }
    }

    public function testLinkedLocalAccountRejectsForcedIdentityChangesButKeepsLocalContactAndRoleControls(): void
    {
        $this->db->table('menara_pegawai')->insert(['menara_id' => 'linked', 'status' => 'AKTIF']);
        $this->db->table('pegawai')->where('id', 2)->update(['menara_id' => 'linked']);
        $original = $this->db->table('pegawai')->where('id', 2)->get()->getRowArray();
        $payload = [
            'revision' => App\Models\PegawaiModel::revision($original), 'is_admin' => '1', 'no_hp' => '081234567890',
            'menara_id' => 'forged', 'is_active' => '0', 'sso_only' => '1', 'admin_suspended' => '1',
        ];
        $this->submit('pegawai/update/2', ['nama' => 'Nama Palsu'] + $payload, $this->adminSession())->assertSessionHas('errors');
        $this->assertSame($original, $this->db->table('pegawai')->where('id', 2)->get()->getRowArray());
        $this->submit('pegawai/update/2', $payload, $this->adminSession())->assertSessionHas('success');
        $updated = $this->db->table('pegawai')->where('id', 2)->get()->getRowArray();
        $this->assertSame(1, $updated['is_admin']);
        $this->assertSame('081234567890', $updated['no_hp']);
        foreach (['menara_id', 'is_active', 'sso_only', 'admin_suspended', 'password'] as $field) {
            $this->assertSame($original[$field], $updated[$field]);
        }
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
