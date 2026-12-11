<x-guest-layout>
    <section class="w-full rounded-[28px] border border-slate-200/80 bg-white/95 px-5 py-8 shadow-[0_24px_70px_-36px_rgba(15,23,42,0.42)] backdrop-blur sm:px-9 sm:py-10" aria-labelledby="verification-link-title">
        <div class="mx-auto max-w-xl text-center">
            <span class="mx-auto flex h-20 w-20 items-center justify-center rounded-[26px] bg-amber-50 text-amber-600 ring-8 ring-amber-50/70">
                <svg class="h-10 w-10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.9 2.8 17a2 2 0 0 0 1.74 3h14.92a2 2 0 0 0 1.74-3L13.7 3.9a2 2 0 0 0-3.4 0Z" />
                </svg>
            </span>

            <p class="mt-7 text-xs font-bold uppercase tracking-[0.18em] text-amber-600">Seguridad de la cuenta</p>
            <h1 id="verification-link-title" class="mt-3 text-3xl font-extrabold tracking-tight text-[#0F172A] sm:text-4xl">Este enlace de verificaci&oacute;n ya no es v&aacute;lido</h1>
            <p class="mx-auto mt-4 max-w-lg text-sm leading-6 text-slate-600 sm:text-base sm:leading-7">
                El enlace puede haber expirado o ya no corresponder a tu sesi&oacute;n actual.
            </p>
            <p class="mx-auto mt-3 max-w-lg text-sm leading-6 text-slate-500">
                No se realiz&oacute; ning&uacute;n cambio en tu cuenta.
            </p>
        </div>

        <div class="mx-auto mt-8 max-w-md">
            @if ($state === 'verified')
                <a href="{{ $continueUrl }}" class="inline-flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-5 py-3.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
                    Continuar a MediFlow
                </a>
            @elseif ($state === 'unverified')
                <form method="POST" action="{{ route('verification.send') }}">
                    @csrf
                    <button type="submit" class="inline-flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-5 py-3.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
                        Solicitar un nuevo enlace
                    </button>
                </form>
            @else
                <a href="{{ route('login') }}" class="inline-flex w-full items-center justify-center rounded-xl bg-[#2563EB] px-5 py-3.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
                    Iniciar sesi&oacute;n
                </a>
            @endif

            <a href="{{ url('/') }}" class="mt-4 inline-flex w-full items-center justify-center rounded-xl border border-slate-300 bg-white px-5 py-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-2">
                Volver al inicio
            </a>
        </div>
    </section>
</x-guest-layout>
