@extends('layouts.landing')

@section('title', 'Checkout Rental - RentalKu')

@section('content')

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-8">

            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-body p-4">

                    <h3 class="fw-bold mb-4">
                        <i class="bi bi-receipt text-success me-2"></i>
                        Checkout RentalKu
                    </h3>

                    {{-- Informasi Mobil --}}
                    <div class="d-flex align-items-center gap-3 mb-4">
                        @if($mobil->image)
                            <img
                                src="{{ asset($mobil->image) }}"
                                width="110"
                                height="80"
                                class="rounded-3"
                                style="object-fit: cover;"
                                alt="{{ $mobil->name }}"
                            >
                        @endif

                        <div>
                            <h5 class="fw-bold mb-1">
                                {{ $mobil->name }}
                            </h5>

                            <small class="text-muted">
                                {{ $mobil->brand->name ?? '-' }}
                            </small>
                        </div>
                    </div>

                    {{-- Detail Rental --}}
                    <h5 class="fw-bold mb-3">
                        Detail Rental
                    </h5>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Cabang</span>
                        <strong class="text-end">
                            {{ $cabang->name ?? '-' }}
                        </strong>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Tanggal Mulai</span>
                        <strong>
                            {{ \Carbon\Carbon::parse($checkout['tanggal_mulai'])->format('d/m/Y') }}
                        </strong>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Tanggal Selesai</span>
                        <strong>
                            {{ \Carbon\Carbon::parse($checkout['tanggal_selesai'])->format('d/m/Y') }}
                        </strong>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Jam Ambil</span>
                        <strong>{{ $checkout['jam_ambil'] ?? '-' }}</strong>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Jam Kembali</span>
                        <strong>{{ $checkout['jam_kembali'] ?? '-' }}</strong>
                    </div>

                    <div class="d-flex justify-content-between mb-3">
                        <span>Durasi Rental</span>
                        <strong>
                            {{ $jumlahHari }} hari
                        </strong>
                    </div>

                    <hr>

                    {{-- Rincian Biaya --}}
                    <h5 class="fw-bold mb-3">
                        Rincian Biaya
                    </h5>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Subtotal Mobil</span>
                        <span id="subtotal-mobil">
                            Rp {{ number_format($subtotalMobil, 0, ',', '.') }}
                        </span>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Opsi Supir</span>
                        <span class="text-end">
                            {{ $supir ? 'Dengan Supir' : 'Tanpa Supir (Lepas Kunci)' }}
                        </span>
                    </div>

                    @if($supir)
                        <div class="d-flex justify-content-between mb-2">
                            <span>Nama Supir</span>
                            <span class="text-end">{{ $supir->name ?? '-' }}</span>
                        </div>
                    @endif

                    <div class="d-flex justify-content-between mb-2">
                        <span>Biaya Supir</span>
                        <span id="biaya-supir">
                            Rp {{ number_format($subtotalSupir, 0, ',', '.') }}
                        </span>
                    </div>

                    <div class="d-flex justify-content-between mb-2 fw-semibold">
                        <span>Subtotal Rental</span>
                        <span id="subtotal-rental">
                            Rp {{ number_format($subtotalMobil + $subtotalSupir, 0, ',', '.') }}
                        </span>
                    </div>

                    <div class="d-flex justify-content-between mb-2">
                        <span>Kode Promo</span>
                        <span id="kode-promo-rincian">
                            {{ $checkout['kode_promo'] ?? '-' }}
                        </span>
                    </div>

                    <div class="d-flex justify-content-between mb-3 text-success">
                        <span>Diskon</span>
                        <strong id="diskon-rincian">
                            @if(($diskon ?? 0) > 0)
                                − Rp {{ number_format($diskon, 0, ',', '.') }}
                            @else
                                Rp 0
                            @endif
                        </strong>
                    </div>

                    {{-- Catatan Rental --}}
                    @if(!empty($checkout['catatan']))
                        <div class="mb-3">
                            <div class="fw-semibold mb-1">
                                Catatan Rental
                            </div>

                            <div class="p-3 rounded-3 bg-light">
                                {{ $checkout['catatan'] }}
                            </div>
                        </div>
                    @endif

                    <hr>

                    {{-- Promo --}}
                    <div
                        class="p-3 rounded-3 mb-4"
                        style="background: #f0fff6; border: 1px solid #d5f5e3;"
                    >
                        <label
                            for="kode_promo"
                            class="form-label fw-bold"
                        >
                            Gunakan Kode Promo
                        </label>

                        <form
                            id="formCheckout"
                            action="{{ route('rentals.checkout.confirm', $mobil) }}"
                            method="POST"
                        >
                            @csrf

                            <input
                                type="text"
                                name="kode_promo"
                                id="kode_promo"
                                class="form-control"
                                placeholder="Contoh: HEMAT30"
                                maxlength="50"
                                autocomplete="off"
                                value="{{ old('kode_promo', $checkout['kode_promo'] ?? '') }}"
                            >

                            <div id="promo-message" class="mt-2 small"></div>

                            @if($errors->has('kode_promo'))
                                <div class="alert alert-danger mt-2 mb-0 py-2">
                                    {{ $errors->first('kode_promo') }}
                                </div>
                            @endif

                            {{-- Data Rental --}}
                            <input
                                type="hidden"
                                name="tanggal_mulai"
                                value="{{ $checkout['tanggal_mulai'] }}"
                            >

                            <input
                                type="hidden"
                                name="tanggal_selesai"
                                value="{{ $checkout['tanggal_selesai'] }}"
                            >

                            <input
                                type="hidden"
                                name="jam_ambil"
                                value="{{ $checkout['jam_ambil'] ?? '09:00' }}"
                            >

                            <input
                                type="hidden"
                                name="jam_kembali"
                                value="{{ $checkout['jam_kembali'] ?? '17:00' }}"
                            >

                            <input
                                type="hidden"
                                name="supir_id"
                                value="{{ $checkout['supir_id'] ?? '' }}"
                            >

                            <input
                                type="hidden"
                                name="catatan"
                                value="{{ $checkout['catatan'] ?? '' }}"
                            >

                            <div class="d-flex justify-content-between mt-3">
                                <span class="fw-semibold">Total Biaya Rental (setelah diskon)</span>
                                <strong class="text-success" id="biaya-rental">Rp {{ number_format($biayaRental, 0, ',', '.') }}</strong>
                            </div>

                            <div class="d-flex justify-content-between mt-2">
                                <span>DP (uang muka)</span>
                                <strong id="dp-jumlah">Rp {{ number_format($dp, 0, ',', '.') }}</strong>
                            </div>

                            <hr>

                            <div class="d-flex justify-content-between align-items-center mb-4">
                                <div>
                                    <strong class="fs-5">Wajib Bayar Sekarang</strong>
                                    <small class="d-block text-muted">
                                        DP. Sisa <span id="sisa-tagihan">Rp {{ number_format($sisaSetelahDp, 0, ',', '.') }}</span> dibayar setelah rental.
                                    </small>
                                </div>

                                <strong class="fs-4 text-success text-end" id="wajib-bayar">Rp {{ number_format($wajibBayar, 0, ',', '.') }}</strong>
                            </div>

                            <button
                                id="konfirmasi-rental"
                                type="submit"
                                class="btn btn-success w-100 py-3 rounded-3 fw-bold"
                                @if($wajibBayar <= 0 || $biayaRental <= 0) hidden @endif
                            >
                                <i class="bi bi-check-circle me-2"></i>
                                Konfirmasi Rental
                            </button>

                            <div
                                id="pembayaran-invalid"
                                class="alert alert-warning mb-0"
                                @if($wajibBayar > 0 && $biayaRental > 0) hidden @endif
                            >
                                @if($wajibBayar <= 0 || $biayaRental <= 0)
                                    Pembayaran tidak valid. Total biaya rental atau DP bernilai Rp 0 — hubungi admin.
                                @endif
                            </div>
                        </form>
                    </div>

                    {{-- Tombol Kembali --}}
                    <a
                        href="{{ route('customer.dashboard') }}"
                        class="btn btn-light w-100 mt-2 py-2"
                    >
                        <i class="bi bi-arrow-left me-1"></i>
                        Kembali
                    </a>

                </div>
            </div>

        </div>
    </div>
