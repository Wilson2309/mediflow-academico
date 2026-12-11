<x-guest-layout>
    @if (session('status'))
        <div
            x-data="{ show: true }"
            x-init="setTimeout(() => show = false, 4000)"
            x-show="show"
            x-transition.opacity.duration.300ms
            class="fixed right-4 top-4 z-50 w-[min(24rem,calc(100vw-2rem))] rounded-lg border border-[#10B981]/30 bg-[#ECFDF5] p-4 text-[#047857] shadow-lg sm:right-6 sm:top-6"
            role="status"
            aria-live="polite"
        >
            <div class="flex items-start gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[#10B981]/15" aria-hidden="true">
                    <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
                    </svg>
                </span>
                <div>
                    <p class="font-semibold">Enlace de recuperación enviado</p>
                    <p class="mt-1 text-sm leading-5 text-[#047857]/90">Si la dirección corresponde a una cuenta válida, revisa tu correo para continuar.</p>
                </div>
            </div>
        </div>
    @endif

    <div class="mb-7">
        <div class="mb-5 flex h-11 w-11 items-center justify-center rounded-xl bg-[#EFF6FF] text-[#2563EB]" aria-hidden="true">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3 6.75A2.75 2.75 0 0 1 5.75 4h12.5A2.75 2.75 0 0 1 21 6.75v10.5A2.75 2.75 0 0 1 18.25 20H5.75A2.75 2.75 0 0 1 3 17.25V6.75Z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="m4 7 8 6 8-6" />
            </svg>
        </div>
        <h1 class="text-3xl font-extrabold tracking-tight text-[#0F172A]">Recupera tu acceso</h1>
        <p class="mt-3 text-sm leading-6 text-[#64748B]">Ingresa el correo asociado a tu cuenta y te enviaremos un enlace para crear una nueva contraseña.</p>
    </div>

    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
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
                <input id="email" class="block w-full rounded-xl border-[#CBD5E1] bg-white py-3 pl-11 pr-4 text-sm text-[#0F172A] shadow-sm placeholder:text-[#94A3B8] focus:border-[#2563EB] focus:ring-[#2563EB]" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="email" placeholder="usuario@example.test">
            </div>
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <button type="submit" class="flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-[#1D4ED8] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2 active:bg-[#1E40AF]">
            Enviar enlace de recuperación
        </button>
    </form>

    <div class="mt-7 border-t border-slate-200 pt-6 text-center">
        <a href="{{ route('login') }}" class="inline-flex items-center rounded-md text-sm font-semibold text-[#475569] hover:text-[#2563EB] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
            <span aria-hidden="true">←</span>
            <span class="ms-2">Volver a iniciar sesión</span>
        </a>
    </div>
</x-guest-layout>
