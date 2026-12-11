@php
    $safeOld = fn ($key, $default) => is_scalar(old($key, $default)) ? old($key, $default) : $default;
@endphp
<div class="grid gap-4 sm:grid-cols-4">
    <label class="text-sm font-semibold">Día
        <select name="weekday" required class="mt-1 w-full rounded-lg border-slate-200">
            @foreach ($weekdays as $day => $label)
                <option value="{{ $day }}" @selected((string) $safeOld('weekday', $schedule?->weekday ?? 1) === (string) $day)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <label class="text-sm font-semibold">Inicio
        <input name="start_time" type="time" step="60" required value="{{ $safeOld('start_time', $schedule ? substr($schedule->start_time, 0, 5) : '') }}" class="mt-1 w-full rounded-lg border-slate-200">
    </label>
    <label class="text-sm font-semibold">Fin
        <input name="end_time" type="time" step="60" required value="{{ $safeOld('end_time', $schedule ? substr($schedule->end_time, 0, 5) : '') }}" class="mt-1 w-full rounded-lg border-slate-200">
    </label>
    <label class="text-sm font-semibold">Estado
        <select name="status" required class="mt-1 w-full rounded-lg border-slate-200">
            <option value="active" @selected($safeOld('status', $schedule?->status ?? 'active') === 'active')>Activo</option>
            <option value="inactive" @selected($safeOld('status', $schedule?->status ?? 'active') === 'inactive')>Inactivo</option>
        </select>
    </label>
</div>
