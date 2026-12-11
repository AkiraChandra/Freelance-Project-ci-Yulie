<x-guest-layout>
    <div class="mb-6 text-center">
        <div class="inline-flex items-center justify-center w-14 h-14 bg-gradient-to-br from-slate-800 to-teal-700 rounded-2xl mb-4 shadow-lg">
            <span class="text-white font-extrabold text-xl">SS</span>
        </div>
        <h2 class="text-2xl font-extrabold text-slate-800 mb-1">Lupa kata sandi?</h2>
        <p class="text-slate-500 text-sm">Masukkan alamat email akun Anda untuk meminta tautan pengaturan ulang kata sandi.</p>
    </div>

    @error('reset_link')
        <div role="alert" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
            <p class="font-semibold">Tautan tidak bisa digunakan</p>
            <p class="mt-1">{{ $message }}</p>
        </div>
    @enderror

    @if (session('status'))
        <dialog x-data x-init="$el.showModal()" aria-labelledby="reset-email-title" aria-describedby="reset-email-description"
            class="m-auto w-[calc(100%-2rem)] max-w-sm rounded-2xl bg-white p-6 text-slate-800 shadow-2xl backdrop:bg-slate-900/60">
            <h3 id="reset-email-title" class="text-lg font-bold text-teal-800">Tautan reset dikirim</h3>
            <p id="reset-email-description" class="mt-2 text-sm text-slate-600">{{ session('status') }}</p>
            <form method="dialog" class="mt-5">
                <button autofocus class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">
                    Mengerti
                </button>
            </form>
        </dialog>
    @endif

    <form method="POST" action="{{ route('password.email') }}" class="space-y-5"
        x-data="{ submitting: false }" x-on:submit="submitting = true" x-bind:aria-busy="submitting.toString()">
        @csrf

        <!-- Email Address -->
        <div>
            <label for="email" class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus
                class="w-full px-4 py-3 rounded-xl border-2 border-slate-200 bg-slate-50 focus:bg-white focus:border-teal-500 focus:ring-2 focus:ring-teal-200 transition duration-200 text-sm"
                placeholder="nama@email.com">
            <x-input-error :messages="$errors->get('email')" class="mt-1" />
        </div>

        <button type="submit" x-bind:disabled="submitting" class="w-full bg-gradient-to-r from-slate-800 to-teal-700 text-white font-bold py-3.5 px-4 rounded-xl hover:from-slate-900 hover:to-teal-800 focus:outline-none focus:ring-2 focus:ring-teal-500 focus:ring-offset-2 transition duration-200 shadow-lg shadow-teal-900/20 text-sm tracking-wide disabled:opacity-60">
            <span x-text="submitting ? 'Memproses…' : 'Kirim tautan reset'">Kirim tautan reset</span>
        </button>

        <div class="text-center pt-2">
            <a href="{{ route('login') }}" class="text-teal-600 hover:text-teal-800 font-bold text-sm">← Kembali ke Login</a>
        </div>
    </form>
</x-guest-layout>