</div>

{{-- Validasi Kode Promo --}}
<script>
document.addEventListener('DOMContentLoaded', function () {
    const inputPromo = document.getElementById('kode_promo');
    const promoMessage = document.getElementById('promo-message');
    const form = document.getElementById('formCheckout');
    const submit = document.getElementById('konfirmasi-rental');
    const warning = document.getElementById('pembayaran-invalid');

    if (!inputPromo || !promoMessage || !form) return;

    const rupiah = value => 'Rp ' + Number(value).toLocaleString('id-ID');

    const terapkanTagihan = (tagihan, pesan) => {
        document.getElementById('subtotal-mobil').textContent = rupiah(tagihan.subtotal_mobil);
        document.getElementById('biaya-supir').textContent = rupiah(tagihan.subtotal_supir);
        document.getElementById('subtotal-rental').textContent = rupiah(tagihan.subtotal);
        document.getElementById('kode-promo-rincian').textContent = inputPromo.value.trim() || '-';
        document.getElementById('diskon-rincian').textContent = Number(tagihan.diskon) > 0
            ? '− ' + rupiah(tagihan.diskon)
            : rupiah(0);
        document.getElementById('biaya-rental').textContent = rupiah(tagihan.biaya_rental);
        document.getElementById('dp-jumlah').textContent = rupiah(tagihan.dp);
        document.getElementById('wajib-bayar').textContent = rupiah(tagihan.wajib_bayar_sekarang);
        document.getElementById('sisa-tagihan').textContent = rupiah(tagihan.sisa_setelah_dp);

        const valid = Number(tagihan.biaya_rental) > 0 && Number(tagihan.wajib_bayar_sekarang) > 0;

        if (submit) submit.hidden = !valid;
        if (warning) {
            warning.hidden = valid;
            warning.textContent = !valid
                ? (pesan || 'Pembayaran tidak valid. Total biaya rental atau DP bernilai Rp 0 — hubungi admin.')
                : '';
        }
    };

    let timeout = null;

    inputPromo.addEventListener('input', function () {
        clearTimeout(timeout);

        promoMessage.innerHTML = '';
        inputPromo.classList.remove('is-valid', 'is-invalid');

        timeout = setTimeout(function () {
            fetch('{{ route('rentals.checkout', $mobil->slug) }}', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                },
                body: new FormData(form)
            })
            .then(response => response.json().then(data => ({ ok: response.ok, data })))
            .then(({ ok, data }) => {
                if (data.tagihan) terapkanTagihan(data.tagihan, data.message);

                if (!ok || !data.success) {
                    inputPromo.classList.add('is-invalid');
                    promoMessage.textContent = data.message || 'Promo tidak valid.';
                    promoMessage.className = 'mt-2 small text-danger fw-semibold';
                    return;
                }

                inputPromo.classList.add('is-valid');
                promoMessage.textContent = 'Promo diterapkan. Diskon ' + rupiah(data.diskon || 0) + '.';
                promoMessage.className = 'mt-2 small text-success fw-semibold';
            })
            .catch(() => {
                inputPromo.classList.add('is-invalid');

                promoMessage.textContent = 'Gagal memeriksa kode promo. Silakan coba lagi.';
                promoMessage.className = 'mt-2 small text-danger';
            });
        }, 500);
    });
});
</script>

@endsection
