<x-app-layout>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div><h1 class="text-2xl font-bold text-slate-900">Horarios de atención</h1><p class="text-slate-600">{{ $doctor->name }}</p></div>
            <a href="{{ route('doctors.index') }}" class="text-blue-600">Volver a médicos</a>
        </div>
        <p class="text-sm text-slate-600">Horas locales ({{ config('app.timezone') }}). Cada bloque empieza y termina el mismo día. Esta configuración todavía no cambia los horarios ofrecidos al reservar citas.</p>
        @if (session('success'))<p role="status" class="rounded-lg bg-green-50 p-4 text-green-800">{{ session('success') }}</p>@endif
        @if ($errors->any())<div role="alert" class="rounded-lg bg-red-50 p-4 text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @forelse ($branches as $branch)
            <section class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-lg font-bold">Sucursal: {{ $branch->name }}</h2>
                @if (! $branch->doctor_assigned)<p class="text-sm text-slate-600">Histórico: el médico ya no trabaja en esta sucursal. Los bloques se conservan sin disponibilidad operacional. Para editarlos o activarlos, vuelve a asignar al médico a esta sucursal.</p>@endif
                @if ($branch->status !== 'active' || $doctor->status !== 'active')<p class="text-sm text-amber-800">Médico o sucursal inactivos: los bloques se conservan, pero no son operacionales.</p>@endif
                @forelse ($schedules->where('branch_id', $branch->id)->groupBy('weekday') as $day => $blocks)
                    <div><h3 class="font-semibold">{{ $weekdays[$day] }}</h3>
                        @foreach ($blocks as $block)
                            <div class="flex flex-wrap items-center gap-4 border-b border-slate-100 py-3 text-sm">
                                <span>{{ substr($block->start_time, 0, 5) }} – {{ substr($block->end_time, 0, 5) }}</span>
                                <span>{{ $block->status === 'active' ? 'Activo' : 'Inactivo' }}</span>
                                @can('doctors.update')
                                    <a class="text-blue-600" href="{{ route('doctors.schedules.edit', [$doctor, $block->id]) }}">{{ $branch->doctor_assigned ? 'Editar / cambiar estado' : 'Consultar histórico' }}</a>
                                    @if ($block->status === 'inactive')
                                        <form method="POST" action="{{ route('doctors.schedules.destroy', [$doctor, $block->id]) }}">@csrf @method('DELETE')<button class="text-red-600">Eliminar bloque inactivo</button></form>
                                    @endif
                                @endcan
                            </div>
                        @endforeach
                    </div>
                @empty
                    <p class="text-sm text-slate-500">Horario aún no configurado.</p>
                @endforelse
                @can('doctors.update')
                    @if ($branch->doctor_assigned && $doctor->status === 'active' && $branch->status === 'active')
                        <details><summary class="cursor-pointer font-semibold text-blue-600">Agregar horario</summary>
                            <form class="mt-4 space-y-4" method="POST" action="{{ route('doctors.schedules.store', $doctor) }}">
                                @csrf <input type="hidden" name="branch_id" value="{{ $branch->id }}">
                                @include('doctors.schedules._fields', ['schedule' => null])
                                <button class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Guardar bloque</button>
                            </form>
                        </details>
                    @endif
                @endcan
            </section>
        @empty
            <p class="rounded-lg border border-slate-200 bg-white p-5">No hay sucursales profesionales dentro de tu alcance. Asigna primero una sucursal al médico.</p>
        @endforelse
    </div>
</x-app-layout>
