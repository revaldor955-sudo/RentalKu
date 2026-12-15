<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MetodePembayaran extends Model
{
    protected $fillable = [
        'name',
        'nomor_akun',
        'cabang_id',
        'atas_nama',
    ];

    public static function untukCabang($cabangId)
    {
        $milikCabang = static::where('cabang_id', $cabangId)
            ->orderBy('name')
            ->get();

        return $milikCabang->isNotEmpty()
            ? $milikCabang
            : static::whereNull('cabang_id')->orderBy('name')->get();
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id');
    }

    public function pembayaran()
    {
        return $this->hasMany(Pembayaran::class, 'metode_pembayaran_id');
    }
}
