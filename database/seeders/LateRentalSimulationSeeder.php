<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Cabang;
use App\Models\Denda;
use App\Models\MetodePembayaran;
use App\Models\Mobil;
use App\Models\Pembayaran;
use App\Models\Rental;
use App\Models\Role;
use App\Models\TipeMobil;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class LateRentalSimulationSeeder extends Seeder
{
    public function run(): void
    {
        $customer = $this->customer();
        $metode = $this->metodePembayaran();
        $mulai = Carbon::today()->subDays(4);
        $selesai = Carbon::today()->subDays(2);

        $rows = [
            ['marker' => 'Simulasi keterlambatan: disetujui', 'status' => 'Disetujui'],
            ['marker' => 'Simulasi keterlambatan: berjalan', 'status' => 'Berjalan'],
        ];

        foreach ($rows as $index => $row) {
            $mobil = $this->mobil($index);
            $harga = (float) $mobil->harga_perhari;
            $subtotal = 2 * $harga;

            $rental = Rental::updateOrCreate(
                ['catatan' => $row['marker']],
                [
                    'user_id' => $customer->id,
                    'mobil_id' => $mobil->id,
                    'tanggal_mulai' => $mulai->toDateString(),
                    'tanggal_selesai' => $selesai->toDateString(),
                    'jam_ambil' => '09:00',
                    'jam_kembali' => '17:00',
                    'jumlah_hari' => 2,
                    'harga_perhari' => $harga,
                    'subtotal' => $subtotal,
                    'deposit' => 0,
                    'kode_promo' => null,
                    'diskon' => 0,
                    'total_harga' => $subtotal,
                    'status' => $row['status'],
                    'tanggal_dikembalikan' => null,
                    'dikembalikan_oleh' => null,
                ]
            );

            Pembayaran::updateOrCreate(
                ['rental_id' => $rental->id, 'catatan' => null],
                [
                    'metode_pembayaran_id' => $metode->id,
                    'tanggal_bayar' => $mulai->toDateString(),
                    'jumlah' => $subtotal,
                    'bukti' => null,
                    'status' => 'Disetujui',
                ]
            );

            // sync() hanya memperbarui denda dengan status belum bayar; state lain harus dikembalikan agar simulasi tetap terdeteksi.
            Denda::where('rental_id', $rental->id)
                ->where('jenis', 'keterlambatan')
                ->where(function ($query) {
                    $query->whereNull('status')
                        ->orWhere('status', '!=', Denda::STATUS_BELUM_BAYAR);
                })
                ->update([
                    'status' => Denda::STATUS_BELUM_BAYAR,
                    'bukti_bayar' => null,
                    'tanggal_bayar' => null,
                ]);

            $mobil->update(['status' => 'Disewa']);
        }
    }

    private function customer(): User
    {
        $roleId = Role::where('name', 'Customer')->value('id')
            ?? Role::firstOrCreate(['name' => 'Customer'], ['description' => 'Pelanggan rental'])->id;

        $user = User::where('roles_id', $roleId)->orderBy('id')->first()
            ?? User::firstOrCreate(
                ['email' => 'late-simulation@rentalku.test'],
                [
                    'name' => 'Customer Simulasi Keterlambatan',
                    'roles_id' => $roleId,
                    'phone' => '081234567899',
                    'address' => 'Jl. Simulasi No. 1',
                    'password' => 'password123',
                ]
            );

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }

    private function mobil(int $index): Mobil
    {
        $mobil = Mobil::whereHas('cabang')->orderBy('id')->skip($index)->first();

        if ($mobil) {
            return $mobil;
        }

        $cabang = Cabang::first()
            ?? Cabang::create(['name' => 'Cabang Simulasi', 'address' => 'Jl. Simulasi No. 1']);
        $brand = Brand::first() ?? Brand::create(['name' => 'Toyota']);
        $tipe = TipeMobil::first() ?? TipeMobil::create(['name' => 'MPV']);

        return Mobil::firstOrCreate(
            ['plate_number' => 'SIM-'.($index + 1).'-LATE'],
            [
                'brand_id' => $brand->id,
                'tipe_mobil_id' => $tipe->id,
                'cabang_id' => $cabang->id,
                'name' => 'Mobil Simulasi Keterlambatan '.($index + 1),
                'tahun' => (int) now()->year,
                'transmisi' => 'Matic',
                'kapasitas' => 7,
                'warna' => 'Hitam',
                'harga_perhari' => 300000,
                'deposit' => 0,
                'status' => 'Disewa',
            ]
        );
    }

    private function metodePembayaran(): MetodePembayaran
    {
        return MetodePembayaran::whereNull('cabang_id')->orderBy('id')->first()
            ?? MetodePembayaran::firstOrCreate(
                ['name' => 'Transfer Bank'],
                ['nomor_akun' => '0000000000', 'cabang_id' => null]
            );
    }
}
