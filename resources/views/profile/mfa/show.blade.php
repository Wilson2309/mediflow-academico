<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.2em] text-blue-600">Seguridad de la cuenta</p>
            <h2 class="mt-1 text-xl font-semibold text-slate-900">Autenticación de dos factores</h2>
        </div>
    </x-slot>

    <div class="py-10">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <div class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-100 bg-gradient-to-r from-blue-50 to-sky-50 px-6 py-7 sm:px-9">
                    <div class="flex items-start gap-4">
                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-blue-600 text-white shadow-sm">
                            <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 5.5 5.8v5.3c0 4.1 2.7 7.8 6.5 9.1 3.8-1.3 6.5-5 6.5-9.1V5.8L12 3Z" />
                                <path stroke-linecap="round" stroke-linejoin="round" d="m9.4 11.8 1.7 1.7 3.6-3.8" />
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-lg font-semibold text-slate-900">
                                @if ($enabled)
                                    MFA activada
                                @elseif ($pending)
                                    Completa la configuración
                                @else
                                    Añade una segunda capa de seguridad
                                @endif
                            </h3>
                            <p class="mt-1 text-sm leading-6 text-slate-600">
                                Los códigos temporales ayudan a proteger tu cuenta aunque otra persona conozca tu contraseña.
                            </p>
                        </div>
                    </div>
                </div>

                <div class="space-y-7 px-6 py-8 sm:px-9">
                    @if ($errors->has('mfa'))
                        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                            {{ $errors->first('mfa') }}
                        </div>
                    @endif

                    @if ($enabled)
                        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 p-5">
                            <p class="font-semibold text-emerald-900">Tu cuenta tiene MFA configurada.</p>
                            <p class="mt-1 text-sm text-emerald-800">
                                Activada el {{ $user->two_factor_confirmed_at?->format('d/m/Y H:i') }}.
                            </p>
                        </div>

                        <div class="grid gap-5 lg:grid-cols-2">
                            <form method="POST" action="{{ route('profile.mfa.recovery.regenerate') }}" class="rounded-2xl border border-blue-200 bg-blue-50/70 p-5">
                                @csrf
                                <h3 class="font-semibold text-slate-900">Regenerar códigos de recuperación</h3>
                                <p class="mt-2 text-sm leading-6 text-slate-600">Los códigos actuales dejarán de funcionar. Verifica primero un factor MFA fresco.</p>
                                <div class="mt-4 space-y-4">
                                    <div>
                                        <label for="recovery-method" class="block text-sm font-semibold text-slate-800">Método de verificación</label>
                                        <select id="recovery-method" name="method" required class="mt-2 block w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                            <option value="totp">Código de la aplicación</option>
                                            <option value="recovery">Código de recuperación</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label for="recovery-code" class="block text-sm font-semibold text-slate-800">Código de seguridad</label>
                                        <input id="recovery-code" name="code" type="text" autocomplete="one-time-code" maxlength="23" required class="mt-2 block w-full rounded-xl border-slate-300 font-mono uppercase tracking-wider shadow-sm focus:border-blue-500 focus:ring-blue-500" />
                                    </div>
                                    <x-input-error :messages="$errors->get('code')" />
                                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">Regenerar códigos</button>
                                </div>
                            </form>
                            <form method="POST" action="{{ route('profile.mfa.reset') }}" class="rounded-2xl border border-amber-200 bg-amber-50/70 p-5">
                                @csrf
                                <h3 class="font-semibold text-slate-900">Resetear autenticación de dos factores</h3>
                                @if ($mfaRequired)
                                    <p class="mt-2 text-sm leading-6 text-amber-900">Tu cuenta requiere autenticación de dos factores. Después del restablecimiento tendrás que configurarla nuevamente antes de continuar usando MediFlow.</p>
                                @else
                                    <p class="mt-2 text-sm leading-6 text-slate-600">Se eliminará la configuración MFA actual y tendrás que configurarla otra vez si deseas volver a usarla.</p>
                                @endif
                                <div class="mt-4 space-y-4">
                                    <div>
                                        <label for="reset-method" class="block text-sm font-semibold text-slate-800">Método de verificación</label>
                                        <select id="reset-method" name="method" required class="mt-2 block w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500">
                                            <option value="totp">Código de la aplicación</option>
                                            <option value="recovery">Código de recuperación</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label for="reset-code" class="block text-sm font-semibold text-slate-800">Código de seguridad</label>
                                        <input id="reset-code" name="code" type="text" autocomplete="one-time-code" maxlength="23" required class="mt-2 block w-full rounded-xl border-slate-300 font-mono uppercase tracking-wider shadow-sm focus:border-blue-500 focus:ring-blue-500" />
                                    </div>
                                    <x-input-error :messages="$errors->get('code')" />
                                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl border border-amber-600 bg-white px-4 py-2.5 text-sm font-semibold text-amber-800 transition hover:bg-amber-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2">Resetear MFA</button>
                                </div>
                            </form>
                        </div>
                    @elseif ($pending)
                        <div class="grid gap-7 md:grid-cols-[260px_1fr] md:items-start">
                            <div class="rounded-2xl border border-slate-200 bg-white p-3 shadow-sm">
                                <img src="{{ $qrCode }}" alt="Código QR para configurar MediFlow en una aplicación autenticadora" class="aspect-square w-full rounded-xl" />
                            </div>

                            <div>
                                <h3 class="font-semibold text-slate-900">Escanea el código</h3>
                                <p class="mt-2 text-sm leading-6 text-slate-600">
                                    Escanea este código con una aplicación autenticadora compatible, como Google Authenticator, Microsoft Authenticator o 1Password.
                                </p>

                                <div class="mt-5 rounded-xl border border-slate-200 bg-slate-50 p-4">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Clave manual</p>
                                    <code class="mt-2 block break-all font-mono text-sm font-semibold tracking-wide text-slate-900">{{ $secret }}</code>
                                </div>
                            </div>
                        </div>

                        <form method="POST" action="{{ route('profile.mfa.confirm') }}" class="rounded-2xl border border-slate-200 bg-slate-50 p-5">
                            @csrf
                            <label for="code" class="block text-sm font-semibold text-slate-900">Código de 6 dígitos</label>
                            <p class="mt-1 text-sm text-slate-600">Introduce el código que muestra tu aplicación para confirmar la configuración.</p>
                            <div class="mt-4 flex flex-col gap-3 sm:flex-row">
                                <input
                                    id="code"
                                    name="code"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="one-time-code"
                                    pattern="[0-9]{6}"
                                    maxlength="6"
                                    required
                                    autofocus
                                    class="min-h-12 w-full rounded-xl border-slate-300 font-mono text-lg tracking-[0.3em] shadow-sm focus:border-blue-500 focus:ring-blue-500 sm:max-w-56"
                                />
                                <button type="submit" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
                                    Confirmar y activar
                                </button>
                            </div>
                            <x-input-error :messages="$errors->get('code')" class="mt-2" />
                        </form>

                        <form method="POST" action="{{ route('profile.mfa.setup') }}">
                            @csrf
                            <button type="submit" class="text-sm font-semibold text-blue-700 underline-offset-4 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
                                Generar una nueva configuración
                            </button>
                        </form>
                    @else
                        <div class="rounded-2xl border border-blue-100 bg-blue-50 p-5 text-sm leading-6 text-blue-950">
                            Necesitarás confirmar tu contraseña antes de generar el QR y la clave de configuración.
                        </div>

                        <form method="POST" action="{{ route('profile.mfa.setup') }}">
                            @csrf
                            <button type="submit" class="inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-blue-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 sm:w-auto">
                                Configurar autenticación de dos factores
                            </button>
                        </form>
                    @endif

                    <a href="{{ route('profile.edit') }}" class="inline-flex text-sm font-semibold text-slate-600 hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
                        Volver al perfil
                    </a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
