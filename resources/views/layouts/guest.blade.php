<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'MediFlow') }}</title>

        <!-- Fonts -->



        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-gray-900 antialiased">
        @if (request()->routeIs('verification.notice', 'verification.verify', 'invitations.accept.form'))
            <div class="relative isolate min-h-screen overflow-hidden bg-gradient-to-br from-[#F8FBFF] via-[#F4F8FF] to-[#EFF6FF]">
                <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
                    <div class="absolute -left-24 top-14 h-72 w-72 rounded-full bg-[#38BDF8]/15 blur-3xl"></div>
                    <div class="absolute -right-24 top-1/3 h-80 w-80 rounded-full bg-[#2563EB]/10 blur-3xl"></div>
                    <div class="absolute bottom-0 left-1/3 h-56 w-56 rounded-full bg-sky-200/30 blur-3xl"></div>
                    <div class="absolute left-1/2 top-16 h-56 w-56 -translate-x-1/2 rounded-full border border-[#2563EB]/10"></div>
                </div>

                <main class="relative mx-auto flex min-h-screen w-full max-w-3xl flex-col justify-center px-4 py-8 sm:px-6 sm:py-12">
                    <a href="/" class="mx-auto mb-7 inline-flex w-fit items-center gap-3 rounded-xl px-2 py-1 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-4 sm:mb-9">
                        <img src="{{ asset('academico.svg') }}" alt="" class="h-10 w-10 rounded-xl object-contain bg-white shadow-sm ring-1 ring-slate-200/80">

                        <span class="text-left">
                            <span class="block text-lg font-extrabold tracking-tight text-[#0F172A]">MediFlow</span>
                            <span class="block text-xs font-medium text-slate-500">Gestión clínica segura</span>
                        </span>
                    </a>

                    {{ $slot }}
                </main>
            </div>
        @elseif (request()->routeIs('login', 'password.request', 'password.reset', 'password.confirm', 'mfa.challenge.show'))
            <div class="min-h-screen bg-[#F8FAFC] lg:grid lg:grid-cols-2">
                <aside class="relative hidden min-h-screen overflow-hidden bg-gradient-to-br from-[#0F172A] via-[#163B76] to-[#2563EB] px-12 py-10 text-white lg:flex lg:items-center xl:px-20" aria-label="Beneficios de MediFlow">
                    <div class="absolute -left-24 top-16 h-72 w-72 rounded-full bg-[#38BDF8]/20 blur-3xl" aria-hidden="true"></div>
                    <div class="absolute -right-24 bottom-10 h-80 w-80 rounded-full bg-white/10 blur-3xl" aria-hidden="true"></div>
                    <div class="absolute inset-0 opacity-[0.08]" aria-hidden="true" style="background-image: linear-gradient(rgba(255,255,255,.55) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.55) 1px, transparent 1px); background-size: 40px 40px;"></div>

                    <div class="relative z-10 mx-auto w-full max-w-xl">
                        <a href="/" class="inline-flex items-center gap-3 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-4 focus-visible:ring-offset-[#163B76]">
                            <img src="{{ asset('academico.svg') }}" alt="" class="h-11 w-11 rounded-xl object-contain xl:h-12 xl:w-12">
                            <span class="text-2xl font-extrabold tracking-tight text-white xl:text-3xl">MediFlow</span>
                        </a>

                        <div class="mt-16 max-w-lg">
                            <p class="text-sm font-semibold uppercase tracking-[0.22em] text-[#7DD3FC]">Gestión clínica centralizada</p>
                            <h1 class="mt-4 text-4xl font-extrabold leading-tight tracking-tight xl:text-5xl">Tu gestión clínica, en un solo lugar.</h1>
                            <p class="mt-5 text-base leading-7 text-slate-200 xl:text-lg">Organiza la atención, la operación y la información de tu clínica desde una plataforma centralizada.</p>
                        </div>

                        <div class="mt-12 space-y-7">
                            <div class="flex gap-4">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 ring-1 ring-white/20">
                                    <svg class="h-5 w-5 text-[#7DD3FC]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3M5 11h14M5 5h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m9 16 2 2 4-4" />
                                    </svg>
                                </span>
                                <div>
                                    <h2 class="font-semibold text-white">Pacientes y agenda organizados</h2>
                                    <p class="mt-1 text-sm leading-6 text-slate-300">Consulta información y coordina citas desde un mismo espacio.</p>
                                </div>
                            </div>

                            <div class="flex gap-4">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 ring-1 ring-white/20">
                                    <svg class="h-5 w-5 text-[#7DD3FC]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M7 3h7l5 5v13H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M14 3v6h5M9 15l2 2 4-4" />
                                    </svg>
                                </span>
                                <div>
                                    <h2 class="font-semibold text-white">Recetas verificables</h2>
                                    <p class="mt-1 text-sm leading-6 text-slate-300">Firma interna, PDF, QR y verificación pública.</p>
                                </div>
                            </div>

                            <div class="flex gap-4">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 ring-1 ring-white/20">
                                    <svg class="h-5 w-5 text-[#7DD3FC]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 3a7 7 0 0 0-4 12.75V20l4-2 4 2v-4.25A7 7 0 0 0 12 3Z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.5 10.5h5M12 8v5" />
                                    </svg>
                                </span>
                                <div>
                                    <h2 class="font-semibold text-white">Asistente MediFlow</h2>
                                    <p class="mt-1 text-sm leading-6 text-slate-300">Orientación contextual según tu rol y el módulo actual.</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </aside>

                <main class="flex min-h-screen items-center justify-center bg-[#F8FAFC] px-4 py-8 sm:px-8 lg:px-12">
                    <div class="w-full max-w-md">
                        <a href="/" class="mx-auto mb-7 flex w-fit items-center gap-3 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2563EB] focus-visible:ring-offset-4 lg:hidden">
                            <img src="{{ asset('academico.svg') }}" alt="MediFlow" class="h-11 w-11 rounded-xl shadow-sm">
                            <span>
                                <span class="block text-xl font-extrabold tracking-tight text-[#0F172A]">MediFlow</span>
                                <span class="block text-xs font-medium text-[#64748B]">Gestión clínica centralizada</span>
                            </span>
                        </a>

                        <div class="rounded-2xl border border-slate-200 bg-white px-5 py-7 shadow-sm sm:px-9 sm:py-9">
                            {{ $slot }}
                        </div>
                    </div>
                </main>
            </div>
        @else
        <div class="min-h-screen flex flex-col sm:justify-center items-center pt-6 sm:pt-0 bg-gray-100">
            <div class="text-center">
                <a href="/" class="inline-flex flex-col items-center gap-3">
                    <img src="{{ asset('academico.svg') }}" alt="MediFlow" class="h-16 w-16 rounded-2xl shadow-sm">
                    <span class="text-2xl font-extrabold tracking-tight text-[#0F172A]">MediFlow</span>
                    <span class="text-sm font-medium text-[#475569]">Sistema de gestión clínica</span>
                </a>
            </div>

            <div class="w-full sm:max-w-md mt-6 px-6 py-4 bg-white shadow-md overflow-hidden sm:rounded-lg">
                {{ $slot }}
            </div>
        </div>
        @endif
    </body>
</html>
