<x-guest-layout>
    <div class="mb-7">
        <p class="text-sm font-semibold text-[#2563EB]">Acceso seguro</p>
        <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-[#0F172A]">Bienvenido a MediFlow</h1>
        <p class="mt-2 text-sm leading-6 text-[#64748B]">Ingresa a tu cuenta para continuar.</p>
    </div>

    <x-auth-session-status class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3" :status="session('status')" />

    <form method="POST" action="{{ route('login') }}" class="space-y-5">
        @csrf

        <div>
            <label for="email" class="block text-sm font-semibold text-[#334155]">Correo electrónico</label>
            <div class="relative mt-2">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-[#94A3B8]">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 6.75A2.75 2.75 0 0 1 5.75 4h12.5A2.75 2.75 0 0 1 21 6.75v10.5A2.75 2.75 0 0 1 18.25 20H5.75A2.75 2.75 0 0 1 3 17.25V6.75Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="m4 7 8 6 8-6" />
                    </svg>
                </span>
                <input id="email" class="block w-full rounded-xl border-[#CBD5E1] bg-white py-3 pl-11 pr-4 text-sm text-[#0F172A] shadow-sm placeholder:text-[#94A3B8] focus:border-[#2563EB] focus:ring-[#2563EB]" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="usuario@example.test">
            </div>
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div x-data="{ showPassword: false }">
            <label for="password" class="block text-sm font-semibold text-[#334155]">Contraseña</label>
            <div class="relative mt-2">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3.5 text-[#94A3B8]">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <rect x="4" y="10" width="16" height="11" rx="2.5" />
                        <path stroke-linecap="round" d="M8 10V7a4 4 0 0 1 8 0v3" />
                    </svg>
                </span>
                <input id="password" class="block w-full rounded-xl border-[#CBD5E1] bg-white py-3 pl-11 pr-12 text-sm text-[#0F172A] shadow-sm focus:border-[#2563EB] focus:ring-[#2563EB]" type="password" :type="showPassword ? 'text' : 'password'" name="password" required autocomplete="current-password">
                <button type="button" class="absolute inset-y-0 right-0 flex items-center rounded-r-xl px-3.5 text-[#64748B] transition hover:text-[#2563EB] focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#2563EB]" :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'" :aria-pressed="showPassword.toString()" @click="showPassword = !showPassword">
                    <svg x-show="!showPassword" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.5 12s3.5-6 9.5-6 9.5 6 9.5 6-3.5 6-9.5 6-9.5-6-9.5-6Z" />
                        <circle cx="12" cy="12" r="2.5" />
                    </svg>
                    <svg x-show="showPassword" class="h-5 w-5" style="display: none;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 3l18 18M10.6 6.2A9.8 9.8 0 0 1 12 6c6 0 9.5 6 9.5 6a16.8 16.8 0 0 1-3 3.7M6.1 6.1C3.8 7.7 2.5 12 2.5 12s3.5 6 9.5 6a9.8 9.8 0 0 0 3.1-.5M9.9 9.9a3 3 0 0 0 4.2 4.2" />
                    </svg>
                </button>
            </div>
            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
            <label for="remember_me" class="inline-flex w-fit items-center text-[#475569]">
                <input id="remember_me" type="checkbox" class="rounded border-[#CBD5E1] text-[#2563EB] shadow-sm focus:ring-[#2563EB]" name="remember">
                <span class="ms-2">Recordarme</span>
            </label>

            @if (Route::has('password.request'))
                <a class="w-fit rounded-md font-semibold text-[#2563EB] hover:text-[#1D4ED8] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2" href="{{ route('password.request') }}">
                    ¿Olvidaste tu contraseña?
                </a>
            @endif
        </div>

        <button type="submit" class="flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-[#1D4ED8] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2 active:bg-[#1E40AF]">
            Iniciar sesión
        </button>
    </form>

    <div class="mt-7 border-t border-slate-200 pt-6 text-center">
        <a href="/" class="inline-flex items-center rounded-md text-sm font-semibold text-[#475569] hover:text-[#2563EB] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
            <span aria-hidden="true">←</span>
            <span class="ms-2">Volver al inicio</span>
        </a>
        <p class="mt-4 text-xs leading-5 text-[#64748B]">¿Necesitas ayuda? Contacta al administrador de tu clínica.</p>
    </div>
</x-guest-layout>
