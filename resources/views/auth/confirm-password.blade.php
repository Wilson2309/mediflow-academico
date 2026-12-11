<x-guest-layout>
    <div class="mb-7">
        <span class="mb-5 flex h-12 w-12 items-center justify-center rounded-xl bg-[#EFF6FF] text-[#2563EB]" aria-hidden="true">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 5 6v5c0 4.6 2.8 8.6 7 10 4.2-1.4 7-5.4 7-10V6l-7-3Z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="M9 11V9a3 3 0 0 1 6 0v2m-7 0h8v6H8z" />
            </svg>
        </span>
        <p class="text-sm font-semibold text-[#2563EB]">Acceso protegido</p>
        <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-[#0F172A]">Confirma tu identidad</h1>
        <p id="confirm-password-description" class="mt-3 text-sm leading-6 text-[#64748B]">
            Esta es una secci&oacute;n protegida de MediFlow. Por seguridad, confirma tu contrase&ntilde;a para continuar.
        </p>
    </div>

    <form method="POST" action="{{ route('password.confirm') }}" class="space-y-5" aria-describedby="confirm-password-description">
        @csrf

        <div>
            <label for="password" class="block text-sm font-semibold text-[#334155]">Contrase&ntilde;a</label>
            <div class="relative mt-2">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-[#94A3B8]" aria-hidden="true">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <rect x="4" y="10" width="16" height="11" rx="2.5" />
                        <path stroke-linecap="round" d="M8 10V7a4 4 0 0 1 8 0v3" />
                    </svg>
                </span>
                <input
                    id="password"
                    class="block w-full rounded-xl border-[#CBD5E1] bg-white py-3 pl-11 pr-4 text-sm text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]"
                    type="password"
                    name="password"
                    required
                    autofocus
                    autocomplete="current-password"
                    @error('password') aria-invalid="true" aria-describedby="password-error" @enderror
                >
            </div>
            <x-input-error id="password-error" :messages="$errors->get('password')" class="mt-2" />
        </div>

        <button type="submit" class="flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-[#1D4ED8] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
            Confirmar y continuar
        </button>
    </form>

    <div class="mt-7 border-t border-slate-200 pt-6">
        <p class="text-center text-xs leading-5 text-[#64748B]">
            Tu sesi&oacute;n sigue activa. Esta verificaci&oacute;n adicional protege cambios sensibles de tu cuenta.
        </p>
    </div>
</x-guest-layout>
