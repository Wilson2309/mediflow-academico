@php
    $currentRole = old('role', $managedMembership->role?->name);
    $currentMembershipStatus = old('membership_status', $managedMembership->membership_status);
    $doctor = $managedDoctor;
    $assignedClinicIds = old('clinic_ids', $managedUser->clinics->pluck('id')->all());
@endphp

<x-app-layout>
    <div class="space-y-6">
        <section class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm font-semibold uppercase tracking-wide text-[#2563EB]">Usuarios y Roles</p>
                <h1 class="mt-2 text-2xl font-bold tracking-tight text-[#0F172A] sm:text-3xl">Editar acceso clínico</h1>
                <p class="mt-2 text-sm text-[#475569]">{{ $managedUser->name }}</p>
            </div>
            <a href="{{ route('users.show', $managedUser) }}" class="rounded-lg border border-[#E2E8F0] px-4 py-3 text-center text-sm font-semibold text-[#475569]">Volver</a>
        </section>

        <form method="POST" action="{{ route('users.update', $managedUser) }}" class="rounded-lg border border-[#E2E8F0] bg-white shadow-sm">
            @csrf
            @method('PUT')

            <div x-data="{ selectedRole: @js($currentRole) }">
                <section class="border-b border-[#E2E8F0] p-5">
                    <p class="text-sm font-semibold uppercase tracking-wide text-[#2563EB]">Identidad global</p>
                    <p class="mt-1 text-sm text-[#475569]">Estos datos son informativos y no pueden modificarse desde la administración de una clínica.</p>
                    <dl class="mt-4 grid gap-4 md:grid-cols-3">
                        <div class="rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] p-3">
                            <dt class="text-xs font-semibold uppercase tracking-wide text-[#475569]">Nombre</dt>
                            <dd class="mt-1 text-sm font-semibold text-[#0F172A]">{{ $managedUser->name }}</dd>
                        </div>
                        <div class="rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] p-3">
                            <dt class="text-xs font-semibold uppercase tracking-wide text-[#475569]">Correo electrónico</dt>
                            <dd class="mt-1 break-all text-sm font-semibold text-[#0F172A]">{{ $managedUser->email }}</dd>
                        </div>
                        <div class="rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] p-3">
                            <dt class="text-xs font-semibold uppercase tracking-wide text-[#475569]">Teléfono</dt>
                            <dd class="mt-1 text-sm font-semibold text-[#0F172A]">{{ $managedUser->phone ?: 'No registrado' }}</dd>
                        </div>
                    </dl>
                </section>

                <section class="grid gap-5 p-5 md:grid-cols-2">
                    <div>
                        <label for="role" class="mb-2 block text-sm font-semibold text-[#0F172A]">Rol en esta clínica *</label>
                        <select id="role" name="role" x-model="selectedRole" required class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                            @foreach ($roles as $value => $label)
                                <option value="{{ $value }}" @selected($currentRole === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('role')<p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p>@enderror
                    </div>

                    <div>
                        <label for="membership_status" class="mb-2 block text-sm font-semibold text-[#0F172A]">Estado de acceso en esta clínica *</label>
                        <select id="membership_status" name="membership_status" required class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                            <option value="active" @selected($currentMembershipStatus === 'active')>Activo</option>
                            <option value="inactive" @selected($currentMembershipStatus === 'inactive')>Inactivo</option>
                        </select>
                        @error('membership_status')<p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p>@enderror
                    </div>
                </section>

                @if ($availableClinics->count() > 1)
                    <section class="border-t border-[#E2E8F0] bg-[#F8FAFC]/70 p-5">
                        <p class="text-sm font-semibold uppercase tracking-wide text-[#2563EB]">Acceso a organizaciones</p>
                        <p class="mt-1 text-sm text-[#475569]">Puedes añadir membresías permitidas. Omitir una organización existente no elimina su acceso.</p>
                        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($availableClinics as $availableClinic)
                                <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-[#E2E8F0] bg-white p-3 transition hover:border-[#38BDF8]">
                                    <input type="checkbox" name="clinic_ids[]" value="{{ $availableClinic->id }}" @checked(in_array($availableClinic->id, $assignedClinicIds)) class="h-4 w-4 rounded border-[#CBD5E1] text-[#2563EB] focus:ring-[#2563EB]">
                                    <span class="min-w-0">
                                        <span class="block truncate text-sm font-semibold text-[#0F172A]">{{ $availableClinic->name }}</span>
                                        <span class="block text-xs text-[#475569]">{{ $availableClinic->city ?? $availableClinic->address ?? 'Sin dirección' }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('clinic_ids')<p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p>@enderror
                    </section>
                @endif

                @include('users._branch_access_form')

                <section class="border-t border-[#E2E8F0] p-5"><p class="text-sm text-[#475569]">El perfil profesional y sus sucursales se gestionan desde Médicos. Cambiar el rol no crea ni inactiva al profesional.</p></section>
            </div>

            <div class="flex flex-col-reverse gap-3 border-t border-[#E2E8F0] px-5 py-4 sm:flex-row sm:justify-end">
                <a href="{{ route('users.show', $managedUser) }}" class="rounded-lg border border-[#E2E8F0] px-4 py-3 text-center text-sm font-semibold text-[#475569]">Cancelar</a>
                <button type="submit" class="rounded-lg bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm shadow-blue-500/20">Actualizar acceso</button>
            </div>
        </form>
    </div>
</x-app-layout>
