<x-guest-layout>
    <section class="mx-auto w-full max-w-2xl overflow-hidden rounded-[1.75rem] border border-slate-200/80 bg-white/95 shadow-[0_24px_70px_-32px_rgba(15,23,42,0.35)] backdrop-blur">
        <div class="border-b border-slate-100 bg-gradient-to-r from-blue-50 via-white to-sky-50 px-6 py-7 sm:px-9">
            <div class="flex items-start gap-4">
                <span class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-blue-600 text-white shadow-sm shadow-blue-200" aria-hidden="true">
                    <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 10V8a5 5 0 0 1 10 0v2m-9 0h8a2 2 0 0 1 2 2v7H6v-7a2 2 0 0 1 2-2Z" />
                        <path stroke-linecap="round" stroke-linejoin="round" d="m10 15 1.5 1.5L15 13" />
                    </svg>
                </span>

                <div>
                    <p class="text-xs font-bold uppercase tracking-[0.2em] text-blue-600">Invitación segura</p>
                    <h1 class="mt-2 text-2xl font-extrabold tracking-tight text-slate-900 sm:text-3xl">Únete a MediFlow</h1>
                    <p class="mt-2 max-w-xl text-sm leading-6 text-slate-600">Completa este paso para activar el acceso que una clínica preparó para ti.</p>
                </div>
            </div>
        </div>

        <div class="px-6 py-7 sm:px-9 sm:py-8">
            @if ($errors->has('invitation'))
                <div class="mb-6 flex gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
                    <svg class="mt-0.5 h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.3 3.9 2.8 17a2 2 0 0 0 1.7 3h15a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z" />
                    </svg>
                    <p>{{ $errors->first('invitation') }}</p>
                </div>
            @endif

            @if ($invitation)
                <dl class="mb-7 grid gap-3 rounded-2xl border border-slate-200 bg-slate-50/80 p-4 text-sm sm:grid-cols-3 sm:p-5">
                    <div>
                        <dt class="font-medium text-slate-500">Persona invitada</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ $invitation->name }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-slate-500">Clínica</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ $invitation->clinic?->name }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-slate-500">Rol</dt>
                        <dd class="mt-1 font-semibold text-slate-900">{{ $roleLabel }}</dd>
                    </div>
                </dl>
            @endif

            @if ($state === 'new_user')
                <div>
                    <h2 class="text-lg font-bold text-slate-900">Crea tu acceso personal</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-600">Define una contraseña que solo tú conozcas. El administrador de la clínica nunca podrá verla.</p>

                    <form method="POST" action="{{ route('invitations.accept.new') }}" class="mt-6 space-y-5">
                        @csrf

                        <div>
                            <label for="password" class="block text-sm font-semibold text-slate-700">Contraseña</label>
                            <input id="password" name="password" type="password" required autocomplete="new-password" class="mt-2 block w-full rounded-xl border-slate-300 shadow-sm focus:border-blue-500 focus:ring-blue-500" />
                            @error('password')
                                <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password_confirmation" class="block text-sm font-semibold text-slate-700">Confirma tu contraseña</label>
                            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="mt-2 block w-full rounded-xl border-slate-300 shadow-sm focus:border-blue-500 focus:ring-blue-500" />
                        </div>

                        <button type="submit" class="inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-blue-600 px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2">
                            Crear cuenta y aceptar invitación
                        </button>
                    </form>
                </div>
            @elseif ($state === 'existing_login')
                <div class="text-center">
                    <h2 class="text-lg font-bold text-slate-900">Esta invitación corresponde a una cuenta existente</h2>
                    <p class="mx-auto mt-2 max-w-lg text-sm leading-6 text-slate-600">Inicia sesión con la cuenta asociada a la invitación. Después volverás a esta pantalla sin exponer el enlace original.</p>
                    <a href="{{ route('login') }}" class="mt-6 inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-blue-600 px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2 sm:w-auto sm:min-w-56">
                        Iniciar sesión para continuar
                    </a>
                </div>
            @elseif ($state === 'existing_ready')
                <div class="text-center">
                    <h2 class="text-lg font-bold text-slate-900">Tu identidad está confirmada</h2>
                    <p class="mx-auto mt-2 max-w-lg text-sm leading-6 text-slate-600">Puedes añadir esta clínica a tu cuenta actual. Tu contraseña, datos personales y clínica activa no cambiarán.</p>
                    <form method="POST" action="{{ route('invitations.accept.existing') }}" class="mt-6">
                        @csrf
                        <button type="submit" class="inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-blue-600 px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-blue-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2 sm:w-auto sm:min-w-56">
                            Aceptar acceso a la clínica
                        </button>
                    </form>
                </div>
            @elseif ($state === 'wrong_account')
                <div class="text-center">
                    <h2 class="text-lg font-bold text-slate-900">La sesión actual no corresponde a esta invitación</h2>
                    <p class="mx-auto mt-2 max-w-lg text-sm leading-6 text-slate-600">No se realizó ningún cambio. Cierra sesión y vuelve a abrir el enlace desde el correo para continuar con la cuenta correcta.</p>
                    <form method="POST" action="{{ route('logout') }}" class="mt-6">
                        @csrf
                        <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-slate-400 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2">
                            Cerrar sesión de forma segura
                        </button>
                    </form>
                </div>
            @else
                <div class="text-center">
                    <h2 class="text-lg font-bold text-slate-900">No pudimos abrir esta invitación</h2>
                    <p class="mx-auto mt-2 max-w-lg text-sm leading-6 text-slate-600">La invitación ya no es válida o ha expirado. Solicita al administrador de la clínica que envíe una nueva.</p>
                    <a href="{{ route('login') }}" class="mt-6 inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 transition hover:border-slate-400 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-600 focus-visible:ring-offset-2">
                        Ir a iniciar sesión
                    </a>
                </div>
            @endif

            <div class="mt-8 flex items-start gap-2 border-t border-slate-100 pt-5 text-xs leading-5 text-slate-500">
                <svg class="mt-0.5 h-4 w-4 shrink-0 text-blue-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 3 5 6v5c0 4.4 2.8 8.4 7 10 4.2-1.6 7-5.6 7-10V6l-7-3Z" />
                </svg>
                <p>Por seguridad, MediFlow no solicita ni comparte contraseñas mediante esta invitación.</p>
            </div>
        </div>
    </section>
</x-guest-layout>