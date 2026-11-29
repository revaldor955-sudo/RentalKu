<?php

namespace App\Http\Controllers;

use App\Models\MetodePembayaran;
use App\Models\Pembayaran;
use App\Models\Rental;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PembayaranController extends Controller
{
    public function index()
    {
        return view('admin.pembayaran.index')
            ->with('pageTitle', 'Pembayaran');
    }

    /**
     * Data pembayaran untuk DataTables.
     * Pembayaran yang baru dibuat ditampilkan terlebih dahulu.
     */
    public function data(Request $request)
    {
        $query = Pembayaran::query()
            ->leftJoin(
                'rentals',
                'pembayarans.rental_id',
                '=',
                'rentals.id'
            )
            ->leftJoin(
                'users',
                'rentals.user_id',
                '=',
                'users.id'
            )
            ->leftJoin(
                'mobils',
                'rentals.mobil_id',
                '=',
                'mobils.id'
            )
            ->leftJoin(
                'metode_pembayarans',
                'pembayarans.metode_pembayaran_id',
                '=',
                'metode_pembayarans.id'
            )
            ->select(
                'pembayarans.*',
                'users.name as user_name',
                'mobils.name as mobil_name',
                'metode_pembayarans.name as metode_name'
            );

        // Total semua data pembayaran.
        $recordsTotal = Pembayaran::count();

        // Pencarian.
        $search = $request->input('search.value');

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where(
                    'users.name',
                    'like',
                    "%{$search}%"
                )
                ->orWhere(
                    'mobils.name',
                    'like',
                    "%{$search}%"
                )
                ->orWhere(
                    'metode_pembayarans.name',
                    'like',
                    "%{$search}%"
                )
                ->orWhere(
                    'pembayarans.status',
                    'like',
                    "%{$search}%"
                );
            });
        }

        // Total data setelah pencarian.
        $recordsFiltered = (clone $query)->count(
            'pembayarans.id'
        );

        /*
         * Default selalu berdasarkan pembayaran yang terakhir dibuat.
         * Urutan DataTables dari browser tidak digunakan agar tidak
         * mengalahkan urutan pembayaran terbaru.
         */
        $query->reorder()
            ->orderByDesc('pembayarans.created_at')
            ->orderByDesc('pembayarans.id');

        // Pagination DataTables.
        $start = max(
            0,
            (int) $request->input('start', 0)
        );

        $length = (int) $request->input('length', 10);

        $length = min(max($length, 1), 100);

        $pembayarans = $query
            ->offset($start)
            ->limit($length)
            ->get();

        $data = $pembayarans->map(function ($pembayaran) {
            return [
                'id' => $pembayaran->id,

                'user_name' => $pembayaran->user_name ?? '-',

                'mobil_name' => $pembayaran->mobil_name ?? '-',

                'metode_name' => $pembayaran->metode_name ?? '-',

                'tanggal_bayar' => $pembayaran->tanggal_bayar
                    ? \Illuminate\Support\Carbon::parse(
                        $pembayaran->tanggal_bayar
                    )->format('d/m/Y')
                    : '-',

                'jumlah' => (float) $pembayaran->jumlah,

                'jenis' => $pembayaran->catatan === Pembayaran::CATATAN_DP
                    ? 'DP'
                    : 'Pelunasan',

                'bukti' => $pembayaran->bukti,

                'status' => $pembayaran->status,
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw'),

            'recordsTotal' => $recordsTotal,

            'recordsFiltered' => $recordsFiltered,

            'data' => $data,
        ]);
    }

    /**
     * Detail pembayaran untuk modal popup.
     */
    public function detail(Pembayaran $pembayaran)
    {
        $pembayaran->load([
            'rental.user',
            'rental.mobil.cabang',
            'metodePembayaran',
        ]);

        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'message' => 'Silakan login terlebih dahulu.',
            ], 401);
        }

        if (
            (int) $user->roles_id === 3 &&
            (int) $pembayaran->rental->user_id !== (int) $user->id
        ) {
            return response()->json([
                'message' => 'Anda tidak berhak mengakses pembayaran ini.',
            ], 403);
        }

        $rental = $pembayaran->rental;

        return response()->json([
            'pelanggan' => $rental->user->name ?? '-',
            'email' => $rental->user->email ?? '-',
            'mobil' => $rental->mobil->name ?? '-',
            'plat' => $rental->mobil->plate_number ?? '-',
            'metode' => $pembayaran->metodePembayaran->name ?? '-',
            'tanggal_bayar' => $pembayaran->tanggal_bayar
                ? \Carbon\Carbon::parse($pembayaran->tanggal_bayar)->format('d/m/Y')
                : '-',
            'jumlah' => (float) $pembayaran->jumlah,
            'jenis' => $pembayaran->catatan === Pembayaran::CATATAN_DP
                ? 'DP'
                : 'Pelunasan',
            'status' => $pembayaran->status,
            'bukti_url' => $pembayaran->bukti
                ? asset('storage/' . $pembayaran->bukti)
                : null,

            'rental' => [
                'id' => $rental->id,
                'status' => $rental->status,
                'tanggal_mulai' => $rental->tanggal_mulai
                    ? \Carbon\Carbon::parse($rental->tanggal_mulai)->format('d/m/Y')
                    : '-',
                'tanggal_selesai' => $rental->tanggal_selesai
                    ? \Carbon\Carbon::parse($rental->tanggal_selesai)->format('d/m/Y')
                    : '-',
                'jumlah_hari' => (int) ($rental->jumlah_hari ?? 0),
                'harga_perhari' => (float) ($rental->harga_perhari ?? 0),
                'cabang' => $rental->mobil->cabang->name ?? '-',
                'subtotal' => (float) ($rental->subtotal ?? 0),
                'deposit' => (float) ($rental->deposit ?? 0),
                'diskon' => (float) ($rental->diskon ?? 0),
                'total_harga' => (float) ($rental->total_harga ?? 0),
            ],
        ]);
    }

    /**
     * Mengambil metode pembayaran milik cabang.
     * Jika cabang belum memiliki metode, gunakan metode pusat.
     */
    private function metodeUntukCabang($cabangId)
    {
        $milikCabang = MetodePembayaran::where(
            'cabang_id',
            $cabangId
        )
            ->orderBy('name')
            ->get();

        if ($milikCabang->isNotEmpty()) {
            return $milikCabang;
        }

        return MetodePembayaran::whereNull('cabang_id')
            ->orderBy('name')
            ->get();
    }

    /**
     * Halaman pembayaran customer.
     */
    public function create(Rental $rental)
    {
        if ($rental->user_id !== Auth::id()) {
            abort(403);
        }

        if (!in_array($rental->status, ['Disetujui', 'Berjalan'], true)) {
            return redirect()
                ->route('customer.dashboard')
                ->with('error', 'Pembayaran hanya tersedia untuk rental yang disetujui atau sedang berjalan.');
        }

        $metodePembayarans = $this->metodeUntukCabang(
            $rental->mobil->cabang_id
        );

        return view(
            'customer.pembayaran.create',
            compact('rental', 'metodePembayarans')
        );
    }

    /**
     * Menyimpan pembayaran customer.
     */
    public function paymentRental(Request $request, Rental $rental)
    {
        if ($rental->user_id !== Auth::id()) {
            abort(403);
        }

        // Pembayaran hanya untuk rental yang disetujui atau sedang berjalan.
        if (!in_array($rental->status, ['Disetujui', 'Berjalan'], true)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => 'Pembayaran hanya tersedia untuk rental yang disetujui atau sedang berjalan.',
                ], 422);
            }

            return redirect()
                ->route('customer.dashboard')
                ->with('error', 'Pembayaran hanya tersedia untuk rental yang disetujui atau sedang berjalan.');
        }

        $validated = $request->validate([
            'metode_pembayaran_id' =>
                'required|exists:metode_pembayarans,id',

            'tanggal_bayar' =>
                'required|date|before_or_equal:today',

            'bukti' =>
                'required|image|mimes:jpg,jpeg,png|max:2048',
        ], [
            'metode_pembayaran_id.required' =>
                'Metode pembayaran wajib dipilih.',

            'metode_pembayaran_id.exists' =>
                'Metode pembayaran tidak valid.',

            'tanggal_bayar.required' =>
                'Tanggal pembayaran wajib diisi.',

            'tanggal_bayar.date' =>
                'Tanggal pembayaran tidak valid.',

            'tanggal_bayar.before_or_equal' =>
                'Tanggal pembayaran tidak boleh melebihi hari ini.',

            'bukti.required' =>
                'Bukti pembayaran wajib diupload.',

            'bukti.image' =>
                'File bukti harus berupa gambar.',

            'bukti.mimes' =>
                'Bukti harus berformat JPG, JPEG, atau PNG.',

            'bukti.max' =>
                'Ukuran bukti maksimal 2 MB.',
        ]);

        // Pastikan metode pembayaran sesuai cabang rental.
        $metodeAllowed = $this->metodeUntukCabang(
            $rental->mobil->cabang_id
        )->contains(
            'id',
            (int) $validated['metode_pembayaran_id']
        );

        if (! $metodeAllowed) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' =>
                        'Metode pembayaran tidak tersedia untuk cabang ini.',

                    'errors' => [
                        'metode_pembayaran_id' => [
                            'Metode pembayaran tidak tersedia untuk cabang ini.',
                        ],
                    ],
                ], 422);
            }

            return back()
                ->withErrors([
                    'metode_pembayaran_id' =>
                        'Metode pembayaran tidak tersedia untuk cabang ini.',
                ])
                ->withInput();
        }

        $error = null;

        DB::transaction(function () use (&$error, $request, $rental, $validated) {
            $rentalKunci = Rental::whereKey($rental->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($rentalKunci->status, ['Disetujui', 'Berjalan'], true)) {
                $error = 'Pembayaran hanya tersedia untuk rental yang disetujui atau sedang berjalan.';

                return;
            }

            $adaAktif = $rentalKunci->pembayarans()
                ->pelunasan()
                ->whereIn('status', ['Menunggu', 'Disetujui'])
                ->exists();

            if ($adaAktif) {
                $error = 'Rental ini sudah memiliki pembayaran aktif.';

                return;
            }

            $sisa = $rentalKunci->sisaTagihan();

            if ($sisa <= 0.009) {
                $error = 'Tagihan rental sudah lunas.';

                return;
            }

            $path = $request->file('bukti')->store(
                'bukti_pembayaran',
                'public'
            );

            Pembayaran::create([
                'rental_id' => $rentalKunci->id,
                'metode_pembayaran_id' => $validated['metode_pembayaran_id'],
                'tanggal_bayar' => $validated['tanggal_bayar'],
                'jumlah' => $sisa,
                'bukti' => $path,
                'status' => 'Menunggu',
            ]);
        });

        if ($error) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $error], 422);
            }

            return redirect()
                ->route('customer.dashboard')
                ->with('error', $error);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Bukti pembayaran berhasil dikirim.',
            ]);
        }

        return redirect()
            ->route('customer.dashboard')
            ->with(
                'success',
                'Bukti pembayaran berhasil dikirim.'
            );
    }

    /**
     * Bayar sewa dan seluruh denda belum bayar dalam satu pengiriman.
     * Catatan tetap dibuat terpisah: satu baris pembayaran + satu baris per denda.
     */
    public function paymentAll(Request $request, Rental $rental)
    {
        if ($rental->user_id !== Auth::id()) {
            abort(403);
        }

        if (!in_array($rental->status, ['Disetujui', 'Berjalan'], true)) {
            $message = 'Pembayaran hanya tersedia untuk rental yang disetujui atau sedang berjalan.';

            return $request->wantsJson()
                ? response()->json(['message' => $message], 422)
                : redirect()->route('customer.dashboard')->with('error', $message);
        }

        $validated = $request->validate([
            'metode_pembayaran_id' => 'required|exists:metode_pembayarans,id',
            'tanggal_bayar' => 'required|date|before_or_equal:today',
            'bukti' => 'required|image|mimes:jpg,jpeg,png|max:2048',
        ], [
            'metode_pembayaran_id.required' => 'Metode pembayaran wajib dipilih.',
            'metode_pembayaran_id.exists' => 'Metode pembayaran tidak valid.',
            'tanggal_bayar.required' => 'Tanggal pembayaran wajib diisi.',
            'tanggal_bayar.date' => 'Tanggal pembayaran tidak valid.',
            'tanggal_bayar.before_or_equal' => 'Tanggal pembayaran tidak boleh melebihi hari ini.',
            'bukti.required' => 'Bukti pembayaran wajib diupload.',
            'bukti.image' => 'File bukti harus berupa gambar.',
            'bukti.mimes' => 'Bukti harus berformat JPG, JPEG, atau PNG.',
            'bukti.max' => 'Ukuran bukti maksimal 2 MB.',
        ]);

        $metodeAllowed = $this->metodeUntukCabang($rental->mobil->cabang_id)
            ->contains('id', (int) $validated['metode_pembayaran_id']);

        if (! $metodeAllowed) {
            $message = 'Metode pembayaran tidak tersedia untuk cabang ini.';

            if ($request->wantsJson()) {
                return response()->json([
                    'message' => $message,
                    'errors' => ['metode_pembayaran_id' => [$message]],
                ], 422);
            }

            return back()->withErrors(['metode_pembayaran_id' => $message])->withInput();
        }

        $error = null;

        DB::transaction(function () use (&$error, $request, $rental, $validated) {
            $rentalKunci = Rental::whereKey($rental->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($rentalKunci->status, ['Disetujui', 'Berjalan'], true)) {
                $error = 'Pembayaran hanya tersedia untuk rental yang disetujui atau sedang berjalan.';

                return;
            }

            $adaAktif = $rentalKunci->pembayarans()
                ->pelunasan()
                ->whereIn('status', ['Menunggu', 'Disetujui'])
                ->exists();

            if ($adaAktif) {
                $error = 'Rental ini sudah memiliki pembayaran aktif.';

                return;
            }

            $dendas = $rentalKunci->dendas()
                ->whereRaw("LOWER(COALESCE(status, 'belum bayar')) = 'belum bayar'")
                ->get();

            if ($dendas->isEmpty()) {
                $error = 'Tidak ada denda yang perlu dibayar.';

                return;
            }

            $sisa = $rentalKunci->sisaTagihan();

            if ($sisa <= 0.009) {
                $error = 'Tagihan rental sudah lunas.';

                return;
            }

            $buktiSewa = $request->file('bukti')->store('bukti_pembayaran', 'public');
            $buktiDenda = $request->file('bukti')->store('bukti_denda', 'public');

            Pembayaran::create([
                'rental_id' => $rentalKunci->id,
                'metode_pembayaran_id' => $validated['metode_pembayaran_id'],
                'tanggal_bayar' => $validated['tanggal_bayar'],
                'jumlah' => $sisa,
                'bukti' => $buktiSewa,
                'status' => 'Menunggu',
            ]);

            foreach ($dendas as $denda) {
                $denda->update([
                    'bukti_bayar' => $buktiDenda,
                    'tanggal_bayar' => $validated['tanggal_bayar'],
                    'status' => 'menunggu verifikasi',
                ]);
            }
        });

        if ($error) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $error], 422);
            }

            return redirect()
                ->route('customer.dashboard')
                ->with('error', $error);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Bukti pembayaran sewa dan denda berhasil dikirim.',
            ]);
        }

        return redirect()->route('customer.dashboard')
            ->with('success', 'Bukti pembayaran sewa dan denda berhasil dikirim.');
    }

    /**
     * Memperbarui status pembayaran.
     */
    public function updateStatus(
        Request $request,
        Pembayaran $pembayaran
    ) {
        // Customer tidak boleh mengubah status pembayaran.
        if (auth()->user()->roles_id === 3) {
            abort(
                403,
                'Anda tidak memiliki akses untuk mengubah status pembayaran.'
            );
        }

        $validated = $request->validate([
            'status' => 'required|in:Disetujui,Ditolak',
        ]);

        $error = null;

        DB::transaction(function () use (&$error, $pembayaran, $validated) {
            $bayar = Pembayaran::whereKey($pembayaran->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($bayar->status !== 'Menunggu') {
                $error = 'Pembayaran yang sudah diputuskan tidak dapat diubah lagi.';

                return;
            }

            if ($validated['status'] === 'Disetujui') {
                $rental = Rental::whereKey($bayar->rental_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $sisa = $rental->sisaTagihan();

                if ($sisa <= 0.009 || abs((float) $bayar->jumlah - $sisa) > 0.009) {
                    $error = 'Jumlah pembayaran harus sama dengan sisa tagihan.';

                    return;
                }
            }

            $bayar->update([
                'status' => $validated['status'],
            ]);
        });

        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json([
            'message' =>
                'Status pembayaran berhasil diperbarui menjadi '
                . $validated['status'] . '.',
        ]);
    }
}
