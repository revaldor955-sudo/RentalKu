<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Cabang;
use App\Models\Denda;
use App\Models\Kompensasi;
use App\Models\MetodePembayaran;
use App\Models\Mobil;
use App\Models\Pembayaran;
use App\Models\Rental;
use App\Models\TipeMobil;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerAlurTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $admin;

    private Cabang $cabangA;

    private Cabang $cabangB;

    private Mobil $mobil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, UserSeeder::class]);

        $this->customer = User::where('email', 'customer@rentalku.test')->firstOrFail();
        $this->admin = User::where('email', 'admin@rentalku.test')->firstOrFail();
        $this->cabangA = Cabang::create(['name' => 'A', 'address' => 'Jl A', 'phone' => '081']);
        $this->cabangB = Cabang::create(['name' => 'B', 'address' => 'Jl B', 'phone' => '082']);

        $brand = Brand::create(['name' => 'Toyota']);
        $tipe = TipeMobil::create(['name' => 'MPV']);

        $this->mobil = Mobil::create([
            'brand_id' => $brand->id,
            'tipe_mobil_id' => $tipe->id,
            'cabang_id' => $this->cabangA->id,
            'name' => 'Avanza',
            'plate_number' => 'D 1 A',
            'tahun' => 2022,
            'transmisi' => 'Manual',
            'kapasitas' => 7,
            'warna' => 'Hitam',
            'harga_perhari' => 300000,
            'deposit' => 500000,
            'status' => 'Tersedia',
        ]);
    }

    private function buatRentalSelesai(): Rental
    {
        return Rental::create([
            'user_id' => $this->customer->id,
            'mobil_id' => $this->mobil->id,
            'tanggal_mulai' => now()->subDays(3)->toDateString(),
            'tanggal_selesai' => now()->subDay()->toDateString(),
            'jumlah_hari' => 2,
            'harga_perhari' => 300000,
            'subtotal' => 600000,
            'deposit' => 500000,
            'total_harga' => 100000,
            'status' => 'Selesai',
        ]);
    }

    private function lunasiSewa(Rental $rental): void
    {
        $metode = MetodePembayaran::firstOrCreate(
            ['name' => 'Transfer Bank'],
            ['nomor_akun' => '123', 'cabang_id' => null]
        );

        Pembayaran::create([
            'rental_id' => $rental->id,
            'metode_pembayaran_id' => $metode->id,
            'tanggal_bayar' => now()->toDateString(),
            'jumlah' => $rental->total_harga,
            'bukti' => 'bukti_pembayaran/test.jpg',
            'status' => 'Disetujui',
        ]);
    }

    public function test_dashboard_customer_ok(): void
    {
        $this->actingAs($this->customer)
            ->get('/customer/dashboard')
            ->assertOk();
    }

    public function test_form_bayar_denda_memiliki_metode_pembayaran(): void
    {
        MetodePembayaran::create([
            'name' => 'Transfer Bank',
            'nomor_akun' => '123',
            'cabang_id' => null,
        ]);

        $rental = $this->buatRentalSelesai();

        Denda::create([
            'rental_id' => $rental->id,
            'jenis' => 'keterlambatan',
            'nominal' => 150000,
            'status' => 'belum bayar',
        ]);

        $this->actingAs($this->customer)
            ->get('/customer/riwayat')
            ->assertOk()
            ->assertSee('name="metode_pembayaran_id"', false)
            ->assertSee('-- Pilih Metode Pembayaran --')
            ->assertSee('Transfer Bank')
            ->assertSee('Rekening / Akun Pembayaran')
            ->assertSee('data-denda-metode-detail=', false)
            ->assertSee('Nomor akun:')
            ->assertSee('123');
    }

    public function test_master_terkunci_untuk_tamu(): void
    {
        $this->get('/metode_pembayarans')->assertRedirect('/login');
    }

    public function test_customer_ditolak_akses_master(): void
    {
        $this->actingAs($this->customer)
            ->get('/metode_pembayarans')
            ->assertForbidden();
    }

    public function test_klaim_ganda_aktif_ditolak(): void
    {
        Storage::fake('public');

        $rental = $this->buatRentalSelesai();

        Kompensasi::create([
            'mobil_id' => $this->mobil->id,
            'rental_id' => $rental->id,
            'customer_id' => $this->customer->id,
            'jenis' => 'pengembalian_dana',
            'nominal' => 100000,
            'alasan' => 'Coba.',
            'tanggal' => now()->toDateString(),
        ]);

        $res = $this->actingAs($this->admin)
            ->postJson('/kompensasis', [
                'customer_id' => $this->customer->id,
                'rental_id' => $rental->id,
                'mobil_id' => $this->mobil->id,
                'jenis' => 'pengembalian_dana',
                'nominal' => 50000,
                'alasan' => 'Coba lagi.',
                'tanggal' => now()->toDateString(),
                'bukti' => [
                    UploadedFile::fake()->image('bukti1.jpg'),
                    UploadedFile::fake()->image('bukti2.jpg'),
                ],
            ]);

        $res->assertStatus(422);
        $res->assertJsonPath('message', 'Rental ini sudah memiliki kompensasi.');
        $this->assertSame(1, Kompensasi::where('rental_id', $rental->id)->count());
    }

    public function test_bayar_denda_jadi_menunggu_verifikasi(): void
    {
        Storage::fake('public');

        $rental = $this->buatRentalSelesai();
        $this->lunasiSewa($rental);

        $denda = Denda::create([
            'rental_id' => $rental->id,
            'jenis' => 'keterlambatan',
            'nominal' => 150000,
            'status' => 'belum bayar',
        ]);

        $metode = MetodePembayaran::firstOrFail();

        $this->actingAs($this->customer)
            ->post("/customer/dendas/{$denda->id}/bayar", [
                'metode_pembayaran_id' => $metode->id,
                'bukti_bayar' => UploadedFile::fake()->image('bukti.jpg'),
                'tanggal_bayar' => now()->toDateString(),
            ])
            ->assertRedirect();

        $this->assertSame('menunggu verifikasi', $denda->fresh()->status);
        $this->assertNotNull($denda->fresh()->bukti_bayar);
        $this->assertSame($metode->id, $denda->fresh()->metode_pembayaran_id);
    }

    public function test_bayar_denda_json_sukses(): void
    {
        Storage::fake('public');

        $rental = $this->buatRentalSelesai();
        $this->lunasiSewa($rental);

        $denda = Denda::create([
            'rental_id' => $rental->id,
            'jenis' => 'keterlambatan',
            'nominal' => 150000,
            'status' => 'belum bayar',
        ]);

        $metode = MetodePembayaran::firstOrFail();

        $res = $this->actingAs($this->customer)->post(
            "/customer/dendas/{$denda->id}/bayar",
            [
                'metode_pembayaran_id' => $metode->id,
                'bukti_bayar' => UploadedFile::fake()->image('bukti.jpg'),
                'tanggal_bayar' => now()->toDateString(),
            ],
            ['Accept' => 'application/json']
        );

        $res->assertOk()->assertJson([
            'success' => true,
            'status' => 'menunggu verifikasi',
        ]);

        $denda->refresh();
        $this->assertSame('menunggu verifikasi', $denda->status);
        $this->assertNotNull($denda->bukti_bayar);
        $this->assertSame($metode->id, $denda->metode_pembayaran_id);
        Storage::disk('public')->assertExists($denda->bukti_bayar);
    }

    public function test_bayar_denda_tanpa_metode_ditolak(): void
    {
        Storage::fake('public');

        $rental = $this->buatRentalSelesai();
        $this->lunasiSewa($rental);

        $denda = Denda::create([
            'rental_id' => $rental->id,
            'jenis' => 'keterlambatan',
            'nominal' => 150000,
            'status' => 'belum bayar',
        ]);

        $this->actingAs($this->customer)
            ->postJson("/customer/dendas/{$denda->id}/bayar", [
                'bukti_bayar' => UploadedFile::fake()->image('bukti.jpg'),
                'tanggal_bayar' => now()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.metode_pembayaran_id.0', 'Metode pembayaran wajib dipilih.');

        $this->assertSame('belum bayar', $denda->fresh()->status);
    }

    public function test_bayar_denda_metode_cabang_lain_ditolak(): void
    {
        Storage::fake('public');

        $rental = $this->buatRentalSelesai();
        $this->lunasiSewa($rental);

        $metodeB = MetodePembayaran::create([
            'name' => 'BCA B',
            'nomor_akun' => '999',
            'cabang_id' => $this->cabangB->id,
        ]);

        $denda = Denda::create([
            'rental_id' => $rental->id,
            'jenis' => 'keterlambatan',
            'nominal' => 150000,
            'status' => 'belum bayar',
        ]);

        $this->actingAs($this->customer)
            ->postJson("/customer/dendas/{$denda->id}/bayar", [
                'metode_pembayaran_id' => $metodeB->id,
                'bukti_bayar' => UploadedFile::fake()->image('bukti.jpg'),
                'tanggal_bayar' => now()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.metode_pembayaran_id.0', 'Metode pembayaran tidak tersedia untuk cabang ini.');

        $this->assertSame('belum bayar', $denda->fresh()->status);
    }

    public function test_bayar_denda_json_404(): void
    {
        $this->actingAs($this->customer)
            ->postJson('/customer/dendas/999999/bayar')
            ->assertNotFound()
            ->assertJsonPath('message', 'Denda tidak ditemukan. Mungkin sudah dihapus.');
    }

    public function test_bayar_denda_plain_404_redirect(): void
    {
        $this->actingAs($this->customer)
            ->post('/customer/dendas/999999/bayar')
            ->assertRedirect('/customer/dashboard')
            ->assertSessionHas('error', 'Denda tidak ditemukan. Mungkin sudah dihapus.');
    }

    public function test_bayar_denda_bukan_pemilik_ditolak(): void
    {
        $lain = User::factory()->create([
            'roles_id' => $this->customer->roles_id,
        ]);

        $denda = Denda::create([
            'rental_id' => $this->buatRentalSelesai()->id,
            'jenis' => 'kerusakan',
            'nominal' => 300000,
            'status' => 'belum bayar',
        ]);

        $this->actingAs($lain)
            ->postJson("/customer/dendas/{$denda->id}/bayar")
            ->assertForbidden()
            ->assertJsonPath('message', 'Anda tidak memiliki akses ke denda ini.');
    }

    public function test_bayar_denda_status_bukan_belum_bayar_ditolak(): void
    {
        $rental = $this->buatRentalSelesai();
        $this->lunasiSewa($rental);

        $denda = Denda::create([
            'rental_id' => $rental->id,
            'jenis' => 'kehilangan',
            'nominal' => 500000,
            'status' => 'lunas',
        ]);

        $this->actingAs($this->customer)
            ->postJson("/customer/dendas/{$denda->id}/bayar")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Denda sudah dibayar atau sedang diverifikasi.')
            ->assertJsonPath('errors.denda.0', 'Denda sudah dibayar atau sedang diverifikasi.');
    }

    public function test_metode_cabang_lain_ditolak(): void
    {
        Storage::fake('public');

        $metodeB = MetodePembayaran::create([
            'name' => 'BCA B',
            'nomor_akun' => '999',
            'cabang_id' => $this->cabangB->id,
        ]);

        $rental = Rental::create([
            'user_id' => $this->customer->id,
            'mobil_id' => $this->mobil->id,
            'tanggal_mulai' => now()->toDateString(),
            'tanggal_selesai' => now()->addDays(2)->toDateString(),
            'jumlah_hari' => 2,
            'harga_perhari' => 300000,
            'subtotal' => 600000,
            'deposit' => 500000,
            'total_harga' => 100000,
            'status' => 'Disetujui',
        ]);

        $this->actingAs($this->customer)
            ->postJson("/customer/pembayaran/{$rental->id}", [
                'metode_pembayaran_id' => $metodeB->id,
                'tanggal_bayar' => now()->toDateString(),
            ])
            ->assertStatus(422);
    }

    public function test_halaman_kompensasi_customer_ok(): void
    {
        $this->actingAs($this->customer)
            ->get('/customer/kompensasi')
            ->assertOk();
    }
}
