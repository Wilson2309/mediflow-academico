<x-app-layout>
    <x-slot name="header">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.2em] text-blue-600">Seguridad de la cuenta</p>
            <h2 class="mt-1 text-xl font-semibold text-slate-900">Sesiones activas</h2>
        </div>
    </x-slot>

    <div class="py-10">
        <div class="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
            @if (session('status'))
                <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    {{ session('status') }}
                </div>
            @endif

            @if (session('session_management_error'))
                <div role="alert" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    {{ session('session_management_error') }}
                </div>
            @endif

            <div class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
                <div class="border-b border-slate-100 bg-gradient-to-r from-blue-50 to-sky-50 px-6 py-7 sm:px-9">
                    <div class="flex items-start gap-4">
                        <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-blue-600 text-white shadow-sm">
                            <svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                <rect x="3.5" y="4" width="17" height="12" rx="2" />
                                <path stroke-linecap="round" d="M8 20h8M12 16v4" />
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-lg font-semibold text-slate-900">Dispositivos con acceso a tu cuenta</h3>
                            <p class="mt-1 text-sm leading-6 text-slate-600">
                                Revisa las sesiones reconocidas y cierra cualquier acceso que ya no utilices.
                            </p>
                        </div>
                    </div>
                </div>

                <div class="space-y-6 px-6 py-8 sm:px-9">
                    @unless ($available)
                        <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 text-sm leading-6 text-amber-900">
                            La gestión visual de sesiones no está disponible con la configuración actual.
                        </div>
                    @else
                        @if ($sessions->isEmpty())
                            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-5 text-sm text-slate-700">
                                No encontramos sesiones persistidas para mostrar.
                            </div>
                        @else
                            <div class="space-y-4">
                                @foreach ($sessions as $session)
                                    <article class="rounded-2xl border {{ $session['is_current'] ? 'border-blue-200 bg-blue-50/60' : 'border-slate-200 bg-white' }} p-5">
                                        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                                            <div class="flex min-w-0 items-start gap-4">
                                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white text-slate-600 shadow-sm ring-1 ring-slate-200">
                                                    <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                                        <rect x="3.5" y="4" width="17" height="12" rx="2" />
                                                        <path stroke-linecap="round" d="M8 20h8M12 16v4" />
                                                    </svg>
                                                </span>
                                                <div class="min-w-0">
                                                    <div class="flex flex-wrap items-center gap-2">
                                                        <h4 class="font-semibold text-slate-900">{{ $session['browser'] }} · {{ $session['platform'] }}</h4>
                                                        <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $session['is_current'] ? 'bg-blue-100 text-blue-800' : 'bg-slate-100 text-slate-700' }}">
                                                            {{ $session['is_current'] ? 'Esta sesión' : 'Sesión remota' }}
                                                        </span>
                                                    </div>
                                                    <dl class="mt-2 space-y-1 text-sm text-slate-600">
                                                        <div class="flex flex-wrap gap-1">
                                                            <dt class="font-medium text-slate-700">Dirección IP:</dt>
                                                            <dd>{{ $session['masked_ip'] }}</dd>
                                                        </div>
                                                        <div class="flex flex-wrap gap-1">
                                                            <dt class="font-medium text-slate-700">Última actividad:</dt>
                                                            <dd title="{{ $session['last_activity']->format('d/m/Y H:i') }}">
                                                                {{ $session['last_activity']->locale('es')->diffForHumans() }}
                                                            </dd>
                                                        </div>
                                                    </dl>
                                                </div>
                                            </div>

                                            @unless ($session['is_current'])
                                                <form method="POST" action="{{ route('profile.sessions.destroy', $session['reference']) }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-xl border border-red-200 bg-white px-4 py-2 text-sm font-semibold text-red-700 transition hover:bg-red-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500 focus-visible:ring-offset-2 sm:w-auto">
                                                        Cerrar sesión
                                                    </button>
                                                </form>
                                            @endunless
                                        </div>
                                    </article>
                                @endforeach
                            </div>

                            @if ($sessions->contains(fn (array $session): bool => ! $session['is_current']))
                                <form method="POST" action="{{ route('profile.sessions.destroy-others') }}" class="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                                    @csrf
                                    @method('DELETE')
                                    <h3 class="font-semibold text-amber-950">Cerrar todas las demás sesiones</h3>
                                    <p class="mt-1 text-sm leading-6 text-amber-900">
                                        Tu sesión actual continuará abierta. Los accesos recordados previamente también dejarán de funcionar.
                                    </p>
                                    <button type="submit" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-xl bg-amber-700 px-4 py-2 text-sm font-semibold text-white transition hover:bg-amber-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2">
                                        Cerrar todas las demás sesiones
                                    </button>
                                </form>
                            @endif
                        @endif
                    @endunless

                    <a href="{{ route('profile.edit') }}" class="inline-flex text-sm font-semibold text-slate-600 hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
                        Volver al perfil
                    </a>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
