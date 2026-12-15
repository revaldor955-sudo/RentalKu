<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Pembayaran extends Model
{
    public const CATATAN_DP = 'DP (uang muka)';

    protected $fillable = [
        'rental_id',
        'metode_pembayaran_id',
        'tanggal_bayar',
        'jumlah',
        'bukti',
        'status',
        'catatan',
    ];

    protected $casts = [
        'tanggal_bayar' => 'date',
        'jumlah' => 'decimal:2',
    ];

    public function rental()
    {
        return $this->belongsTo(Rental::class);
    }

    public function scopePelunasan($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('catatan')
                ->orWhere('catatan', '!=', self::CATATAN_DP);
        });
    }

    public function metodePembayaran()
    {
        return $this->belongsTo(
            MetodePembayaran::class,
            'metode_pembayaran_id'
        );
    }
}