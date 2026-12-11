<x-guest-layout>
    <section class="w-full rounded-[28px] border border-slate-200/80 bg-white/95 px-5 py-7 shadow-[0_24px_70px_-36px_rgba(15,23,42,0.42)] backdrop-blur sm:px-9 sm:py-10 lg:px-12" aria-labelledby="verify-email-title">
        <div class="mx-auto max-w-xl text-center">
            <div class="relative mx-auto flex h-20 w-20 items-center justify-center rounded-[26px] bg-gradient-to-br from-blue-50 to-sky-100 ring-8 ring-blue-50/70">
                <svg class="h-10 w-10 text-[#2563EB]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
                    <rect x="3.5" y="6" width="17" height="12" rx="2.25" />
                    <path stroke-linecap="round" stroke-linejoin="round" d="m4.5 7.5 6.16 4.38a2.3 2.3 0 0 0 2.68 0L19.5 7.5" />
                </svg>
                <span class="absolute -bottom-1 -right-1 flex h-8 w-8 items-center justify-center rounded-full border-4 border-white bg-[#10B981] text-white shadow-sm">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
                    </svg>
                </span>
            </div>

            <p class="mt-7 text-xs font-bold uppercase tracking-[0.18em] text-[#2563EB]">Seguridad de la cuenta</p>
            <h1 id="verify-email-title" class="mt-3 text-3xl font-extrabold tracking-tight text-[#0F172A] sm:text-4xl">Verifica tu correo electrónico</h1>
            <p class="mx-auto mt-4 max-w-lg text-sm leading-6 text-slate-600 sm:text-base sm:leading-7">
                Antes de continuar en MediFlow, necesitamos confirmar que el correo asociado a tu cuenta realmente te pertenece.
            </p>
            <p class="mx-auto mt-3 max-w-lg text-sm leading-6 text-slate-500">
                Te enviamos un enlace de verificación. Ábrelo desde tu correo y podrás continuar normalmente.
            </p>
        </div>

        @if (session('status') == 'verification-link-sent')
            <div class="mt-7 flex items-start gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-left text-sm leading-6 text-emerald-800" role="status" aria-live="polite">
                <span class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white">
                    <svg class="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
                    </svg>
                </span>
                <p>Listo. Enviamos un nuevo enlace de verificación al correo asociado a tu cuenta.</p>
            </div>
        @endif

        <ol class="mt-8 grid gap-3 text-left sm:grid-cols-3 sm:gap-4" aria-label="Pasos para verificar tu correo">
            <li class="rounded-2xl border border-slate-200 bg-slate-50/80 p-4">
                <span class="flex h-7 w-7 items-center justify-center rounded-full bg-blue-100 text-xs font-bold text-[#2563EB]">1</span>
                <h2 class="mt-3 text-sm font-bold text-[#0F172A]">Revisa tu bandeja</h2>
                <p class="mt-1 text-xs leading-5 text-slate-500">Busca el correo enviado por MediFlow.</p>
            </li>
            <li class="rounded-2xl border border-slate-200 bg-slate-50/80 p-4">
                <span class="flex h-7 w-7 items-center justify-center rounded-full bg-blue-100 text-xs font-bold text-[#2563EB]">2</span>
                <h2 class="mt-3 text-sm font-bold text-[#0F172A]">Abre el enlace</h2>
                <p class="mt-1 text-xs leading-5 text-slate-500">Utiliza el botón de verificación incluido en el mensaje.</p>
            </li>
            <li class="rounded-2xl border border-slate-200 bg-slate-50/80 p-4">
                <span class="flex h-7 w-7 items-center justify-center rounded-full bg-blue-100 text-xs font-bold text-[#2563EB]">3</span>
                <h2 class="mt-3 text-sm font-bold text-[#0F172A]">Continúa en MediFlow</h2>
                <p class="mt-1 text-xs leading-5 text-slate-500">Después de verificar podrás entrar al sistema.</p>
            </li>
        </ol>

        <div class="mx-auto mt-8 max-w-xl border-t border-slate-200 pt-7">
            <form method="POST" action="{{ route('verification.send') }}">
                @csrf

                <button type="submit" class="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-[#2563EB] px-5 py-3.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2 active:bg-blue-800">
                    <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4 12a8 8 0 0 1 13.65-5.65M20 4v4h-4M20 12a8 8 0 0 1-13.65 5.65M4 20v-4h4" />
                    </svg>
                    Reenviar correo de verificación
                </button>
            </form>

            <div class="mt-5 text-center text-sm text-slate-500">
                <span>¿No es tu cuenta?</span>
                <form method="POST" action="{{ route('logout') }}" class="inline">
                    @csrf

                    <button type="submit" class="ml-1 rounded-md font-semibold text-[#2563EB] transition hover:text-blue-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">Cerrar sesión</button>
                </form>
            </div>
        </div>

        <div class="mx-auto mt-7 flex max-w-xl items-center justify-center gap-2 text-center text-xs leading-5 text-slate-500">
            <svg class="h-4 w-4 shrink-0 text-slate-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                <rect x="5.5" y="10.5" width="13" height="9" rx="2" />
                <path stroke-linecap="round" d="M8.5 10.5V8a3.5 3.5 0 0 1 7 0v2.5" />
            </svg>
            <p>Por seguridad, utiliza únicamente el enlace enviado por MediFlow.</p>
        </div>
    </section>
</x-guest-layout>
