<section>
    <header>
        <h2 class="text-lg font-medium text-slate-900">
            Autenticación de dos factores
        </h2>

        <p class="mt-1 text-sm text-slate-600">
            Protege tu cuenta con códigos temporales generados por una aplicación autenticadora.
        </p>
    </header>

    <div class="mt-5 flex flex-col gap-4 rounded-2xl border border-slate-200 bg-slate-50 p-5 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <p class="text-sm font-semibold text-slate-900">
                Estado:
                @if ($user->hasMfaEnabled())
                    <span class="text-emerald-700">Activada</span>
                @elseif ($user->hasPendingMfaEnrollment())
                    <span class="text-amber-700">Configuración pendiente</span>
                @else
                    <span class="text-slate-600">No configurada</span>
                @endif
            </p>

            @if ($user->hasMfaEnabled())
                <p class="mt-1 text-xs text-slate-500">
                    Activada el {{ $user->two_factor_confirmed_at?->format('d/m/Y H:i') }}.
                </p>
            @endif
        </div>

        <a
            href="{{ route('profile.mfa.show') }}"
            class="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2"
        >
            {{ $user->hasMfaEnabled() ? 'Ver configuración' : 'Configurar MFA' }}
        </a>
    </div>
</section>
