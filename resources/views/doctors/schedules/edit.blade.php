<x-app-layout>
    <div class="space-y-6">
        <h1 class="text-2xl font-bold">{{ $assigned ? 'Editar horario de atención' : 'Horario histórico' }}</h1>
        <p>{{ $doctor->name }} · {{ $schedule->branch->name }}</p>
        <p class="text-sm text-slate-600">Puedes desactivar el bloque para conservarlo como configuración histórica.</p>
        @if ($errors->any())<div role="alert" class="rounded-lg bg-red-50 p-4 text-red-700">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if ($assigned)
        <form method="POST" action="{{ route('doctors.schedules.update', [$doctor, $schedule->id]) }}" class="space-y-5 rounded-lg border border-slate-200 bg-white p-5">
            @csrf @method('PUT')
            <input type="hidden" name="branch_id" value="{{ $schedule->branch_id }}">
            @include('doctors.schedules._fields')
            <button class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white">Guardar cambios</button>
            <a class="ml-4 text-blue-600" href="{{ route('doctors.schedules.index', $doctor) }}">Cancelar</a>
        </form>
        @else
            <p>{{ $weekdays[$schedule->weekday] }} · {{ substr($schedule->start_time, 0, 5) }} – {{ substr($schedule->end_time, 0, 5) }} · {{ $schedule->status === 'active' ? 'Activo' : 'Inactivo' }}</p>
            <p>Para editar o activar este horario, vuelve a asignar al médico a esta sucursal. Su conservación no habilita disponibilidad.</p>
            @if ($schedule->status === 'inactive')
                <form method="POST" action="{{ route('doctors.schedules.destroy', [$doctor, $schedule->id]) }}">@csrf @method('DELETE')<button class="text-red-600">Eliminar bloque inactivo</button></form>
            @endif
            <a class="text-blue-600" href="{{ route('doctors.schedules.index', $doctor) }}">Volver a horarios</a>
        @endif
    </div>
</x-app-layout>
