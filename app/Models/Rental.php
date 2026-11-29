<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class Rental extends Model
{

    protected $fillable = [
        'user_id',
        'mobil_id',
        'tanggal_mulai',
        'tanggal_selesai',
        'jam_ambil',
        'jam_kembali',
        'jumlah_hari',
        'harga_perhari',
        'subtotal',
        'deposit',
        'kode_promo',
        'diskon',
        'total_harga',
        'status',
        'catatan',
        'tanggal_dikembalikan',
        'dikembalikan_oleh',
    ];

    protected $casts = [
        'tanggal_mulai' => 'date',
        'tanggal_selesai' => 'date',
        'tanggal_dikembalikan' => 'datetime',
        'harga_perhari' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'deposit' => 'decimal:2',
        'diskon' => 'decimal:2',
        'total_harga' => 'decimal:2',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function mobil()
    {
        return $this->belongsTo(Mobil::class);
    }

    public function pembayaran()
    {
        return $this->hasOne(Pembayaran::class, 'rental_id')->orderByDesc('id');
    }

    public function pembayarans()
    {
        return $this->hasMany(Pembayaran::class, 'rental_id');
    }

    public static function hitungRincian(float $subtotalMobil, float $subtotalSupir, float $diskon, float $deposit): array
    {
        $subtotal = round($subtotalMobil + $subtotalSupir, 2);
        $biayaRental = round(max(0, $subtotal - $diskon), 2);
        $dp = round(min(max(0, $deposit), $biayaRental), 2);

        return [
            'subtotal_mobil' => round($subtotalMobil, 2),
            'subtotal_supir' => round($subtotalSupir, 2),
            'subtotal' => $subtotal,
            'diskon' => round($diskon, 2),
            'biaya_rental' => $biayaRental,
            'dp' => $dp,
            'wajib_bayar_sekarang' => $dp,
            'sisa_setelah_dp' => round($biayaRental - $dp, 2),
        ];
    }

    public function subtotalSupir(): float
    {
        if ($this->relationLoaded('supirs')) {
            return round((float) $this->supirs->sum(function ($supir) {
                return (float) ($supir->pivot->sub_total ?? 0);
            }), 2);
        }

        return round((float) $this->supirs()->sum('rental_supir.sub_total'), 2);
    }

    public function rincianBiaya(): array
    {
        return static::hitungRincian(
            (float) $this->subtotal,
            $this->subtotalSupir(),
            (float) $this->diskon,
            (float) $this->deposit
        );
    }

    public function tagihanPenuh(): float
    {
        return $this->rincianBiaya()['biaya_rental'];
    }

    public function statusDp(): string
    {
        $dp = $this->relationLoaded('pembayarans')
            ? $this->pembayarans->sortByDesc('id')->firstWhere('catatan', Pembayaran::CATATAN_DP)
            : $this->pembayarans()
                ->where('catatan', Pembayaran::CATATAN_DP)
                ->orderByDesc('id')
                ->first();

        if (!$dp) {
            return 'Belum dibayar';
        }

        return match ($dp->status) {
            'Disetujui' => 'Lunas',
            'Menunggu' => 'Menunggu Verifikasi',
            'Ditolak' => 'Ditolak',
            default => 'Belum dibayar',
        };
    }

    public function statusPembayaran(): string
    {
        if ($this->pembayaranLunas()) {
            return 'Lunas';
        }

        $rows = $this->relationLoaded('pembayarans')
            ? $this->pembayarans
            : $this->pembayarans()->get();

        $pelunasan = $rows
            ->filter(function ($pembayaran) {
                return $pembayaran->catatan !== Pembayaran::CATATAN_DP;
            })
            ->sortByDesc('id')
            ->first();

        if (!$pelunasan) {
            return 'Belum dibayar';
        }

        return match ($pelunasan->status) {
            'Disetujui' => 'Lunas',
            'Menunggu' => 'Menunggu Verifikasi',
            'Ditolak' => 'Ditolak',
            default => 'Belum dibayar',
        };
    }

    public function catatanTampil(): string
    {
        $catatan = trim((string) $this->catatan);

        return $catatan !== '' ? $catatan : 'Tidak ada catatan khusus.';
    }

    public function opsiSupir(): string
    {
        return $this->subtotalSupir() > 0 ? 'Dengan Supir' : 'Tanpa Supir (Lepas Kunci)';
    }

    public function namaSupir(): string
    {
        $supirs = $this->relationLoaded('supirs') ? $this->supirs : $this->supirs()->get();

        $nama = $supirs
            ->map(function ($supir) {
                return $supir->name ?? $supir->nama ?? '-';
            })
            ->filter(function ($value) {
                return $value !== '-' && trim((string) $value) !== '';
            })
            ->implode(', ');

        return $nama !== '' ? $nama : '-';
    }

    public function totalDibayar(): float
    {
        $query = $this->pembayarans();

        $pelunasan = (float) (clone $query)
            ->where('status', 'Disetujui')
            ->where(function ($builder) {
                $builder->whereNull('catatan')
                    ->orWhere('catatan', '!=', Pembayaran::CATATAN_DP);
            })
            ->sum('jumlah');

        $dp = (float) (clone $query)
            ->where('status', 'Disetujui')
            ->where('catatan', Pembayaran::CATATAN_DP)
            ->sum('jumlah');

        $adaDp = $this->pembayarans()
            ->where('catatan', Pembayaran::CATATAN_DP)
            ->exists();

        return round($pelunasan + ($adaDp ? $dp : (float) $this->deposit), 2);
    }

    public function sisaTagihan(): float
    {
        return round(max(0, $this->tagihanPenuh() - $this->totalDibayar()), 2);
    }

    public function pembayaranLunas(): bool
    {
        return $this->sisaTagihan() <= 0.009;
    }

    public function detailPayload(): array
    {
        $this->loadMissing([
            'user',
            'mobil.cabang',
            'pembayaran.metodePembayaran',
            'pembayarans',
            'rating',
            'supirs',
        ]);

        $rincian = $this->rincianBiaya();

        $supirs = $this->supirs
            ->map(function ($supir) {
                return [
                    'id' => $supir->id,
                    'nama' => $supir->name ?? $supir->nama ?? '-',
                    'tarif_perhari' => (float) ($supir->pivot->tarif_perhari ?? ($supir->tarif_perhari ?? 0)),
                    'subtotal' => (float) ($supir->pivot->sub_total ?? 0),
                ];
            })
            ->values();

        $pembayaran = $this->pembayaran;

        return [
            'id' => $this->id,
            'pelanggan' => $this->user->name ?? '-',
            'email' => $this->user->email ?? '-',
            'telepon' => $this->user->phone ?? '-',
            'alamat' => $this->user->address ?? '-',
            'mobil' => $this->mobil->name ?? '-',
            'plat' => $this->mobil->plate_number ?? '-',
            'mobil_image' => $this->mobil && $this->mobil->image ? asset($this->mobil->image) : null,
            'cabang' => $this->mobil->cabang->name ?? '-',
            'tanggal_mulai' => $this->tanggal_mulai ? Carbon::parse($this->tanggal_mulai)->format('d/m/Y') : '-',
            'tanggal_selesai' => $this->tanggal_selesai ? Carbon::parse($this->tanggal_selesai)->format('d/m/Y') : '-',
            'jam_ambil' => $this->jam_ambil ?: '-',
            'jam_kembali' => $this->jam_kembali ?: '-',
            'jumlah_hari' => (int) ($this->jumlah_hari ?? 0),
            'harga_perhari' => (float) ($this->harga_perhari ?? 0),
            'subtotal_mobil' => $rincian['subtotal_mobil'],
            'subtotal_supir' => $rincian['subtotal_supir'],
            'subtotal' => $rincian['subtotal'],
            'kode_promo' => $this->kode_promo ?: '-',
            'diskon' => $rincian['diskon'],
            'biaya_rental' => $rincian['biaya_rental'],
            'total_harga' => $rincian['biaya_rental'],
            'dp' => $rincian['dp'],
            'deposit' => $rincian['dp'],
            'wajib_bayar_sekarang' => $rincian['wajib_bayar_sekarang'],
            'sisa_setelah_dp' => $rincian['sisa_setelah_dp'],
            'total_dibayar' => $this->totalDibayar(),
            'sisa_tagihan' => $this->sisaTagihan(),
            'status' => $this->status,
            'status_dp' => $this->statusDp(),
            'status_pembayaran' => $this->statusPembayaran(),
            'opsi_supir' => $this->opsiSupir(),
            'nama_supir' => $this->namaSupir(),
            'catatan' => $this->catatanTampil(),
            'supirs' => $supirs,
            'pembayaran' => $pembayaran
                ? [
                    'metode' => $pembayaran->metodePembayaran->name ?? '-',
                    'tanggal_bayar' => $pembayaran->tanggal_bayar
                        ? Carbon::parse($pembayaran->tanggal_bayar)->format('d/m/Y')
                        : '-',
                    'jenis' => $pembayaran->catatan === Pembayaran::CATATAN_DP ? 'DP' : 'Pelunasan',
                    'jumlah' => (float) $pembayaran->jumlah,
                    'status' => $pembayaran->status,
                    'bukti_url' => $pembayaran->bukti ? asset('storage/' . $pembayaran->bukti) : null,
                ]
                : null,
            'rating' => $this->rating,
            'sudah_dikembalikan' => $this->tanggal_dikembalikan !== null,
            'pembayaran_lunas' => $this->pembayaranLunas(),
            'denda_belum_lunas' => !$this->semuaDendaLunas(),
        ];
    }

    public function semuaDendaLunas(): bool
    {
        return !$this->dendas()
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhereRaw('LOWER(status) != ?', ['lunas']);
            })
            ->exists();
    }


    public function dendas()
    {
        return $this->hasMany(Denda::class, 'rental_id');
    }

    public function kompensasis()
    {
        return $this->hasMany(Kompensasi::class, 'rental_id');
    }

    public function rating()
    {
        return $this->hasOne(Rating::class, 'rental_id');
    }

    public function supirs()
    {
        return $this->belongsToMany(Supir::class, 'rental_supir', 'rental_id', 'supir_id')
            ->withPivot('tarif_perhari', 'sub_total')
            ->withTimestamps();
    }
    
}
