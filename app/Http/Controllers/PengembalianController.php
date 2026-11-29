<?php

namespace App\Http\Controllers;

use App\Models\Rental;
use Illuminate\Http\Request;

class PengembalianController extends Controller
{
    public function index()
    {
        return view('pengembalian.index', [
            'pageTitle' => 'Pengembalian',
        ]);
    }

    public function detail(Rental $rental)
    {
        return response()->json($rental->detailPayload());
    }

    public function verifikasi(Request $request, Rental $rental)
    {
        if (!in_array($rental->status, ['Disetujui', 'Berjalan'], true)) {
            return response()->json([
                'message' => 'Rental ini tidak dapat ditandai dikembalikan.',
            ], 422);
        }

        $rental->update([
            'tanggal_dikembalikan' => now(),
            'dikembalikan_oleh' => auth()->id(),
        ]);

        return response()->json([
            'message' => 'Mobil ditandai sudah dikembalikan.',
        ]);
    }
}
