<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Cabang;
use App\Models\Kupon;
use App\Models\MetodePembayaran;
use App\Models\Mobil;
use App\Models\Pembayaran;
use App\Models\Rental;
use App\Models\Supir;
use App\Models\TipeMobil;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CheckoutTotalTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Mobil $mobil;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, UserSeeder::class]);

        $this->customer = User::where('email', 'customer@rentalku.test')->firstOrFail();

        $cabang = Cabang::create(['name' => 'A', 'address' => 'Jl A', 'phone' => '081']);
        MetodePembayaran::create([
            'name' => 'Transfer Bank',
            'nomor_akun' => '123',
            'cabang_id' => null,
        ]);
        $brand = Brand::create(['name' => 'Toyota']);
        $tipe = TipeMobil::create(['name' => 'MPV']);

        $this->mobil = Mobil::create([
            'brand_id' => $brand->id,
            'tipe_mobil_id' => $tipe->id,
            'cabang_id' => $cabang->id,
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

    private function payload(int $hari = 2, array $extra = []): array
    {
        return array_merge([
            'tanggal_mulai' => now()->addDay()->toDateString(),
            'tanggal_selesai' => now()->addDays(1 + $hari)->toDateString(),
            'jam_ambil' => '09:00',
            'jam_kembali' => '17:00',
        ], $extra);
    }

    private function assertDpTercatat(Rental $rental, float $jumlah): void
    {
        $this->assertDatabaseHas('pembayarans', [
            'rental_id' => $rental->id,
            'catatan' => Pembayaran::CATATAN_DP,
            'jumlah' => $jumlah,
            'status' => 'Disetujui',
            'bukti' => null,
        ]);
    }

    public function test_store_biaya_penuh_dan_dp_tercatat(): void
    {
        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload())
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(600000.0, (float) $rental->subtotal);
        $this->assertEquals(600000.0, (float) $rental->total_harga);
        $this->assertEquals(500000.0, (float) $rental->deposit);
        $this->assertDpTercatat($rental, 500000.0);
        $this->assertEquals(100000.0, $rental->sisaTagihan());
        $this->assertFalse($rental->pembayaranLunas());
    }

    public function test_store_tiga_hari_biaya_penuh_dan_dp(): void
    {
        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload(3))
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(900000.0, (float) $rental->subtotal);
        $this->assertEquals(900000.0, (float) $rental->total_harga);
        $this->assertDpTercatat($rental, 500000.0);
        $this->assertEquals(400000.0, $rental->sisaTagihan());
    }

    public function test_store_lima_hari_biaya_penuh_dan_dp(): void
    {
        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload(5))
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(1500000.0, (float) $rental->subtotal);
        $this->assertEquals(1500000.0, (float) $rental->total_harga);
        $this->assertDpTercatat($rental, 500000.0);
        $this->assertEquals(1000000.0, $rental->sisaTagihan());
    }

    public function test_confirm_checkout_mencatat_dp(): void
    {
        $payload = $this->payload();

        session([
            'checkout_rental' => [
                'mobil_id' => $this->mobil->id,
                'tanggal_mulai' => $payload['tanggal_mulai'],
                'tanggal_selesai' => $payload['tanggal_selesai'],
                'jam_ambil' => $payload['jam_ambil'],
                'jam_kembali' => $payload['jam_kembali'],
                'jumlah_hari' => 2,
                'supir_id' => null,
                'kode_promo' => null,
                'catatan' => null,
                'harga_perhari' => 300000,
                'subtotal_mobil' => 600000,
                'subtotal_supir' => 0,
                'deposit' => 500000,
                'diskon' => 0,
                'total_harga' => 600000,
                'wajib_bayar_sekarang' => 500000,
                'sisa_setelah_dp' => 100000,
            ],
        ]);

        $this->actingAs($this->customer)
            ->postJson(route('rentals.checkout.confirm', $this->mobil))
            ->assertOk()
            ->assertJsonPath('success', true);

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(600000.0, (float) $rental->total_harga);
        $this->assertDpTercatat($rental, 500000.0);
        $this->assertEquals(100000.0, $rental->sisaTagihan());
    }

    public function test_checkout_session_biaya_penuh(): void
    {
        $this->actingAs($this->customer)
            ->postJson(route('rentals.checkout', $this->mobil), $this->payload())
            ->assertOk()
            ->assertJsonPath('success', true);

        $checkout = session('checkout_rental');

        $this->assertEquals(600000.0, (float) $checkout['total_harga']);
        $this->assertEquals(500000.0, (float) $checkout['deposit']);
        $this->assertEquals(500000.0, (float) $checkout['wajib_bayar_sekarang']);
        $this->assertEquals(100000.0, (float) $checkout['sisa_setelah_dp']);
        $this->assertSame('09:00', $checkout['jam_ambil']);
        $this->assertSame('17:00', $checkout['jam_kembali']);
    }

    public function test_dp_dibatasi_biaya_rental(): void
    {
        $this->mobil->update(['harga_perhari' => 100000]);

        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload())
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(200000.0, (float) $rental->subtotal);
        $this->assertEquals(200000.0, (float) $rental->total_harga);
        $this->assertEquals(200000.0, (float) $rental->deposit);
        $this->assertDpTercatat($rental, 200000.0);
        $this->assertEquals(0.0, $rental->sisaTagihan());
        $this->assertTrue($rental->pembayaranLunas());
    }

    // 600000 subtotal - 100000 promo = 500000 biaya, dikurangi DP 200000.
    public function test_total_dengan_promo_dan_dp(): void
    {
        Kupon::create([
            'code' => 'HEMAT100',
            'jenis' => 'nominal',
            'value' => 100000,
            'kuota' => 10,
            'terpakai' => 0,
            'minimal_pembelian' => 0,
        ]);

        $this->mobil->update(['deposit' => 200000]);

        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload(2, ['kode_promo' => 'HEMAT100']))
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(100000.0, (float) $rental->diskon);
        $this->assertEquals(500000.0, (float) $rental->total_harga);
        $this->assertDpTercatat($rental, 200000.0);
        $this->assertEquals(300000.0, $rental->sisaTagihan());
    }

    // 1 hari: 500000 subtotal - 50000 CASH50 = 450000 biaya.
    // DP ikut ter-cap di 450000, sisa setelah DP = 0.
    public function test_cash50_satu_hari_dp_tercap_di_biaya(): void
    {
        $this->mobil->update(['harga_perhari' => 500000]);

        Kupon::create([
            'code' => 'CASH50',
            'jenis' => 'nominal',
            'value' => 50000,
            'kuota' => 50,
            'terpakai' => 0,
            'minimal_pembelian' => 300000,
        ]);

        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload(1, ['kode_promo' => 'CASH50']))
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();

        $this->assertEquals(500000.0, (float) $rental->subtotal);
        $this->assertEquals(50000.0, (float) $rental->diskon);
        $this->assertEquals(450000.0, (float) $rental->total_harga);
        $this->assertEquals(450000.0, (float) $rental->deposit);
        $this->assertDpTercatat($rental, 450000.0);
        $this->assertEquals(0.0, $rental->sisaTagihan());
        $this->assertTrue($rental->pembayaranLunas());
    }

    public function test_tampilan_checkout_hitung_ulang_dari_sesi_lama(): void
    {
        $payload = $this->payload();

        session([
            'checkout_rental' => [
                'mobil_id' => $this->mobil->id,
                'tanggal_mulai' => $payload['tanggal_mulai'],
                'tanggal_selesai' => $payload['tanggal_selesai'],
                'jam_ambil' => $payload['jam_ambil'],
                'jam_kembali' => $payload['jam_kembali'],
                'jumlah_hari' => 1,
                'supir_id' => null,
                'kode_promo' => null,
                'catatan' => null,
                'harga_perhari' => 500000,
                'subtotal_mobil' => 500000,
                'subtotal_supir' => 0,
                'deposit' => 500000,
                'diskon' => 0,
                'total_harga' => 0,
                'wajib_bayar_sekarang' => 500000,
                'sisa_setelah_dp' => 0,
            ],
        ]);

        $this->actingAs($this->customer)
            ->get(route('rentals.checkout.show', $this->mobil))
            ->assertOk()
            ->assertSee('Rp 500.000', false)
            ->assertSee('id="pembayaran-invalid"', false)
            ->assertDontSee('>Pembayaran tidak valid<', false);

        $this->assertEquals(500000.0, (float) session('checkout_rental')['total_harga']);
        $this->assertEquals(500000.0, (float) session('checkout_rental')['wajib_bayar_sekarang']);
        $this->assertEquals(0.0, (float) session('checkout_rental')['sisa_setelah_dp']);
    }

    public function test_minimal_pembelian_promo_ditolak_dengan_pesan(): void
    {
        Kupon::create([
            'code' => 'COMINGSOON',
            'jenis' => 'nominal',
            'value' => 100000,
            'kuota' => 40,
            'terpakai' => 0,
            'minimal_pembelian' => 750000,
        ]);

        $this->actingAs($this->customer)
            ->postJson(route('rentals.store', $this->mobil), $this->payload(1, ['kode_promo' => 'COMINGSOON']))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Minimal pembelian COMINGSOON adalah Rp 750.000.');

        $this->assertDatabaseCount('rentals', 0);
    }

    public function test_diskon_seratus_persen_ditolak(): void
    {
        Kupon::create([
            'code' => 'GRATIS',
            'jenis' => 'persen',
            'value' => 100,
            'kuota' => 10,
            'terpakai' => 0,
            'minimal_pembelian' => 0,
        ]);

        $this->actingAs($this->customer)
            ->postJson(route('rentals.store', $this->mobil), $this->payload(2, ['kode_promo' => 'GRATIS']))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Total biaya rental menjadi Rp 0 setelah diskon. Promo tidak dapat diterapkan.');

        $this->assertDatabaseCount('rentals', 0);
    }

    // Endpoint detail admin dan pengembalian harus memakai sumber hitung yang sama dengan checkout.
    public function test_detail_admin_dan_pengembalian_sama_dengan_rincian_checkout(): void
    {
        $supir = Supir::create([
            'name' => 'Budi',
            'phone' => '081',
            'tarif_perhari' => 100000,
            'status' => 'Tersedia',
        ]);

        Kupon::create([
            'code' => 'HEMAT100',
            'jenis' => 'nominal',
            'value' => 100000,
            'kuota' => 10,
            'terpakai' => 0,
            'minimal_pembelian' => 0,
        ]);

        $this->mobil->update(['deposit' => 200000]);

        $this->actingAs($this->customer)
            ->post(route('rentals.store', $this->mobil), $this->payload(2, [
                'supir_id' => $supir->id,
                'kode_promo' => 'HEMAT100',
                'catatan' => 'Mohon cek ban cadangan.',
            ]))
            ->assertRedirect();

        $rental = Rental::latest('id')->firstOrFail();
        $admin = User::where('email', 'admin@rentalku.test')->firstOrFail();
        $fresh = $rental->fresh();
        $expected = array_merge($fresh->rincianBiaya(), [
            'total_dibayar' => $fresh->totalDibayar(),
            'sisa_tagihan' => $fresh->sisaTagihan(),
        ]);

        foreach (['rentals.detail', 'pengembalian.detail'] as $route) {
            $response = $this->actingAs($admin)
                ->getJson(route($route, $rental))
                ->assertOk();

            foreach ($expected as $field => $value) {
                $this->assertEquals($value, $response->json($field), $route . ':' . $field);
            }

            $response->assertJsonPath('jam_ambil', '09:00')
                ->assertJsonPath('jam_kembali', '17:00')
                ->assertJsonPath('kode_promo', 'HEMAT100')
                ->assertJsonPath('opsi_supir', 'Dengan Supir')
                ->assertJsonPath('nama_supir', 'Budi')
                ->assertJsonPath('catatan', 'Mohon cek ban cadangan.')
                ->assertJsonPath('status_dp', 'Lunas')
                ->assertJsonPath('status_pembayaran', 'Belum dibayar')
                ->assertJsonPath('pembayaran.jenis', 'DP');
        }
    }
}
