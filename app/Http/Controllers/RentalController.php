<?php

namespace App\Http\Controllers;

use App\Models\Mobil;
use App\Models\MetodePembayaran;
use App\Models\Pembayaran;
use App\Models\Rental;
use App\Models\Supir;
use App\Models\Kupon;
use Carbon\Carbon;
use App\Support\DendaKeterlambatan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RentalController extends Controller
{
    /**
     * Simpan pengajuan rental customer
     */
    public function store(Request $request, Mobil $mobil)
    {
        if (!auth()->check()) {
            if ($request->expectsJson()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Silakan login terlebih dahulu.',
                    ],
                    401,
                );
            }

            return redirect()->route('login')->with('error', 'Silakan login terlebih dahulu.');
        }

        if ($mobil->status !== 'Tersedia') {
            return $this->errorResponse($request, 'Mobil sedang tidak tersedia.');
        }

        $validated = $request->validate(
            [
                'tanggal_mulai' => ['required', 'date', 'after_or_equal:today'],
                'tanggal_selesai' => ['required', 'date', 'after:tanggal_mulai'],
                'jam_ambil' => ['required', 'date_format:H:i'],
                'jam_kembali' => ['required', 'date_format:H:i'],
                'supir_id' => ['nullable', 'exists:supirs,id'],
                'kode_promo' => ['nullable', 'string', 'max:50'],
                'catatan' => ['nullable', 'string', 'max:500'],
            ],
            [
                'tanggal_mulai.required' => 'Tanggal mulai wajib diisi.',
                'tanggal_mulai.after_or_equal' => 'Tanggal mulai tidak boleh sebelum hari ini.',
                'tanggal_selesai.required' => 'Tanggal selesai wajib diisi.',
                'tanggal_selesai.after' => 'Tanggal selesai harus setelah tanggal mulai.',
                'jam_ambil.required' => 'Jam ambil wajib diisi.',
                'jam_ambil.date_format' => 'Format jam ambil tidak valid.',
                'jam_kembali.required' => 'Jam kembali wajib diisi.',
                'jam_kembali.date_format' => 'Format jam kembali tidak valid.',
                'supir_id.exists' => 'Supir yang dipilih tidak tersedia.',
                'catatan.max' => 'Catatan maksimal 500 karakter.',
            ],
        );

        $tanggalMulai = Carbon::parse($validated['tanggal_mulai']);

        $tanggalSelesai = Carbon::parse($validated['tanggal_selesai']);

        $jumlahHari = $tanggalMulai->diffInDays($tanggalSelesai);

        $rentalBertabrakan = Rental::where('mobil_id', $mobil->id)
            ->whereIn('status', ['Menunggu', 'Disetujui', 'Berjalan'])
            ->where(function ($query) use ($tanggalMulai, $tanggalSelesai) {
                $query->whereDate('tanggal_mulai', '<', $tanggalSelesai)->whereDate('tanggal_selesai', '>', $tanggalMulai);
            })
            ->exists();

        if ($rentalBertabrakan) {
            return $this->errorResponse($request, 'Mobil sudah memiliki jadwal rental pada tanggal tersebut.');
        }

        /*
        |--------------------------------------------------------------------------
        | Mengambil dan mengecek supir
        |--------------------------------------------------------------------------
        */

        $supir = null;

        if (!empty($validated['supir_id'])) {
            $supir = Supir::findOrFail($validated['supir_id']);

            if (strtolower($supir->status) !== 'tersedia') {
                return $this->errorResponse($request, 'Supir yang dipilih sedang tidak tersedia.');
            }

            $supirBertabrakan = Rental::whereHas('supirs', function ($query) use ($supir) {
                $query->where('supirs.id', $supir->id);
            })
                ->whereIn('rentals.status', ['Menunggu', 'Disetujui', 'Berjalan'])
                ->where(function ($query) use ($tanggalMulai, $tanggalSelesai) {
                    $query->whereDate('tanggal_mulai', '<', $tanggalSelesai)->whereDate('tanggal_selesai', '>', $tanggalMulai);
                })
                ->exists();

            if ($supirBertabrakan) {
                return $this->errorResponse($request, 'Supir sudah memiliki jadwal rental pada tanggal tersebut.');
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Validasi stok mobil per tipe
        |--------------------------------------------------------------------------
        */

        $totalMobilSameType = Mobil::where('tipe_mobil_id', $mobil->tipe_mobil_id)->count();

        $rentalsSameTypeConflict = Rental::whereHas('mobil', function ($q) use ($mobil) {
            $q->where('tipe_mobil_id', $mobil->tipe_mobil_id);
        })
            ->whereIn('status', ['Menunggu', 'Disetujui', 'Berjalan'])
            ->where(function ($query) use ($tanggalMulai, $tanggalSelesai) {
                $query->whereDate('tanggal_mulai', '<', $tanggalSelesai)->whereDate('tanggal_selesai', '>', $tanggalMulai);
            })
            ->count();

        if ($rentalsSameTypeConflict >= $totalMobilSameType) {
            return $this->errorResponse($request, 'Semua mobil tipe "' . ($mobil->tipe_mobil->name ?? $mobil->name) . '" sedang disewa.');
        }

        $hargaPerhari = (float) $mobil->harga_perhari;

        $deposit = (float) ($mobil->deposit ?? 0);

        $subtotalMobil = $jumlahHari * $hargaPerhari;

        $subtotalSupir = 0;

        if ($supir) {
            $subtotalSupir = $jumlahHari * (float) $supir->tarif_perhari;
        }

        $subtotalSewa = $subtotalMobil + $subtotalSupir;

        $kodePromo = !empty($validated['kode_promo']) ? strtoupper(trim($validated['kode_promo'])) : null;

        $diskon = 0;
        $kupon = null;

        /*
        |--------------------------------------------------------------------------
        | Validasi dan perhitungan promo
        |--------------------------------------------------------------------------
        */

        if ($kodePromo) {
            $promoResult = $this->calculatePromo($kodePromo, $subtotalSewa);

            if (!$promoResult['success']) {
                if ($request->expectsJson()) {
                    return response()->json(
                        [
                            'success' => false,
                            'message' => $promoResult['message'],
                            'errors' => ['kode_promo' => [$promoResult['message']]],
                        ],
                        422,
                    );
                }

                return back()
                    ->withErrors(['kode_promo' => $promoResult['message']])
                    ->withInput();
            }

            $kupon = $promoResult['kupon'];
            $diskon = $promoResult['diskon'];
        }

        $tagihan = $this->hitungTagihan($subtotalMobil, $subtotalSupir, $diskon, $deposit);

        if ($error = $this->guardPembayaran($tagihan)) {
            return $this->errorResponse($request, $error);
        }

        $dp = $tagihan['dp'];
        $totalHarga = $tagihan['biaya_rental'];

        /*
        |--------------------------------------------------------------------------
        | Simpan rental dan promo
        |--------------------------------------------------------------------------
        */

        $metodeDp = MetodePembayaran::whereNull('cabang_id')
            ->orderBy('id')
            ->first() ?? MetodePembayaran::orderBy('id')->first();

        $rental = DB::transaction(function () use ($validated, $mobil, $tanggalMulai, $tanggalSelesai, $jumlahHari, $hargaPerhari, $dp, $subtotalMobil, $subtotalSupir, $totalHarga, $diskon, $kodePromo, $supir, $kupon, $metodeDp) {
            $rental = Rental::create([
                'user_id' => auth()->id(),
                'mobil_id' => $mobil->id,
                'tanggal_mulai' => $tanggalMulai->format('Y-m-d'),
                'tanggal_selesai' => $tanggalSelesai->format('Y-m-d'),
                'jam_ambil' => $validated['jam_ambil'],
                'jam_kembali' => $validated['jam_kembali'],
                'jumlah_hari' => $jumlahHari,
                'harga_perhari' => $hargaPerhari,
                'subtotal' => $subtotalMobil,
                'deposit' => $dp,
                'kode_promo' => $kodePromo,
                'diskon' => $diskon,
                'total_harga' => $totalHarga,
                'status' => 'Menunggu',
                'catatan' => $validated['catatan'] ?? null,
            ]);

            if ($dp > 0 && $metodeDp) {
                Pembayaran::create([
                    'rental_id' => $rental->id,
                    'metode_pembayaran_id' => $metodeDp->id,
                    'tanggal_bayar' => now()->toDateString(),
                    'jumlah' => $dp,
                    'bukti' => null,
                    'status' => 'Disetujui',
                    'catatan' => Pembayaran::CATATAN_DP,
                ]);
            }

            if ($supir) {
                $rental->supirs()->attach($supir->id, [
                    'tarif_perhari' => $supir->tarif_perhari,
                    'sub_total' => $subtotalSupir,
                ]);
            }

            if ($kupon) {
                $kuponLock = Kupon::where('id', $kupon->id)->lockForUpdate()->first();

                if ($kuponLock) {
                    $kuponLock->increment('terpakai');
                }
            }

            return $rental;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Pengajuan sewa mobil berhasil dibuat.',
                'rental_id' => $rental->id,
            ]);
        }

        return redirect()->route('customer.dashboard')->with('success', 'Pengajuan sewa mobil berhasil dibuat.');
    }

    /**
     * Periksa kode promo untuk validasi inline pada form sewa.
     * Minimal pembelian tidak dicek di sini karena subtotal belum diketahui.
     */
    public function checkPromo(Request $request)
    {
        $validated = $request->validate(
            [
                'kode_promo' => ['required', 'string', 'max:50'],
            ],
            [
                'kode_promo.required' => 'Kode Promo Tidak Valid.',
                'kode_promo.max' => 'Kode Promo Tidak Valid.',
            ],
        );

        $kodePromo = strtoupper(trim($validated['kode_promo']));

        $kupon = Kupon::whereRaw('UPPER(code) = ?', [$kodePromo])->first();

        if (!$kupon) {
            return $this->promoErrorResponse('Kode Promo Tidak Valid.');
        }

        $sekarang = Carbon::now();

        if ($kupon->active_at && $sekarang->lt($kupon->active_at)) {
            return $this->promoErrorResponse('Kode promo belum aktif.');
        }

        if ($kupon->expired_at && $sekarang->gt($kupon->expired_at)) {
            return $this->promoErrorResponse('Kode promo sudah kedaluwarsa.');
        }

        if ($kupon->kuota !== null && $kupon->terpakai >= $kupon->kuota) {
            return $this->promoErrorResponse('Kuota promo sudah habis.');
        }

        return response()->json([
            'success' => true,
            'message' => 'Kode promo tersedia.',
        ]);
    }

    /**
     * Menampilkan halaman checkout rental
     */
    public function checkout(Request $request, Mobil $mobil)
    {
        $isAjax = $request->ajax() || $request->expectsJson();

        $validator = Validator::make(
            $request->all(),
            [
                'tanggal_mulai' => ['required', 'date', 'after_or_equal:today'],
                'tanggal_selesai' => ['required', 'date', 'after:tanggal_mulai'],
                'jam_ambil' => ['required', 'date_format:H:i'],
                'jam_kembali' => ['required', 'date_format:H:i'],
                'supir_id' => ['nullable', 'exists:supirs,id'],
                'kode_promo' => ['nullable', 'string', 'max:50'],
                'catatan' => ['nullable', 'string', 'max:500'],
            ],
            [
                'tanggal_mulai.required' => 'Tanggal mulai wajib diisi.',
                'tanggal_mulai.after_or_equal' => 'Tanggal mulai tidak boleh sebelum hari ini.',
                'tanggal_selesai.required' => 'Tanggal selesai wajib diisi.',
                'tanggal_selesai.after' => 'Tanggal selesai harus setelah tanggal mulai.',
                'jam_ambil.required' => 'Jam ambil wajib diisi.',
                'jam_ambil.date_format' => 'Format jam ambil tidak valid.',
                'jam_kembali.required' => 'Jam kembali wajib diisi.',
                'jam_kembali.date_format' => 'Format jam kembali tidak valid.',
                'supir_id.exists' => 'Supir yang dipilih tidak tersedia.',
                'catatan.max' => 'Catatan maksimal 500 karakter.',
            ],
        );

        if ($validator->fails()) {
            if ($isAjax) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Data checkout belum valid.',
                        'errors' => $validator->errors(),
                    ],
                    422,
                );
            }

            return back()->withErrors($validator)->withInput();
        }

        $validated = $validator->validated();

        $tanggalMulai = Carbon::parse($validated['tanggal_mulai']);

        $tanggalSelesai = Carbon::parse($validated['tanggal_selesai']);

        $jumlahHari = $tanggalMulai->diffInDays($tanggalSelesai);

        $supir = null;

        if (!empty($validated['supir_id'])) {
            $supir = Supir::findOrFail($validated['supir_id']);

            if (strtolower($supir->status) !== 'tersedia') {
                if ($isAjax) {
                    return response()->json(
                        [
                            'success' => false,
                            'message' => 'Supir sedang tidak tersedia.',
                        ],
                        422,
                    );
                }

                return back()->with('error', 'Supir sedang tidak tersedia.');
            }
        }

        $hargaPerhari = (float) $mobil->harga_perhari;

        $deposit = (float) ($mobil->deposit ?? 0);

        $subtotalMobil = $jumlahHari * $hargaPerhari;

        $subtotalSupir = $supir ? $jumlahHari * (float) $supir->tarif_perhari : 0;

        $subtotalSewa = $subtotalMobil + $subtotalSupir;

        $kodePromo = !empty($validated['kode_promo']) ? strtoupper(trim($validated['kode_promo'])) : null;

        $diskon = 0;

        if ($kodePromo) {
            $promoResult = $this->calculatePromo($kodePromo, $subtotalSewa);

            if (!$promoResult['success']) {
                if ($isAjax) {
                    return response()->json(
                        [
                            'success' => false,
                            'message' => $promoResult['message'],
                        ],
                        422,
                    );
                }

                return back()->with('error', $promoResult['message'])->withInput();
            }

            $diskon = $promoResult['diskon'];
        }

        $tagihan = $this->hitungTagihan($subtotalMobil, $subtotalSupir, $diskon, $deposit);

        if ($error = $this->guardPembayaran($tagihan)) {
            return $isAjax
                ? response()->json(['success' => false, 'message' => $error, 'tagihan' => $tagihan], 422)
                : back()->with('error', $error)->withInput();
        }

        session([
            'checkout_rental' => [
                'mobil_id' => $mobil->id,
                'tanggal_mulai' => $validated['tanggal_mulai'],
                'tanggal_selesai' => $validated['tanggal_selesai'],
                'jam_ambil' => $validated['jam_ambil'],
                'jam_kembali' => $validated['jam_kembali'],
                'jumlah_hari' => $jumlahHari,
                'supir_id' => $validated['supir_id'] ?? null,
                'kode_promo' => $kodePromo,
                'catatan' => $validated['catatan'] ?? null,
                'harga_perhari' => $hargaPerhari,
                'subtotal_mobil' => $subtotalMobil,
                'subtotal_supir' => $subtotalSupir,
                'deposit' => $tagihan['dp'],
                'diskon' => $diskon,
                'total_harga' => $tagihan['biaya_rental'],
                'wajib_bayar_sekarang' => $tagihan['wajib_bayar_sekarang'],
                'sisa_setelah_dp' => $tagihan['sisa_setelah_dp'],
            ],
        ]);

        $checkoutUrl = route('rentals.checkout.show', ['mobil' => $mobil]);
        if ($isAjax) {
            $supirData = null;
            if ($supir) {
                $supirData = [
                    'id' => $supir->id,
                    'nama' => $supir->nama,
                    'tarif_perhari' => $supir->tarif_perhari,
                ];
            }

            $html = view('customer.partials.checkout-summary', [
                'mobil' => $mobil,
                'supir' => $supir,
                'jumlahHari' => $jumlahHari,
                'subtotalMobil' => $subtotalMobil,
                'subtotalSupir' => $subtotalSupir,
                'diskon' => $diskon,
                'biayaRental' => $tagihan['biaya_rental'],
                'dp' => $tagihan['dp'],
                'wajibBayar' => $tagihan['wajib_bayar_sekarang'],
                'sisaSetelahDp' => $tagihan['sisa_setelah_dp'],
                    'checkout' => [
                        'tanggal_mulai' => $validated['tanggal_mulai'],
                        'tanggal_selesai' => $validated['tanggal_selesai'],
                        'jam_ambil' => $validated['jam_ambil'],
                        'jam_kembali' => $validated['jam_kembali'],
                        'supir_id' => $validated['supir_id'] ?? null,
                    'kode_promo' => $validated['kode_promo'] ?? '',
                    'catatan' => $validated['catatan'] ?? '',
                ],
            ])->render();

            return response()->json([
                'success' => true,
                'message' => 'Data checkout berhasil disiapkan.',
                'html' => $html,
                'diskon' => $diskon,
                'tagihan' => $tagihan,
            ]);
        }

        return redirect()->route('rentals.checkout.show', ['mobil' => $mobil]);
    }

    /**
     * Menampilkan halaman checkout rental
     */
    public function showCheckout(Mobil $mobil)
    {
        $checkout = session('checkout_rental');

        if (!$checkout) {
            return redirect()->route('customer.dashboard')->with('error', 'Data checkout tidak ditemukan. Silakan ulangi proses booking.');
        }

        if ((int) ($checkout['mobil_id'] ?? 0) !== (int) $mobil->id) {
            return redirect()->route('home')->with('error', 'Data checkout tidak sesuai dengan mobil.');
        }

        $checkout['jam_ambil'] = $checkout['jam_ambil'] ?? '09:00';
        $checkout['jam_kembali'] = $checkout['jam_kembali'] ?? '17:00';

        $supir = null;

        if (!empty($checkout['supir_id'])) {
            $supir = Supir::find($checkout['supir_id']);
        }

        $cabang = $mobil->cabang;

        $tagihan = $this->hitungTagihan(
            (float) ($checkout['subtotal_mobil'] ?? 0),
            (float) ($checkout['subtotal_supir'] ?? 0),
            (float) ($checkout['diskon'] ?? 0),
            (float) ($checkout['deposit'] ?? 0),
        );

        session([
            'checkout_rental' => array_merge($checkout, [
                'deposit' => $tagihan['dp'],
                'total_harga' => $tagihan['biaya_rental'],
                'wajib_bayar_sekarang' => $tagihan['wajib_bayar_sekarang'],
                'sisa_setelah_dp' => $tagihan['sisa_setelah_dp'],
            ]),
        ]);

        return view('customer.checkout', [
            'mobil' => $mobil,
            'checkout' => session('checkout_rental'),
            'supir' => $supir,
            'cabang' => $cabang,
            'jumlahHari' => $checkout['jumlah_hari'] ?? 0,
            'subtotalMobil' => $checkout['subtotal_mobil'] ?? 0,
            'subtotalSupir' => $checkout['subtotal_supir'] ?? 0,
            'dp' => $tagihan['dp'],
            'diskon' => $checkout['diskon'] ?? 0,
            'biayaRental' => $tagihan['biaya_rental'],
            'wajibBayar' => $tagihan['wajib_bayar_sekarang'],
            'sisaSetelahDp' => $tagihan['sisa_setelah_dp'],
        ]);
    }

    /**
     * Konfirmasi checkout dan simpan rental
     */
    /**
     * Konfirmasi checkout dan simpan rental
     */
    public function confirmCheckout(Request $request, Mobil $mobil)
    {
        if (!auth()->check()) {
            return redirect()->route('login')->with('error', 'Silakan login terlebih dahulu.');
        }

        $checkout = session('checkout_rental');

        if (!$checkout) {
            return redirect()->route('customer.dashboard')->with('error', 'Data checkout tidak ditemukan. Silakan ulangi proses booking.');
        }

        if ((int) ($checkout['mobil_id'] ?? 0) !== (int) $mobil->id) {
            session()->forget('checkout_rental');

            return redirect()->route('customer.dashboard')->with('error', 'Data checkout tidak sesuai dengan mobil.');
        }

        $request->merge([
            'tanggal_mulai' => $checkout['tanggal_mulai'],
            'tanggal_selesai' => $checkout['tanggal_selesai'],
            'jam_ambil' => $checkout['jam_ambil'] ?? '09:00',
            'jam_kembali' => $checkout['jam_kembali'] ?? '17:00',
            'supir_id' => $checkout['supir_id'] ?? null,
            'kode_promo' => $request->input('kode_promo', $checkout['kode_promo'] ?? null),
            'catatan' => $checkout['catatan'] ?? null,
        ]);

        $response = $this->store($request, $mobil);

        // Hapus session checkout hanya kalau rental benar-benar tersimpan.
        $berhasil = $response instanceof \Illuminate\Http\JsonResponse ? $response->getData(true)['success'] ?? false : session()->has('success');

        if ($berhasil) {
            session()->forget('checkout_rental');
        }

        return $response;
    }

    /**
     * Menampilkan halaman rental admin/staff
     */
    public function index()
    {
        return view('admin.rentals.index')->with('pageTitle', 'Transaksi Rental');
    }

    /**
     * DataTables rental
     */

    /**
     * DataTables rental
     * Data rental terbaru ditampilkan paling atas secara default.
     */

    /**
     * DataTables rental
     * Data rental terbaru selalu ditampilkan paling atas.
     */
    public function data(Request $request)
    {
        $query = Rental::with('supirs')
            ->leftJoin('users', 'rentals.user_id', '=', 'users.id')
            ->leftJoin('mobils', 'rentals.mobil_id', '=', 'mobils.id')
            ->select('rentals.*', 'users.name as user_name', 'users.email as user_email', 'mobils.name as mobil_name', 'mobils.plate_number as mobil_plate');

        /*
    |--------------------------------------------------------------------------
    | Filter status
    |--------------------------------------------------------------------------
    */
        $statusFilter = array_values(array_filter(array_map('trim', explode(',', (string) $request->input('status')))));
        if ($statusFilter !== []) {
            $query->whereIn('rentals.status', $statusFilter);
        }

        /*
    |--------------------------------------------------------------------------
    | Total data sebelum pencarian
    |--------------------------------------------------------------------------
    */
        $recordsTotal = Rental::when($statusFilter !== [], fn($q) => $q->whereIn('status', $statusFilter))->count();

        /*
    |--------------------------------------------------------------------------
    | Pencarian DataTables
    |--------------------------------------------------------------------------
    */
        $search = trim((string) $request->input('search.value', ''));

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('users.name', 'like', "%{$search}%")
                    ->orWhere('users.email', 'like', "%{$search}%")
                    ->orWhere('mobils.name', 'like', "%{$search}%")
                    ->orWhere('mobils.plate_number', 'like', "%{$search}%")
                    ->orWhere('rentals.status', 'like', "%{$search}%");
            });
        }

        /*
    |--------------------------------------------------------------------------
    | Jumlah data setelah pencarian
    |--------------------------------------------------------------------------
    */
        $recordsFiltered = (clone $query)->count('rentals.id');

        /*
    |--------------------------------------------------------------------------
    | Urutan data terbaru
    |--------------------------------------------------------------------------
    |
    | ID terbesar menjadi prioritas utama karena setiap rental
    | baru mendapatkan ID baru.
    |
    | created_at digunakan sebagai urutan tambahan.
    */
        $query->orderByDesc('rentals.id')->orderByDesc('rentals.created_at');

        /*
    |--------------------------------------------------------------------------
    | Pagination DataTables
    |--------------------------------------------------------------------------
    */
        $start = max(0, (int) $request->input('start', 0));

        $length = (int) $request->input('length', 10);

        if ($length === -1) {
            $length = 500;
        }

        $length = max(1, min($length, 500));

        $rentals = $query->offset($start)->limit($length)->get();

        /*
    |--------------------------------------------------------------------------
    | Format respons JSON
    |--------------------------------------------------------------------------
    */
        $data = $rentals->map(function ($rental) {
            return [
                'id' => $rental->id,

                'user_name' => $rental->user_name ?? '-',

                'user_email' => $rental->user_email ?? '-',

                'mobil_name' => $rental->mobil_name ?? '-',

                'mobil_plate' => $rental->mobil_plate ?? '-',

                'tanggal_mulai' => $rental->tanggal_mulai ? Carbon::parse($rental->tanggal_mulai)->format('d/m/Y') : '-',

                'tanggal_selesai' => $rental->tanggal_selesai ? Carbon::parse($rental->tanggal_selesai)->format('d/m/Y') : '-',

                'jam_ambil' => $rental->jam_ambil ?: '-',

                'jam_kembali' => $rental->jam_kembali ?: '-',

                'jumlah_hari' => $rental->jumlah_hari,

                'total_harga' => $rental->rincianBiaya()['biaya_rental'],

                'status' => $rental->status,

                'sudah_dikembalikan' => $rental->tanggal_dikembalikan !== null,
            ];
        });

        return response()->json([
            'draw' => (int) $request->input('draw', 0),

            'recordsTotal' => $recordsTotal,

            'recordsFiltered' => $recordsFiltered,

            'data' => $data,
        ]);
    }

    /**
     * Detail rental untuk AJAX
     */

    /**
     * Menampilkan detail lengkap rental untuk modal Management Rental.
     */
    public function detail(Rental $rental)
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json(
                [
                    'message' => 'Silakan login terlebih dahulu.',
                ],
                401,
            );
        }

        // Customer hanya boleh melihat rental miliknya sendiri.
        if ((int) $user->roles_id === 3 && (int) $rental->user_id !== (int) $user->id) {
            return response()->json(
                [
                    'message' => 'Anda tidak berhak mengakses data rental ini.',
                ],
                403,
            );
        }

        return response()->json($rental->detailPayload());
    }

    /**
     * Update status rental
     */
    public function updateStatus(Request $request, Rental $rental)
    {
        $request->validate([
            'status' => ['required', 'in:Disetujui,Ditolak,Berjalan,Selesai'],
        ]);

        $status = $request->status;

        // Transisi legal mengikuti tombol di UI: Menunggu -> Disetujui/Ditolak,
        // Disetujui -> Selesai. Status final tidak bisa diubah lagi.
        $transisi = [
            'Menunggu' => ['Disetujui', 'Ditolak'],
            'Disetujui' => ['Berjalan', 'Selesai'],
            'Berjalan' => ['Selesai'],
        ];

        if ($rental->status !== $status && !in_array($status, $transisi[$rental->status] ?? [], true)) {
            return response()->json(
                [
                    'message' => 'Status rental tidak dapat diubah dari ' . $rental->status . ' ke ' . $status . '.',
                ],
                422,
            );
        }

        if ($rental->status === $status) {
            return response()->json([
                'message' => 'Status rental sudah ' . $status . '.',
            ]);
        }

        if ($status === 'Disetujui') {
            if ($rental->mobil && $rental->mobil->status !== 'Tersedia') {
                return response()->json(
                    [
                        'message' => 'Mobil sedang tidak tersedia.',
                    ],
                    422,
                );
            }

            DB::transaction(function () use ($rental) {
                $rental->update([
                    'status' => 'Disetujui',
                ]);

                if ($rental->mobil) {
                    $rental->mobil->update([
                        'status' => 'Disewa',
                    ]);
                }
            });

            return response()->json([
                'message' => 'Rental berhasil disetujui.',
            ]);
        }

        if ($status === 'Ditolak') {
            DB::transaction(function () use ($rental) {
                $rental->update(['status' => 'Ditolak']);

                // Kembalikan kuota kupon yang sempat terpakai.
                if ($rental->kode_promo) {
                    Kupon::whereRaw('UPPER(code) = ?', [strtoupper($rental->kode_promo)])
                        ->where('terpakai', '>', 0)
                        ->decrement('terpakai');
                }
            });

            return response()->json([
                'message' => 'Pengajuan rental berhasil ditolak.',
            ]);
        }

        if ($status === 'Berjalan') {
            $rental->update([
                'status' => 'Berjalan',
            ]);

            return response()->json([
                'message' => 'Rental sekarang berstatus berjalan.',
            ]);
        }

        if ($status === 'Selesai') {
            // Denda keterlambatan dibuat lebih dulu supaya tagihannya tersedia
            // untuk dibayar; barisnya tetap tersimpan walau gate belum lolos.
            $dendaKeterlambatan = DendaKeterlambatan::sync($rental);

            $halangan = [];

            if (!$rental->tanggal_dikembalikan) {
                $halangan[] = 'Mobil belum ditandai dikembalikan oleh Staff.';
            }

            if (!$rental->pembayaranLunas()) {
                $halangan[] = 'Biaya rental belum lunas.';
            }

            if (!$rental->semuaDendaLunas()) {
                $halangan[] = 'Masih ada denda yang belum lunas.';
            }

            if ($halangan) {
                $message = implode(' ', $halangan);

                if (in_array($dendaKeterlambatan, ['dibuat', 'diperbarui'])) {
                    $message .= ' Denda keterlambatan otomatis tercatat.';
                }

                return response()->json(['message' => $message], 422);
            }

            DB::transaction(function () use ($rental) {
                $rental->update([
                    'status' => 'Selesai',
                ]);

                if ($rental->mobil) {
                    $rental->mobil->update([
                        'status' => 'Tersedia',
                    ]);
                }
            });

            $message = 'Rental berhasil diselesaikan.';
            if (in_array($dendaKeterlambatan, ['dibuat', 'diperbarui'])) {
                $message .= ' Denda Keterlambatan otomatis tercatat.';
            }
            return response()->json([
                'message' => $message,
            ]);
        }
    }

    /**
     * Pisahkan biaya rental dari uang muka.
     */
    private function hitungTagihan(float $subtotalMobil, float $subtotalSupir, float $diskon, float $deposit): array
    {
        return Rental::hitungRincian($subtotalMobil, $subtotalSupir, $diskon, $deposit);
    }

    private function guardPembayaran(array $tagihan): ?string
    {
        if ($tagihan['biaya_rental'] <= 0) {
            return 'Total biaya rental menjadi Rp 0 setelah diskon. Promo tidak dapat diterapkan.';
        }

        if ($tagihan['wajib_bayar_sekarang'] <= 0) {
            return 'Uang muka tidak tersedia. Silakan hubungi admin.';
        }

        return null;
    }

    /**
     * Validasi dan hitung promo
     */
    private function calculatePromo(string $kodePromo, float $subtotalSewa): array
    {
        $kupon = Kupon::whereRaw('UPPER(code) = ?', [$kodePromo])->first();

        if (!$kupon) {
            return [
                'success' => false,
                'message' => 'Kode Promo Tidak Valid.',
            ];
        }

        $sekarang = Carbon::now();

        if ($kupon->active_at && $sekarang->lt($kupon->active_at)) {
            return [
                'success' => false,
                'message' => 'Kode promo belum aktif.',
            ];
        }

        if ($kupon->expired_at && $sekarang->gt($kupon->expired_at)) {
            return [
                'success' => false,
                'message' => 'Kode promo sudah kedaluwarsa.',
            ];
        }

        if ($kupon->kuota !== null && $kupon->terpakai >= $kupon->kuota) {
            return [
                'success' => false,
                'message' => 'Kuota promo sudah habis.',
            ];
        }

        if ($subtotalSewa < (float) $kupon->minimal_pembelian) {
            return [
                'success' => false,
                'message' => 'Minimal pembelian ' . $kodePromo . ' adalah Rp '
                    . number_format((float) $kupon->minimal_pembelian, 0, ',', '.') . '.',
            ];
        }

        if ($kupon->jenis === 'persen') {
            $persentase = min(100, max(0, (float) $kupon->value));

            $diskon = $subtotalSewa * ($persentase / 100);
        } else {
            $diskon = (float) $kupon->value;
        }

        $diskon = min($diskon, $subtotalSewa);

        return [
            'success' => true,
            'kupon' => $kupon,
            'diskon' => $diskon,
        ];
    }

    /**
     * Response error JSON atau redirect
     */
    private function errorResponse(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(
                [
                    'success' => false,
                    'message' => $message,
                ],
                422,
            );
        }

        return back()->with('error', $message);
    }

    /**
     * Response error khusus validasi promo (inline di field kode_promo)
     */
    private function promoErrorResponse(string $message)
    {
        return response()->json(
            [
                'success' => false,
                'message' => $message,
                'errors' => ['kode_promo' => [$message]],
            ],
            422,
        );
    }
}
