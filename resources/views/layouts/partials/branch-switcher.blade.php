<div class="mt-2 rounded-lg border border-[#E2E8F0] bg-white p-3">
    <p class="text-[11px] font-semibold uppercase tracking-wide text-[#475569]">Sucursal activa</p>
    <p class="truncate text-sm font-semibold {{ $currentBranch ? 'text-[#0F172A]' : 'text-[#EF4444]' }}">
        {{ $currentBranch?->name ?? 'Sin sucursal disponible' }}
    </p>

    @if ($availableBranches->count() > 1)
        <div class="mt-2 border-t border-[#E2E8F0] pt-2">
            <p class="mb-1 text-xs font-semibold text-[#475569]">Cambiar sucursal</p>
            @foreach ($availableBranches as $branchOption)
                @if ((int) $branchOption->id !== (int) $currentBranch?->id)
                    <form method="POST" action="{{ route('switch-branch') }}">
                        @include('layouts.partials.branch-switch-option')
                    </form>
                @endif
            @endforeach
        </div>
    @endif
</div>
