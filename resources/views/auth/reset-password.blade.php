<x-guest-layout>
    <div class="mb-7">
        <span class="mb-5 flex h-12 w-12 items-center justify-center rounded-xl bg-[#EFF6FF] text-[#2563EB]" aria-hidden="true">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 5 6v5c0 4.6 2.8 8.6 7 10 4.2-1.4 7-5.4 7-10V6l-7-3Z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="m9.5 12 1.7 1.8 3.8-4" />
            </svg>
        </span>
        <p class="text-sm font-semibold text-[#2563EB]">Acceso seguro</p>
        <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-[#0F172A]">Crea una nueva contrase&ntilde;a</h1>
        <p class="mt-3 text-sm leading-6 text-[#64748B]">Elige una contrase&ntilde;a segura para recuperar el acceso a MediFlow.</p>
    </div>

    <form method="POST" action="{{ route('password.store') }}" class="space-y-5">
        @csrf
        <input type="hidden" name="token" value="{{ $request->route('token') }}">

        <div>
            <label for="email" class="block text-sm font-semibold text-[#334155]">Correo electr&oacute;nico</label>
            <input id="email" class="mt-2 block w-full rounded-xl border-[#CBD5E1] bg-white px-4 py-3 text-sm text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]" type="email" name="email" value="{{ old('email', $request->email) }}" required autofocus autocomplete="username">
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div>
            <label for="password" class="block text-sm font-semibold text-[#334155]">Nueva contrase&ntilde;a</label>
            <input id="password" class="mt-2 block w-full rounded-xl border-[#CBD5E1] bg-white px-4 py-3 text-sm text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]" type="password" name="password" required autocomplete="new-password">
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div>
            <label for="password_confirmation" class="block text-sm font-semibold text-[#334155]">Confirmar nueva contrase&ntilde;a</label>
            <input id="password_confirmation" class="mt-2 block w-full rounded-xl border-[#CBD5E1] bg-white px-4 py-3 text-sm text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]" type="password" name="password_confirmation" required autocomplete="new-password">
            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <button type="submit" class="flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-[#1D4ED8] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
            Restablecer contrase&ntilde;a
        </button>
    </form>

    <p class="mt-6 text-center text-xs leading-5 text-[#64748B]">MediFlow nunca te pedir&aacute; que compartas tu contrase&ntilde;a por correo.</p>
</x-guest-layout>
