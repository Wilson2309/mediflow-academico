<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    <title>Verificación de integridad de receta - MediFlow</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="bg-[#F8FAFC] font-sans text-[#0F172A] antialiased">
    <main class="mx-auto flex min-h-screen max-w-3xl flex-col justify-center px-4 py-10">
        <section class="rounded-lg border border-[#E2E8F0] bg-white p-6 shadow-sm sm:p-8">
            <div class="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <img src="{{ asset('academico.svg') }}" alt="MediFlow" class="h-12 w-auto">
                    <p class="mt-4 text-sm font-semibold uppercase tracking-wide text-[#2563EB]">Verificación pública</p>
                    <h1 class="mt-2 text-2xl font-bold text-[#0F172A]">Verificación de integridad de receta</h1>
                    <p class="mt-3 max-w-xl text-sm text-[#475569]">Este servicio comprueba el registro de firma electrónica interna y la integridad almacenada por MediFlow.</p>
                </div>

                @if (in_array($status, ['valid_active', 'valid_cancelled', 'valid_unknown_status'], true))
                    <span class="inline-flex w-fit rounded-full border border-[#10B981]/20 bg-[#10B981]/10 px-3 py-1 text-xs font-bold text-[#10B981]">Integridad verificada</span>
                @elseif ($status === 'altered')
                    <span class="inline-flex w-fit rounded-full border border-[#EF4444]/20 bg-[#EF4444]/10 px-3 py-1 text-xs font-bold text-[#EF4444]">Integridad no verificada</span>
                @elseif ($status === 'incomplete')
                    <span class="inline-flex w-fit rounded-full border border-[#F59E0B]/20 bg-[#F59E0B]/10 px-3 py-1 text-xs font-bold text-[#B45309]">Verificación no disponible</span>
                @elseif ($status === 'rate_limited')
                    <span class="inline-flex w-fit rounded-full border border-[#F59E0B]/20 bg-[#F59E0B]/10 px-3 py-1 text-xs font-bold text-[#B45309]">Demasiadas consultas</span>
                @else
                    <span class="inline-flex w-fit rounded-full border border-[#F59E0B]/20 bg-[#F59E0B]/10 px-3 py-1 text-xs font-bold text-[#B45309]">No se pudo verificar el código</span>
                @endif
            </div>

            @if (in_array($status, ['valid_active', 'valid_cancelled', 'valid_unknown_status'], true))
                <div class="mt-6 rounded-lg border border-[#10B981]/20 bg-[#10B981]/10 px-4 py-3 text-sm font-semibold text-[#047857]">
                    El contenido protegido coincide con el registro de integridad de MediFlow.
                </div>

                @if ($status === 'valid_active')
                    <div class="mt-4 rounded-lg border border-[#10B981]/20 bg-[#F0FDF4] px-4 py-3 text-sm font-semibold text-[#047857]">
                        La receta figura activa y vigente en el sistema.
                    </div>
                @elseif ($status === 'valid_cancelled')
                    <div class="mt-4 rounded-lg border border-[#EF4444]/20 bg-[#FEF2F2] px-4 py-3 text-sm font-semibold text-[#B91C1C]">
                        La receta está cancelada y no debe considerarse vigente.
                    </div>
                @else
                    <div class="mt-4 rounded-lg border border-[#F59E0B]/20 bg-[#FFFBEB] px-4 py-3 text-sm font-semibold text-[#B45309]">
                        El contenido protegido coincide con el registro de integridad, pero la vigencia de la receta no puede determinarse.
                    </div>
                @endif

                <dl class="mt-6 grid gap-4 text-sm sm:grid-cols-2">
                    <div><dt class="font-semibold text-[#475569]">Código de verificación</dt><dd class="mt-1 font-mono text-[#0F172A]">{{ $verificationCode }}</dd></div>
                    <div><dt class="font-semibold text-[#475569]">Fecha de receta</dt><dd class="mt-1 text-[#0F172A]">{{ $prescriptionDate ?: 'Sin registro' }}</dd></div>
                </dl>
            @elseif ($status === 'altered')
                <div class="mt-6 rounded-lg border border-[#EF4444]/20 bg-[#EF4444]/10 px-4 py-3 text-sm font-semibold text-[#B91C1C]">
                    El contenido protegido de esta receta no coincide con el registro de integridad almacenado por MediFlow.
                </div>
                @if ($verificationCode)
                    <dl class="mt-6 text-sm">
                        <div><dt class="font-semibold text-[#475569]">Código de verificación</dt><dd class="mt-1 font-mono text-[#0F172A]">{{ $verificationCode }}</dd></div>
                    </dl>
                @endif
            @elseif ($status === 'incomplete')
                <div class="mt-6 rounded-lg border border-[#F59E0B]/20 bg-[#F59E0B]/10 px-4 py-3 text-sm font-semibold text-[#B45309]">
                    El código corresponde a un registro cuya firma electrónica interna está incompleta y no puede verificarse.
                </div>
            @elseif ($status === 'rate_limited')
                <div class="mt-6 rounded-lg border border-[#F59E0B]/20 bg-[#F59E0B]/10 px-4 py-3 text-sm font-semibold text-[#B45309]">
                    Se alcanzó temporalmente el límite de verificaciones. Inténtelo nuevamente más tarde.
                </div>
            @else
                <div class="mt-6 rounded-lg border border-[#F59E0B]/20 bg-[#F59E0B]/10 px-4 py-3 text-sm font-semibold text-[#B45309]">
                    El código proporcionado no corresponde a un registro público verificable.
                </div>
            @endif
        </section>
    </main>
</body>
</html>