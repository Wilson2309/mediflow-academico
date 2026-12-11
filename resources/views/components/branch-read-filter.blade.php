@props(['scope', 'unlinked' => false])
<div class="col-span-full grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3 sm:grid-cols-2" x-data="{ mode: @js($scope->mode) }">
    <label class="text-sm font-semibold text-slate-700">
        Alcance operacional
        <select name="scope" x-model="mode" class="mt-1 block w-full rounded-lg border-slate-300">
            <option value="branch" @selected($scope->mode === 'branch')>Sucursal activa</option>
            <option value="all_authorized" @selected($scope->mode === 'all_authorized')>Todas mis sucursales activas</option>
            <option value="historical" @selected($scope->mode === 'historical')>Histórico de una sucursal autorizada</option>
            @if ($scope->organization)
                <option value="legacy" @selected($scope->mode === 'legacy')>Sin sucursal / histórico organizacional</option>
            @endif
            @if ($unlinked)
                <option value="unlinked" @selected($scope->mode === 'unlinked')>Consultas independientes de la clínica</option>
            @endif
        </select>
    </label>
    <label class="text-sm font-semibold text-slate-700">
        Sucursal
        <select name="branch_id" :disabled="!['branch', 'historical'].includes(mode)" class="mt-1 block w-full rounded-lg border-slate-300 disabled:opacity-50">
            <option value="">Seleccionar sucursal</option>
            @foreach ($scope->branches as $branch)
                <option value="{{ $branch->id }}" @selected($scope->branchId === $branch->id) @if ($branch->status !== 'active') :disabled="mode !== 'historical'" @endif>{{ $branch->name }}{{ $branch->status !== 'active' ? ' (inactiva)' : '' }}</option>
            @endforeach
        </select>
    </label>
    <p class="col-span-full text-xs text-slate-600">Alcance: {{ $scope->label() }}. Los catálogos de pacientes, médicos y servicios pertenecen a la clínica.</p>
</div>
