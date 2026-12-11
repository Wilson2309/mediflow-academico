<x-guest-layout>
    <div class="text-center">
        <span class="mx-auto flex h-16 w-16 items-center justify-center rounded-2xl bg-blue-50 text-[#2563EB] ring-1 ring-blue-100">
            <svg class="h-8 w-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 5 6v5c0 4.6 2.8 8.6 7 10 4.2-1.4 7-5.4 7-10V6l-7-3Z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="M9.5 12.2 11.2 14l3.6-4" />
            </svg>
        </span>
        <p class="mt-5 text-xs font-bold uppercase tracking-[0.2em] text-[#2563EB]">Acceso protegido</p>
        <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-[#0F172A]">Verificación en dos pasos</h1>
        <p class="mt-3 text-sm leading-6 text-[#64748B]">Ingresa el código de seis dígitos de tu aplicación de autenticación.</p>
    </div>

    @isset($rateLimited)
        <div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
            Demasiados intentos. Espera un momento antes de volver a intentarlo.
        </div>
    @endisset

    <form method="POST" action="{{ route('mfa.challenge.totp') }}" class="mt-7 space-y-5">
        @csrf

        <div>
            <label for="code" class="block text-sm font-semibold text-[#334155]">Código de autenticación</label>
            <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required autofocus class="mt-2 block w-full rounded-xl border-[#CBD5E1] py-3 text-center text-xl font-semibold tracking-[0.35em] text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
            <x-input-error :messages="$errors->get('code')" class="mt-2" />
        </div>

        <button type="submit" class="flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-[#1D4ED8] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
            Verificar y continuar
        </button>
    </form>

    <details class="mt-6 rounded-xl border border-slate-200 bg-slate-50/80 px-4 py-3" @if(request()->boolean('recovery')) open @endif>
        <summary class="cursor-pointer text-sm font-semibold text-[#334155] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB]">Usar un código de recuperación</summary>

        <form method="POST" action="{{ route('mfa.challenge.recovery') }}" class="mt-4 space-y-4">
            @csrf
            <div>
                <label for="recovery-code" class="block text-sm font-medium text-[#475569]">Código de recuperación</label>
                <input id="recovery-code" name="code" type="text" autocomplete="off" spellcheck="false" maxlength="23" required class="mt-2 block w-full rounded-xl border-[#CBD5E1] py-3 text-center font-mono text-sm uppercase tracking-wider text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]" placeholder="XXXXX-XXXXX-XXXXX-XXXXX">
            </div>

            <button type="submit" class="flex w-full items-center justify-center rounded-xl border border-[#2563EB] bg-white px-4 py-3 text-sm font-semibold text-[#2563EB] transition hover:bg-blue-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
                Continuar con recuperación
            </button>
        </form>
    </details>

    <form method="POST" action="{{ route('mfa.challenge.cancel') }}" class="mt-7 text-center">
        @csrf
        <button type="submit" class="rounded-md text-sm font-semibold text-[#64748B] hover:text-[#2563EB] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
            Cancelar y cerrar sesión
        </button>
    </form>
</x-guest-layout>
