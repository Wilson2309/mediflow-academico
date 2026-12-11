<section class="rounded-lg border border-[#E2E8F0] bg-white shadow-sm">
    <div class="border-b border-[#E2E8F0] px-5 py-4">
        <h2 class="text-base font-bold text-[#0F172A]">Identidad profesional</h2>
    </div>
    <div class="grid gap-5 p-5 md:grid-cols-2">
        <div>
            <label for="name" class="mb-2 block text-sm font-semibold text-[#0F172A]">Nombre profesional *</label>
            <input id="name" name="name" required type="text" value="{{ old('name', $doctor?->name) }}" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
            @error('name') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="email" class="mb-2 block text-sm font-semibold text-[#0F172A]">Email profesional (opcional)</label>
            <input id="email" name="email" type="email" value="{{ old('email', $doctor?->email) }}" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
            @error('email') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
        </div>
        <div class="md:col-span-2">
            <label for="user_id" class="mb-2 block text-sm font-semibold text-[#0F172A]">Cuenta MediFlow</label>
            <select id="user_id" name="user_id" class="w-full rounded-lg border-[#E2E8F0] bg-[#F8FAFC] text-sm focus:border-[#2563EB] focus:ring-[#2563EB]">
                <option value="">Sin cuenta vinculada</option>
                @if ($doctor?->user_id && ! $linkableUsers->contains('id', $doctor->user_id))
                    <option value="{{ $doctor->user_id }}" @selected((string) old('user_id', $doctor->user_id) === (string) $doctor->user_id)>Cuenta vinculada no disponible: desvincula o revisa su membresía</option>
                @endif
                @foreach ($linkableUsers as $account)
                    <option value="{{ $account->id }}" @selected((string) old('user_id', $doctor?->user_id) === (string) $account->id)>{{ $account->name }} — {{ $account->email }}</option>
                @endforeach
            </select>
            <p class="mt-2 text-sm text-[#475569]">Vincular una cuenta existente no cambia sus permisos ni sus sucursales autorizadas.</p>
            @error('user_id') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
        </div>
        <fieldset class="md:col-span-2">
            <legend class="mb-2 text-sm font-semibold text-[#0F172A]">Sucursales donde atiende</legend>
            <input type="hidden" name="branch_selection" value="1">
            @php($selectedBranches = old('branch_selection') ? old('branch_ids', []) : ($doctor?->branches->modelKeys() ?? []))
            @php($selectedBranches = is_array($selectedBranches) ? $selectedBranches : [])
            <div class="space-y-2">
                @forelse ($assignableBranches as $branch)
                    <label class="flex items-center gap-2 text-sm text-[#475569]">
                        <input type="checkbox" name="branch_ids[]" value="{{ $branch->id }}" @checked(in_array($branch->id, $selectedBranches)) class="rounded border-[#E2E8F0] text-[#2563EB] focus:ring-[#2563EB]">
                        {{ $branch->name }}
                    </label>
                @empty
                    <p class="text-sm text-[#475569]">No tienes sucursales activas autorizadas para asignar.</p>
                @endforelse
            </div>
            @foreach (($doctor?->branches ?? collect())->where('status', 'inactive') as $branch)
                <p class="mt-2 text-sm text-[#475569]">{{ $branch->name }} — Inactiva; se conserva como relación histórica.</p>
            @endforeach
            <p class="mt-2 text-sm text-[#475569]">Sin sucursales activas, el profesional queda pendiente de configuración.</p>
            @error('branch_ids') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
            @error('branch_ids.*') <p class="mt-2 text-sm text-[#EF4444]">{{ $message }}</p> @enderror
        </fieldset>
    </div>
</section>
