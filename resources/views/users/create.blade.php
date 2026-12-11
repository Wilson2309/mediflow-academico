<x-app-layout>
    <div class="space-y-6">
        <section class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm font-semibold uppercase tracking-wide text-[#2563EB]">Usuarios y Roles</p>
                <h1 class="mt-2 text-2xl font-bold tracking-tight text-[#0F172A] sm:text-3xl">Invitar usuario</h1>
                <p class="mt-2 max-w-2xl text-sm text-[#475569]">Envía una invitación para que el usuario configure su propia contraseña y active su acceso.</p>
            </div>
            <a href="{{ route('users.index') }}" class="rounded-lg border border-[#E2E8F0] px-4 py-3 text-center text-sm font-semibold text-[#475569]">Volver</a>
        </section>

        <form method="POST" action="{{ route('users.store') }}" class="rounded-lg border border-[#E2E8F0] bg-white shadow-sm">
            @csrf
            @include('users._invite_form')

            <div class="flex flex-col-reverse gap-3 border-t border-[#E2E8F0] px-5 py-4 sm:flex-row sm:justify-end">
                <a href="{{ route('users.index') }}" class="rounded-lg border border-[#E2E8F0] px-4 py-3 text-center text-sm font-semibold text-[#475569]">Cancelar</a>
                <button type="submit" class="rounded-lg bg-[#2563EB] px-4 py-3 text-sm font-semibold text-white shadow-sm shadow-blue-500/20">Enviar invitación</button>
            </div>
        </form>
    </div>
</x-app-layout>
