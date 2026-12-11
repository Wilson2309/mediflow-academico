@php
    $selectedBranchIds = array_map('intval', old('branch_ids', $assignedBranchIds));
@endphp

<section class="border-t border-[#E2E8F0] bg-white p-5">
    <input type="hidden" name="branch_assignments_present" value="1">
    <p class="text-sm font-semibold uppercase tracking-wide text-[#2563EB]">Acceso por sucursal</p>
    <h2 class="mt-1 text-lg font-bold text-[#0F172A]">Sucursales permitidas</h2>
    <p class="mt-1 text-sm text-[#475569]">El rol define qué puede hacer el usuario; estas asignaciones definen dónde puede hacerlo.</p>

    <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($availableBranches as $branch)
            <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-[#E2E8F0] bg-[#F8FAFC] p-3 transition hover:border-[#38BDF8]">
                <input
                    type="checkbox"
                    name="branch_ids[]"
                    value="{{ $branch->id }}"
                    @checked(in_array((int) $branch->id, $selectedBranchIds, true))
                    class="h-4 w-4 rounded border-[#CBD5E1] text-[#2563EB] focus:ring-[#2563EB]"
                >
                <span class="min-w-0">
                    <span class="block truncate text-sm font-semibold text-[#0F172A]">{{ $branch->name }}</span>
                    <span class="block text-xs text-[#475569]">{{ $branch->is_primary ? 'Principal' : ($branch->city ?? 'Sucursal') }}</span>
                </span>
            </label>
        @empty
            <p class="text-sm text-[#475569]">Esta organización no tiene sucursales activas disponibles.</p>
        @endforelse
    </div>

    @error('branch_ids')<p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p>@enderror
    @error('branch_ids.*')<p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p>@enderror
</section>
