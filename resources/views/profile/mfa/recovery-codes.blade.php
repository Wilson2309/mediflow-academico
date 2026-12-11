<x-app-layout>
    <x-slot name="header">
        <div>
            @if ($regenerated ?? false)
                <p class="text-xs font-semibold uppercase tracking-[0.2em] text-blue-600">Seguridad actualizada</p>
                <h2 class="mt-1 text-xl font-semibold text-slate-900">Códigos de recuperación regenerados</h2>
            @else
                <p class="text-xs font-semibold uppercase tracking-[0.2em] text-emerald-600">MFA activada</p>
                <h2 class="mt-1 text-xl font-semibold text-slate-900">Guarda tus códigos de recuperación</h2>
            @endif
        </div>
    </x-slot>

    <div class="py-10">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <div class="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-9">
                <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                    @if ($regenerated ?? false)
                        <h3 class="font-semibold text-amber-950">Los códigos anteriores dejaron de ser válidos.</h3>
                        <p class="mt-1 text-sm leading-6 text-amber-900">
                            Esta es la única vez que mostraremos estos nuevos códigos. Guárdalos en un lugar seguro.
                        </p>
                    @else
                        <h3 class="font-semibold text-amber-950">Esta es la única vez que mostraremos estos códigos.</h3>
                        <p class="mt-1 text-sm leading-6 text-amber-900">
                            Guarda estos códigos en un lugar seguro. Cada código puede utilizarse una sola vez.
                        </p>
                    @endif
                </div>

                <div class="mt-7 grid gap-3 rounded-2xl border border-slate-200 bg-slate-950 p-5 sm:grid-cols-2" aria-label="Códigos de recuperación">
                    @foreach ($recoveryCodes as $recoveryCode)
                        <code data-recovery-code class="rounded-lg bg-white/10 px-3 py-2 text-center font-mono text-sm font-semibold tracking-wide text-white">{{ $recoveryCode }}</code>
                    @endforeach
                </div>

                <p class="mt-5 text-sm text-slate-600">
                    Si pierdes tu aplicación autenticadora, uno de estos códigos te permitirá recuperar el acceso en la fase de challenge MFA.
                </p>

                @if ($regenerated ?? false)
                    <div class="mt-5 flex items-start gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900" role="status">
                        <svg class="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
                        </svg>
                        <p><strong>MFA contin&#250;a activa.</strong> Solo se reemplazaron tus c&#243;digos de recuperaci&#243;n.</p>
                    </div>
                @endif

                <div class="mt-7 flex flex-col gap-3 sm:flex-row">
                    <a href="{{ $continueAction['url'] }}" class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
                        He guardado los códigos
                    </a>
                    <a href="{{ route('profile.edit') }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-300 px-5 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
                        Volver al perfil
                    </a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
